<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Lantsa extends Model
{
    protected $fillable = [
        'code',
        'lantsa',
        'operator',
        'type',
        'route',
        'port',
        'seats',
        'cargo_limit',
        'fare',
        'status',
    ];
}
