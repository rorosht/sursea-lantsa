<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForPassenger(Builder $query, ?int $userId, string $username): Builder
    {
        $normalizedUsername = strtolower(trim($username));

        return $query->where(function (Builder $subQuery) use ($userId, $normalizedUsername) {
            if ($userId) {
                $subQuery->where('user_id', $userId);
                if ($normalizedUsername !== '') {
                    $subQuery->orWhere(function (Builder $legacy) use ($normalizedUsername) {
                        $legacy->whereNull('user_id')->whereRaw('LOWER(username) = ?', [$normalizedUsername]);
                    });
                }
            } elseif ($normalizedUsername !== '') {
                $subQuery->whereRaw('LOWER(username) = ?', [$normalizedUsername]);
            } else {
                $subQuery->whereRaw('1 = 0');
            }
        });
    }
}
