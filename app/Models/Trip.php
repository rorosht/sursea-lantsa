<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Trip extends Model
{
    protected $fillable = [
        'code',
        'departure',
        'arrival',
        'date',
        'route',
        'port',
        'lantsa',
        'operator',
        'capacity',
        'reserved',
        'seats_left',
        'cargo_count',
        'status',
        'op_status',
    ];
}
