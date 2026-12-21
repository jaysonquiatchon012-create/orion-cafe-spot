<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Feedback extends Model { protected $fillable=['customer_id','category','rating','message']; public function customer(){return $this->belongsTo(Customer::class);} }
