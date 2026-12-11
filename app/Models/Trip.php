<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trip extends Model
{
    public const CLOSED_STATUSES = ['On Going', 'Arrived', 'Completed', 'Cancelled', 'Not Available'];
    public const TERMINAL_STATUSES = ['Arrived', 'Completed', 'Cancelled', 'Not Available'];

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
        'cargo_capacity',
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
     * Compute balanced Left and Right seat grid dimensions for any passenger capacity.
     *
     * @return array{left_rows: int, left_cols: int, right_rows: int, right_cols: int}
     */
    public static function dimensionsForCapacity(int $capacity): array
    {
        if ($capacity <= 0) {
            return ['left_rows' => 1, 'left_cols' => 1, 'right_rows' => 1, 'right_cols' => 1];
        }

        $leftTarget = (int) ceil($capacity / 2);
        $rightTarget = max(1, $capacity - $leftTarget);

        $fitSide = static function (int $target): array {
            $preferredCols = [4, 5, 3, 6, 2, 7, 8, 9, 10, 1];
            foreach ($preferredCols as $cols) {
                if ($target % $cols === 0) {
                    $rows = (int) ($target / $cols);
                    if ($rows >= 1 && $rows <= 20) {
                        return [$rows, $cols];
                    }
                }
            }

            $cols = min(4, max(1, $target));
            while ((int) ceil($target / $cols) > 20 && $cols < 10) {
                $cols++;
            }

            return [max(1, (int) ceil($target / $cols)), $cols];
        };

        [$leftRows, $leftCols] = $fitSide($leftTarget);
        [$rightRows, $rightCols] = $fitSide($rightTarget);

        return [
            'left_rows' => $leftRows,
            'left_cols' => $leftCols,
            'right_rows' => $rightRows,
            'right_cols' => $rightCols,
        ];
    }

    /**
     * Build the Left and Right side seat numbering grid for this trip's lantsa.
     *
     * @return array{left_rows: int, left_cols: int, right_rows: int, right_cols: int, left: array<int, array<int, string>>, right: array<int, array<int, string>>, all: array<int, string>}
     */
    public function seatGrid(): array
    {
        $capacity = max(0, (int) ($this->capacity ?? 0));
        if ($capacity === 0) {
            return [
                'left_rows' => 0,
                'left_cols' => 0,
                'right_rows' => 0,
                'right_cols' => 0,
                'left' => [],
                'right' => [],
                'all' => [],
            ];
        }

        $leftRows = max(1, (int) ($this->left_rows ?? 5));
        $leftCols = max(1, (int) ($this->left_cols ?? 4));
        $rightRows = max(1, (int) ($this->right_rows ?? 5));
        $rightCols = max(1, (int) ($this->right_cols ?? 4));

        $gridCapacity = ($leftRows * $leftCols) + ($rightRows * $rightCols);
        if ($gridCapacity !== $capacity) {
            $dims = self::dimensionsForCapacity($capacity);
            $leftRows = $dims['left_rows'];
            $leftCols = $dims['left_cols'];
            $rightRows = $dims['right_rows'];
            $rightCols = $dims['right_cols'];
        }

        $leftLimit = ($gridCapacity === $capacity)
            ? ($leftRows * $leftCols)
            : (int) ceil($capacity / 2);
        $rightLimit = max(0, $capacity - $leftLimit);

        $left = [];
        $right = [];
        $all = [];

        $num = 1;
        for ($r = 0; $r < $leftRows; $r++) {
            $row = [];
            for ($c = 0; $c < $leftCols; $c++) {
                if ($num > $leftLimit) {
                    break;
                }
                $code = 'L'.$num++;
                $row[] = $code;
                $all[] = $code;
            }
            if (! empty($row)) {
                $left[] = $row;
            }
        }

        $num = 1;
        for ($r = 0; $r < $rightRows; $r++) {
            $row = [];
            for ($c = 0; $c < $rightCols; $c++) {
                if ($num > $rightLimit) {
                    break;
                }
                $code = 'R'.$num++;
                $row[] = $code;
                $all[] = $code;
            }
            if (! empty($row)) {
                $right[] = $row;
            }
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
