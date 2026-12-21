<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class StampCycle extends Model { public $timestamps=false; protected $fillable=['cycle_number','active_stamp_count','started_at','completed_at','status']; protected $casts=['started_at'=>'datetime','completed_at'=>'datetime']; public function customer(){return $this->belongsTo(Customer::class);} public function transactions(){return $this->hasMany(StampTransaction::class,'stamp_cycle_id');} public function redemptions(){return $this->hasMany(RewardRedemption::class,'stamp_cycle_id');} }
