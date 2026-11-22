<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Manifest extends Model
{
    protected $fillable = [
        'ref',
        'user_id',
        'username',
        'trip_code',
        'name',
        'contact',
        'route',
        'departure',
        'date',
        'lantsa',
        'passengers',
        'cargo_qty',
        'cargo_desc',
        'total',
        'is_waitlist',
        'active_for_user',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_waitlist' => 'boolean',
            'active_for_user' => 'boolean',
        ];
    }
}
