<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PassengerTransaction extends Model
{
    protected $fillable = [
        'tx_code',
        'user_id',
        'username',
        'ref',
        'category',
        'type',
        'name',
        'contact',
        'sender',
        'sender_contact',
        'receiver',
        'receiver_contact',
        'route',
        'date',
        'lantsa',
        'passengers',
        'cargo_qty',
        'qty',
        'items',
        'total',
        'status',
    ];
}
