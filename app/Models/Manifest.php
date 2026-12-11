<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'seat_number',
        'cargo_qty',
        'cargo_desc',
        'total',
        'is_waitlist',
        'active_for_user',
        'status',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'is_waitlist' => 'boolean',
            'active_for_user' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_code', 'code');
    }

    public function scopeForVessel(Builder $query, string $vessel): Builder
    {
        return $query->where('lantsa', $vessel);
    }

    public function scopeByRef(Builder $query, string $ref): Builder
    {
        return $query->whereRaw('LOWER(ref) = ?', [strtolower(trim($ref))]);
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

    public function occupiesSeats(): bool
    {
        if (in_array($this->status, ['Cancelled', 'Waiting'], true)) {
            return false;
        }

        if ($this->is_waitlist) {
            return in_array($this->status, ['Moved to seat', 'Checked in', 'Reserved'], true);
        }

        return true;
    }
}
