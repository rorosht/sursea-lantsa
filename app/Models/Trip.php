<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trip extends Model
{
    public const CLOSED_STATUSES = ['On Going', 'Completed', 'Cancelled', 'Not Available'];
    public const TERMINAL_STATUSES = ['Completed', 'Cancelled', 'Not Available'];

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
        'left_rows',
        'left_cols',
        'right_rows',
        'right_cols',
        'reserved',
        'seats_left',
        'cargo_count',
        'status',
        'op_status',
    ];

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class, 'trip_code', 'code');
    }

    public function cargos(): HasMany
    {
        return $this->hasMany(Cargo::class, 'trip_code', 'code');
    }

    public function scopeForVessel(Builder $query, string $vessel): Builder
    {
        return $query->where('lantsa', $vessel);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->whereNotIn('op_status', self::CLOSED_STATUSES);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true)
            || in_array($this->op_status, self::CLOSED_STATUSES, true);
    }

    public function isTerminallyClosed(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true)
            || in_array($this->op_status, self::TERMINAL_STATUSES, true);
    }

    public function isCancelled(): bool
    {
        return $this->status === 'Cancelled' || $this->op_status === 'Cancelled';
    }

    /**
     * Build the Left and Right side seat numbering grid for this trip's lantsa.
     *
     * @return array{left_rows: int, left_cols: int, right_rows: int, right_cols: int, left: array<int, array<int, string>>, right: array<int, array<int, string>>, all: array<int, string>}
     */
    public function seatGrid(): array
    {
        $leftRows = max(1, (int) ($this->left_rows ?? 5));
        $leftCols = max(1, (int) ($this->left_cols ?? 4));
        $rightRows = max(1, (int) ($this->right_rows ?? 5));
        $rightCols = max(1, (int) ($this->right_cols ?? 4));

        $left = [];
        $right = [];
        $all = [];

        $num = 1;
        for ($r = 0; $r < $leftRows; $r++) {
            $row = [];
            for ($c = 0; $c < $leftCols; $c++) {
                $code = 'L'.$num++;
                $row[] = $code;
                $all[] = $code;
            }
            $left[] = $row;
        }

        $num = 1;
        for ($r = 0; $r < $rightRows; $r++) {
            $row = [];
            for ($c = 0; $c < $rightCols; $c++) {
                $code = 'R'.$num++;
                $row[] = $code;
                $all[] = $code;
            }
            $right[] = $row;
        }

        return [
            'left_rows' => $leftRows,
            'left_cols' => $leftCols,
            'right_rows' => $rightRows,
            'right_cols' => $rightCols,
            'left' => $left,
            'right' => $right,
            'all' => $all,
        ];
    }
}
