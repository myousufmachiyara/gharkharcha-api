<?php

namespace Tests\Feature\Concerns;

use App\Models\Category;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

trait CreatesHouseholds
{
    /** Signs in a new user and runs onboarding. Returns the household id. */
    protected function newFamily(string $name = 'Ayesha', array $budget = []): string
    {
        Sanctum::actingAs(User::factory()->create());

        return $this->postJson('/api/households', [
            'display_name' => $name,
            'adults' => 2,
            'children' => 2,
            'elders' => 1,
            'food_preference' => 'meat_3x',
            'diabetic_friendly' => false,
            'shop_types' => ['kiryana'],
            'monthly_income' => 165000,
            'salary_day' => 1,
            'budget' => array_replace([
                'rent' => 34700, 'groceries_daily' => 42900, 'bills' => 14900,
                'school' => 13200, 'transport' => 9100, 'health' => 4600,
                'other' => 4500, 'savings' => 24800, 'buffer' => 16300,
            ], $budget),
        ])->assertCreated()->json('household.id');
    }

    protected function categoryId(string $key): string
    {
        return Category::withoutGlobalScopes()->whereNull('household_id')->where('key', $key)->value('id');
    }

    protected function addExpense(string $key, int $amount, string $date, array $extra = []): string
    {
        return $this->postJson('/api/expenses', array_merge([
            'category_id' => $this->categoryId($key),
            'amount' => $amount,
            'spent_on' => $date,
            'payment_method' => 'cash',
        ], $extra))->assertCreated()->json('expense.id');
    }
}
