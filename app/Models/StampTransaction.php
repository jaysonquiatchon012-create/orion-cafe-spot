<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class StampTransaction extends Model { protected $fillable=['staff_id','stamp_cycle_id','transaction_type','quantity','previous_balance','new_balance','reason','idempotency_key','cycle_number']; public function customer(){return $this->belongsTo(Customer::class);} public function staff(){return $this->belongsTo(User::class,'staff_id');} public function cycle(){return $this->belongsTo(StampCycle::class,'stamp_cycle_id');} }
