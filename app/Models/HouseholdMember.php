<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class HouseholdMember extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    public const TRACKS_CREATOR = false;

    protected $fillable = [
        'household_id',
        'user_id',
        'display_name',
        'age_group',
        'role',
        'is_earner',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_earner' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
