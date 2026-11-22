<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cargo extends Model
{
    protected $fillable = [
        'ref',
        'user_id',
        'trip_code',
        'sender',
        'sender_contact',
        'receiver',
        'receiver_contact',
        'items',
        'qty',
        'route',
        'departure',
        'lantsa',
        'fee',
        'status',
    ];
}
