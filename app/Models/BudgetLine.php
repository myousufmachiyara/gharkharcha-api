<?php

namespace App\Models;

use App\Models\Concerns\BelongsToHousehold;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BudgetLine extends Model
{
    use BelongsToHousehold, HasUuids;

    public const TRACKS_CREATOR = false;

    public const GROUPS = [
        'rent', 'groceries_daily', 'bills', 'school', 'transport',
        'health', 'other', 'savings', 'buffer',
    ];

    protected $fillable = [
        'household_id',
        'budget_group',
        'monthly_amount',
    ];

    protected function casts(): array
    {
        return [
            'monthly_amount' => 'integer',
        ];
    }
}
