<?php

namespace App\Http\Requests;

use App\Models\BudgetLine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The two onboarding screens (PDF pages 2 and 3) in one request.
 */
class CreateHouseholdRequest extends FormRequest
{
    public const SHOP_TYPES = ['kiryana', 'utility_store', 'superstore', 'online'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $rules = [
            'display_name' => ['required', 'string', 'max:60'],
            'adults' => ['required', 'integer', 'between:1,30'],
            'children' => ['required', 'integer', 'between:0,30'],
            'elders' => ['required', 'integer', 'between:0,30'],
            'food_preference' => ['required', Rule::in(['meat_3x', 'less_meat', 'vegetarian'])],
            'diabetic_friendly' => ['required', 'boolean'],
            'shop_types' => ['required', 'array', 'min:1'],
            'shop_types.*' => ['distinct', Rule::in(self::SHOP_TYPES)],
            'monthly_income' => ['required', 'integer', 'between:1,100000000'],
            'salary_day' => ['required', 'integer', 'between:1,31'],
            'city' => ['nullable', 'string', 'max:60'],
            'language' => ['nullable', Rule::in(['en', 'ur', 'roman_ur'])],
            'budget' => ['required', 'array'],
        ];

        foreach (BudgetLine::GROUPS as $group) {
            $rules["budget.{$group}"] = ['required', 'integer', 'min:0'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $total = array_sum(array_map(
                    fn ($group) => (int) $this->input("budget.{$group}"),
                    BudgetLine::GROUPS,
                ));

                if ($total > (int) $this->input('monthly_income')) {
                    $validator->errors()->add(
                        'budget',
                        'Your budget is more than your income. Lower an amount.',
                    );
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'display_name.required' => 'Enter your name.',
            'shop_types.required' => 'Pick at least one place you buy sauda.',
            'shop_types.min' => 'Pick at least one place you buy sauda.',
            'monthly_income.required' => 'Enter your household income per month.',
            'monthly_income.between' => 'Enter your household income per month.',
        ];
    }
}
