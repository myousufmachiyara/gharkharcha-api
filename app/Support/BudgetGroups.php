<?php

namespace App\Support;

/**
 * Display names for budget groups. Savings and buffer are money set aside,
 * not spending, so they are left out of "spent vs budgeted".
 */
class BudgetGroups
{
    public const LABELS = [
        'rent' => 'Rent',
        'groceries_daily' => 'Groceries & daily',
        'bills' => 'Bills',
        'school' => 'School',
        'transport' => 'Transport',
        'health' => 'Health',
        'other' => 'Other',
        'savings' => 'Savings',
        'buffer' => 'Buffer',
    ];

    public const SPENDING = [
        'rent', 'groceries_daily', 'bills', 'school', 'transport', 'health', 'other',
    ];

    public static function label(string $group): string
    {
        return self::LABELS[$group] ?? ucfirst(str_replace('_', ' ', $group));
    }
}
