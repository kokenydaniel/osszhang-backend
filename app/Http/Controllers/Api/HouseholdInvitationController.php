<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\HouseholdInvitationService;
use Illuminate\Http\Request;
class HouseholdInvitationController extends Controller {
 public function __construct(private readonly HouseholdInvitationService $s){}
 public function index(Request $r){return response()->json($this->s->list($r->user()));}
 public function store(Request $r){$d=$r->validate(['email'=>'nullable|email|max:255','role'=>'required|in:editor,reader,partial']);return response()->json($this->s->create($r->user(),$d),201);}
 public function destroy(Request $r,int $id){return response()->json($this->s->revoke($r->user(),$id));}
 public function show(string $token){return response()->json($this->s->show($token));}
 public function accept(Request $r,string $token){$d=$r->validate(['first_name'=>'required|string|max:255','last_name'=>'required|string|max:255','email'=>'required|email|max:255','password'=>'required|string|min:12|confirmed']);return response()->json($this->s->accept($token,$d));}
}
