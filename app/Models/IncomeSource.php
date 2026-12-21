<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class IncomeSource extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'member_id',
        'type',
        'label',
        'expected_amount',
        'safe_amount',
        'frequency',
        'due_day',
        'is_after_tax',
        'remind_if_late',
        'payer_name',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'expected_amount' => 'integer',
            'safe_amount' => 'integer',
            'due_day' => 'integer',
            'is_after_tax' => 'boolean',
            'remind_if_late' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(HouseholdMember::class, 'member_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class, 'source_id');
    }
}
