<?php
namespace App\Services;
use App\Models\HouseholdInvitation;
use App\Models\User;
use App\Support\AccessControl;
use App\Support\Username;
use App\Support\UtilitySplitParticipants;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class HouseholdInvitationService {
 public function __construct(private readonly AuthService $auth, private readonly AuditLogService $audit) {}
 public static function mailConfigured(): bool {
   $mailer=(string)config('mail.default','log');
   if(in_array($mailer,['log','array',''],true)) return false;
   if($mailer==='smtp' && !(string)config('mail.mailers.smtp.host')) return false;
   $from=(string)config('mail.from.address','');
   return $from!=='' && $from!=='hello@example.com';
 }
 public static function permissionsFor(string $role): array {
   return match($role){'editor'=>AccessControl::MODULES,'reader'=>AccessControl::MODULES,'partial'=>['utilities'],default=>[]};
 }
 public function create(User $actor,array $data): array {
   if($actor->role!=='admin') throw new AuthorizationException('Csak a tulajdonos hívhat meg új tagot.');
   $token=Str::random(64);$role=$data['role'];
   $inv=HouseholdInvitation::create(['household_id'=>$actor->household_id,'invited_by'=>$actor->id,'email'=>isset($data['email'])?Str::lower(trim($data['email'])):null,'role'=>$role,'permissions'=>self::permissionsFor($role),'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(7)]);
   $this->audit->record('invitation.created',$actor->id,$actor->household_id,'household_invitation',$inv->id,['role'=>$role]);
   $base=rtrim((string)env('FRONTEND_URL','https://osszhang.vercel.app'),'/');$url=$base.'/invite/'.$token;
   $mail=self::mailConfigured();
   if($mail && $inv->email){ try{Mail::raw("Meghívtak egy családba. A meghívó 7 napig érvényes és egyszer használható:\n".$url,function($m)use($inv){$m->to($inv->email)->subject('Meghívó');});}catch(\Throwable){$mail=false;} }
   return ['invitation'=>$this->present($inv),'invite_url'=>$url,'token'=>$token,'mail_configured'=>$mail];
 }
 public function list(User $actor): array {
   if($actor->role!=='admin') throw new AuthorizationException('Csak a tulajdonos láthatja a meghívókat.');
   return ['invitations'=>HouseholdInvitation::where('household_id',$actor->household_id)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at','>',now())->latest()->get()->map(fn($i)=>$this->present($i))->all(),'mail_configured'=>self::mailConfigured()];
 }
 public function revoke(User $actor,int $id): array {
   if($actor->role!=='admin') throw new AuthorizationException('Csak a tulajdonos vonhat vissza meghívót.');
   $inv=HouseholdInvitation::where('household_id',$actor->household_id)->findOrFail($id);
   if(!$inv->accepted_at && !$inv->revoked_at){ $inv->update(['revoked_at'=>now()]); $this->audit->record('invitation.revoked',$actor->id,$actor->household_id,'household_invitation',$inv->id,['role'=>$inv->role]); }
   return ['message'=>'Meghívó visszavonva.'];
 }
 public function show(string $token): array { $inv=$this->findUsable($token); return ['household_name'=>$inv->household->name,'inviter_name'=>$inv->inviter?trim($inv->inviter->first_name.' '.$inv->inviter->last_name):null,'email'=>$inv->email,'role'=>$inv->role,'permissions'=>$inv->permissions,'expires_at'=>$inv->expires_at->toIso8601String()]; }
 public function accept(string $token,array $data): array {
   return DB::transaction(function()use($token,$data){
     $inv=HouseholdInvitation::where('token_hash',hash('sha256',$token))->lockForUpdate()->first();
     if(!$inv||!$inv->isUsable()) throw ValidationException::withMessages(['token'=>['A meghívó lejárt, visszavonták vagy már felhasználták.']]);
     $email=Str::lower(trim($data['email']));
     if($inv->email && $inv->email!==$email) throw ValidationException::withMessages(['email'=>['A meghívó másik e-mail címre szól.']]);
     if(User::where('email',$email)->exists()) throw ValidationException::withMessages(['email'=>['Ezzel az e-mail címmel már van fiók. Lépj be a meglévő fiókoddal.']]);
     $user=User::create(['first_name'=>$data['first_name'],'last_name'=>$data['last_name'],'username'=>Username::uniqueFromBase(Username::fromEmail($email)),'email'=>$email,'password'=>Hash::make($data['password']),'must_change_password'=>false,'household_id'=>$inv->household_id,'role'=>$inv->role,'permissions'=>$inv->permissions]);
     if($inv->role==='partial'){ $this->configureUtilitySplitPartner($inv,$user); }
     $inv->update(['accepted_at'=>now(),'accepted_by'=>$user->id]);
     $this->audit->record('invitation.accepted',$user->id,$inv->household_id,'household_invitation',$inv->id,['role'=>$inv->role]);
     $t=$user->createToken('auth_token')->plainTextToken;
     return ['access_token'=>$t,'token_type'=>'Bearer','user'=>$this->auth->buildAuthPayload($user)];
   });
 }
 // A partial invitee becomes the utility-split partner when the spot is
 // free (or held by a non-partial member). If a different partial member
 // already holds it, the existing config is left alone — accepting an
 // invite must never fail over this.
 private function configureUtilitySplitPartner(HouseholdInvitation $inv, User $user): void {
   $household=$inv->household;
   if(!$household) return;
   $partnerId=$household->utility_split_partner_id;
   if($partnerId!==null && (int)$partnerId!==(int)$user->id){
     $partner=User::where('household_id',$household->id)->find($partnerId);
     if($partner && $partner->role==='partial') return;
   }
   $household->update(['utility_split_partner_id'=>$user->id,'utility_split_enabled'=>true]);
   UtilitySplitParticipants::ensurePartialParticipant($household,$user);
 }
 private function findUsable(string $token): HouseholdInvitation { $inv=HouseholdInvitation::with(['household','inviter'])->where('token_hash',hash('sha256',$token))->first(); if(!$inv||!$inv->isUsable()) throw ValidationException::withMessages(['token'=>['A meghívó lejárt, visszavonták vagy már felhasználták.']]); return $inv; }
 private function present(HouseholdInvitation $i): array { return ['id'=>$i->id,'email'=>$i->email,'role'=>$i->role,'permissions'=>$i->permissions,'expires_at'=>$i->expires_at->toIso8601String(),'created_at'=>$i->created_at?->toIso8601String()]; }
}
