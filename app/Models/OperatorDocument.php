<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperatorDocument extends Model
{
    protected $fillable = [
        'user_id',
        'app_id',
        'name',
        'filename',
        'path',
        'size',
        'type',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
