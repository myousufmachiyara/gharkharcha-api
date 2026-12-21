<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use BelongsToHousehold, HasUuids, SoftDeletes;

    protected $fillable = [
        'category_id',
        'member_id',
        'amount',
        'spent_on',
        'payment_method',
        'note',
        'is_personal',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'spent_on' => 'date',
            'is_personal' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(HouseholdMember::class, 'member_id');
    }
}
