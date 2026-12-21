<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Household extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'city',
        'area',
        'plan',
        'plan_renews_at',
        'salary_day',
        'monthly_income_estimate',
        'adults_count',
        'children_count',
        'elders_count',
        'food_preference',
        'diabetic_friendly',
        'shop_types',
        'language',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'plan_renews_at' => 'datetime',
            'salary_day' => 'integer',
            'monthly_income_estimate' => 'integer',
            'adults_count' => 'integer',
            'children_count' => 'integer',
            'elders_count' => 'integer',
            'diabetic_friendly' => 'boolean',
            'shop_types' => 'array',
        ];
    }

    public function members(): HasMany
    {
        // Explicit where: the household global scope is not needed here.
        return $this->hasMany(HouseholdMember::class)->withoutGlobalScope('household');
    }

    public function budgetLines(): HasMany
    {
        return $this->hasMany(BudgetLine::class)->withoutGlobalScope('household');
    }

    public function peopleCount(): int
    {
        return $this->adults_count + $this->children_count + $this->elders_count;
    }
}
