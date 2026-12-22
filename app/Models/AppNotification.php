<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppNotification extends Model
{
    use BelongsToHousehold, HasUuids;

    public const TRACKS_CREATOR = false;

    protected $fillable = [
        'household_id',
        'type',
        'level',
        'title',
        'body',
        'params',
        'action',
        'dedupe_key',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'params' => 'array',
        ];
    }
}
