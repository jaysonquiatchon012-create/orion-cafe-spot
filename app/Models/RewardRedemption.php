<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class RewardRedemption extends Model { protected $fillable=['staff_id','cycle_number','reward_name','redeemed_at']; protected $casts=['redeemed_at'=>'datetime']; public function customer(){return $this->belongsTo(Customer::class);} public function staff(){return $this->belongsTo(User::class,'staff_id');} }
