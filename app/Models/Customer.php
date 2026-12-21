<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Customer extends Model {
 protected $fillable=['customer_code','full_name','first_name','last_name','birthday','mobile_number','email','qr_token','qr_secret','qr_token_hash','card_access_token_hash','identity_hash','account_status','active_stamps','cycle_number'];
 protected $hidden=['qr_token','qr_secret','qr_token_hash','card_access_token_hash','birthday'];
 protected $casts=['birthday'=>'date','qr_secret'=>'encrypted'];
 protected static function booted(){static::creating(function($c){$c->qr_token??=(string)\Illuminate\Support\Str::uuid();});}
 public function transactions(){return $this->hasMany(StampTransaction::class);}
 public function redemptions(){return $this->hasMany(RewardRedemption::class);}
 public function cycles(){return $this->hasMany(StampCycle::class);}
 public function walletPass(){return $this->hasOne(GoogleWalletPass::class);}
 public function getDisplayNameAttribute(){return trim(($this->first_name?:'').' '.($this->last_name?:$this->full_name));}
}
