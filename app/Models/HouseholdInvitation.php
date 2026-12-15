<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class HouseholdInvitation extends Model {
 protected $fillable=['household_id','invited_by','email','role','permissions','token_hash','expires_at','accepted_at','accepted_by','revoked_at'];
 protected $hidden=['token_hash'];
 protected $casts=['permissions'=>'array','expires_at'=>'datetime','accepted_at'=>'datetime','revoked_at'=>'datetime'];
 public function household(){return $this->belongsTo(Household::class);}
 public function inviter(){return $this->belongsTo(User::class,'invited_by');}
 public function isUsable():bool{return !$this->accepted_at && !$this->revoked_at && $this->expires_at->isFuture();}
}
