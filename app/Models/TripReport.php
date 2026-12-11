<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TripReport extends Model
{
    protected $fillable = [
        'trip_code',
        'lantsa',
        'operator',
        'route',
        'port',
        'date',
        'departure',
        'arrival',
        'seat_capacity',
        'cargo_capacity',
        'passengers_count',
        'checked_in_passengers',
        'passenger_revenue',
        'cargo_items',
        'cargo_revenue',
        'gross_revenue',
        'status',
        'passenger_records',
        'cargo_records',
        'arrived_at',
    ];

    protected function casts(): array
    {
        return [
            'passenger_records' => 'array',
            'cargo_records' => 'array',
            'arrived_at' => 'datetime',
        ];
    }

    public function scopeForVessel(Builder $query, string $vessel): Builder
    {
        return $query->where('lantsa', $vessel);
    }
}
