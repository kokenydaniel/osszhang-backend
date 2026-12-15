<?php
namespace Tests\Feature;
use App\Models\HouseholdInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;
class AuthInviteTest extends TestCase {
 use PushTestHelpers, RefreshDatabase;
 public function test_register_joins_waitlist_and_approved_owner_can_login_by_email_or_username(): void {
  $r=$this->postJson('/api/register',['first_name'=>'Teszt','last_name'=>'Tulaj','email'=>'Tulaj@Pelda.hu','password'=>'hosszu-jelszo-123','password_confirmation'=>'hosszu-jelszo-123','household_name'=>'Teszt család'])->assertStatus(202)->assertJsonPath('status','waitlisted');
  $this->assertArrayNotHasKey('access_token',$r->json());
  $this->assertDatabaseMissing('users',['email'=>'tulaj@pelda.hu']);
  $this->postJson('/api/login',['username'=>'tulaj@pelda.hu','password'=>'hosszu-jelszo-123'])->assertStatus(422);
  $admin=$this->makeUser($this->makeHousehold(),['lifetime_admin'=>true]); Sanctum::actingAs($admin);
  $list=$this->getJson('/api/admin/waitlist')->assertOk(); $id=$list->json('data.0.id');
  $this->assertSame('Teszt Tulaj',$list->json('data.0.name'));
  $this->assertSame('Teszt család',$list->json('data.0.householdName'));
  $this->postJson('/api/admin/waitlist/'.$id.'/approve')->assertOk()->assertJsonPath('data.status','approved');
  $user=User::where('email','tulaj@pelda.hu')->firstOrFail();
  $this->assertSame('admin',$user->role);
  $this->postJson('/api/login',['username'=>'tulaj@pelda.hu','password'=>'hosszu-jelszo-123'])->assertOk();
  $this->postJson('/api/login',['username'=>$user->username,'password'=>'hosszu-jelszo-123'])->assertOk();
 }
 public function test_legacy_username_user_still_logs_in_and_can_add_email(): void {
  $u=$this->makeUser($this->makeHousehold(),['username'=>'regi_user','password'=>Hash::make('regi-jelszo-123')]);
  $this->postJson('/api/login',['username'=>'regi_user','password'=>'regi-jelszo-123'])->assertOk();
  Sanctum::actingAs($u);
  $this->putJson('/api/me',['email'=>'regi@pelda.hu','current_password'=>'regi-jelszo-123'])->assertOk()->assertJsonPath('email','regi@pelda.hu');
  $this->postJson('/api/login',['username'=>'regi@pelda.hu','password'=>'regi-jelszo-123'])->assertOk();
 }
 public function test_invite_partial_single_use_and_access_limited_to_utilities(): void {
  $h=$this->makeHousehold(); $owner=$this->makeUser($h); Sanctum::actingAs($owner);
  $r=$this->postJson('/api/household/invitations',['email'=>'reszleges@pelda.hu','role'=>'partial'])->assertCreated();
  $token=$r->json('token'); $this->assertFalse($r->json('mail_configured'));
  $this->getJson('/api/invitations/'.$token)->assertOk()->assertJsonPath('role','partial');
  $a=$this->postJson('/api/invitations/'.$token.'/accept',['first_name'=>'Rész','last_name'=>'Leges','email'=>'reszleges@pelda.hu','password'=>'hosszu-jelszo-123','password_confirmation'=>'hosszu-jelszo-123'])->assertOk();
  $this->assertSame('partial',$a->json('user.role')); $this->assertSame(['utilities'],$a->json('user.permissions'));
  $this->postJson('/api/invitations/'.$token.'/accept',['first_name'=>'Más','last_name'=>'Valaki','email'=>'mas@pelda.hu','password'=>'hosszu-jelszo-123','password_confirmation'=>'hosszu-jelszo-123'])->assertStatus(422);
  $partial=User::where('email','reszleges@pelda.hu')->firstOrFail(); Sanctum::actingAs($partial);
  $this->getJson('/api/utilities')->assertOk();
  $this->getJson('/api/transactions')->assertForbidden();
  $this->getJson('/api/wallets')->assertForbidden();
  $this->postJson('/api/utilities',[])->assertForbidden();
 }
 public function test_invite_expired_revoked_and_non_admin(): void {
  $h=$this->makeHousehold(); $editor=$this->makeUser($h,['role'=>'editor']); Sanctum::actingAs($editor);
  $this->postJson('/api/household/invitations',['role'=>'editor'])->assertForbidden();
  $owner=$this->makeUser($h); Sanctum::actingAs($owner);
  $r=$this->postJson('/api/household/invitations',['role'=>'reader'])->assertCreated();
  $this->deleteJson('/api/household/invitations/'.$r->json('invitation.id'))->assertOk();
  $this->getJson('/api/invitations/'.$r->json('token'))->assertStatus(422);
  HouseholdInvitation::query()->update(['revoked_at'=>null,'expires_at'=>now()->subDay()]);
  $this->getJson('/api/invitations/'.$r->json('token'))->assertStatus(422);
 }
 public function test_forgot_password_honest_when_mail_not_configured_and_reset_token_works(): void {
  $u=$this->makeUser($this->makeHousehold(),['email'=>'reset@pelda.hu','password'=>Hash::make('regi-jelszo-123')]);
  $this->postJson('/api/forgot-password',['email'=>'reset@pelda.hu'])->assertOk()->assertJsonPath('mail_configured',false);
  DB::table('password_reset_tokens')->insert(['email'=>'reset@pelda.hu','token'=>Hash::make('titkos-token'),'created_at'=>now()]);
  $this->postJson('/api/reset-password',['email'=>'reset@pelda.hu','token'=>'titkos-token','password'=>'uj-hosszu-jelszo-123','password_confirmation'=>'uj-hosszu-jelszo-123'])->assertOk();
  $this->postJson('/api/login',['username'=>'reset@pelda.hu','password'=>'uj-hosszu-jelszo-123'])->assertOk();
  $this->postJson('/api/reset-password',['email'=>'reset@pelda.hu','token'=>'titkos-token','password'=>'mas-hosszu-jelszo-123','password_confirmation'=>'mas-hosszu-jelszo-123'])->assertStatus(422);
 }
}
