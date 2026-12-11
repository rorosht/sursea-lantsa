<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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
        'cargo_fee',
        'status',
    ];

    public function scopeForVessel(Builder $query, string $vessel): Builder
    {
        return $query->where('lantsa', $vessel);
    }
}
