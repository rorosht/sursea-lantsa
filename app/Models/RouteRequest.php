<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RouteRequest extends Model
{
    protected $fillable = [
        'code',
        'user_id',
        'business',
        'operator',
        'lantsa',
        'route',
        'port',
        'fare',
        'cargo_fee',
        'type',
        'seats',
        'notes',
        'status',
        'operator_status',
    ];
}
