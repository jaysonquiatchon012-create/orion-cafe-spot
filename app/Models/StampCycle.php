<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class StampCycle extends Model { public $timestamps=false; protected $fillable=['cycle_number','active_stamp_count','started_at','completed_at','status']; protected $casts=['started_at'=>'datetime','completed_at'=>'datetime']; public function customer(){return $this->belongsTo(Customer::class);} }
