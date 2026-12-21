<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reward extends Model
{
    protected $fillable = ['name', 'stamps_required', 'resets_cycle', 'is_active'];

    protected $casts = [
        'stamps_required' => 'integer',
        'resets_cycle' => 'boolean',
        'is_active' => 'boolean',
    ];
}
