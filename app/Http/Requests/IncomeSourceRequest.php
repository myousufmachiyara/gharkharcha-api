<?php

namespace App\Http\Requests;

use App\Models\HouseholdMember;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit an income source (PDF page 19).
 */
class IncomeSourceRequest extends FormRequest
{
    public const TYPES = [
        'salary', 'part_time', 'daily_wages', 'freelance', 'business', 'rental',
        'investment', 'pension', 'remittance', 'farming', 'govt_support', 'bonus_gift',
    ];

    public const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly', 'varies'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $editing = $this->isMethod('put') || $this->isMethod('patch');
        $required = $editing ? 'sometimes' : 'required';

        return [
            'type' => [$required, Rule::in(self::TYPES)],
            'label' => [$required, 'string', 'max:60'],
            'expected_amount' => [$required, 'integer', 'between:1,100000000'],
            'safe_amount' => ['nullable', 'integer', 'min:0', 'lte:expected_amount'],
            'frequency' => [$required, Rule::in(self::FREQUENCIES)],
            'due_day' => ['nullable', 'integer', 'between:1,31'],
            'is_after_tax' => ['sometimes', 'boolean'],
            'remind_if_late' => ['sometimes', 'boolean'],
            'payer_name' => ['nullable', 'string', 'max:60'],
            'active' => ['sometimes', 'boolean'],
            'member_id' => [
                'bail',
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail) {
                    // Only someone in this household.
                    if (! HouseholdMember::query()->whereKey($value)->exists()) {
                        $fail('Pick who receives this income.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'Pick the type of income.',
            'label.required' => 'Give this income a name.',
            'expected_amount.required' => 'Enter the amount.',
            'expected_amount.between' => 'Enter the amount.',
            'safe_amount.lte' => 'The low-month amount cannot be more than the usual amount.',
        ];
    }
}
