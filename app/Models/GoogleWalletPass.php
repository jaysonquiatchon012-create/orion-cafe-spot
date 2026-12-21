<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class GoogleWalletPass extends Model { protected $fillable=['issuer_id','class_id','wallet_object_id','status','last_synced_at']; protected $casts=['last_synced_at'=>'datetime']; public function customer(){return $this->belongsTo(Customer::class);} }
