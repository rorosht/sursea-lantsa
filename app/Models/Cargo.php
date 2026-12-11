<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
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

    /**
     * @param  array<int, string>  $cargoRefs
     */
    public function scopeForPassenger(Builder $query, ?int $userId, array $cargoRefs): Builder
    {
        return $query->where(function (Builder $subQuery) use ($userId, $cargoRefs) {
            if ($userId) {
                $subQuery->where('user_id', $userId);
                if (! empty($cargoRefs)) {
                    $subQuery->orWhere(function (Builder $legacy) use ($cargoRefs) {
                        $legacy->whereNull('user_id')->whereIn('ref', $cargoRefs);
                    });
                }
            } elseif (! empty($cargoRefs)) {
                $subQuery->whereIn('ref', $cargoRefs);
            } else {
                $subQuery->whereRaw('1 = 0');
            }
        });
    }
}
