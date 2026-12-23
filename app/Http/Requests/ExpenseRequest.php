<?php

namespace App\Http\Requests;

use App\Models\Category;
use App\Support\PayPeriod;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit an expense (PDF page 6).
 */
class ExpenseRequest extends FormRequest
{
    public const PAYMENT_METHODS = ['cash', 'jazzcash', 'easypaisa', 'card', 'bank', 'khata', 'other'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $editing = $this->isMethod('put') || $this->isMethod('patch');
        $required = $editing ? 'sometimes' : 'required';
        $today = PayPeriod::today()->toDateString();

        return [
            // Set by the app when an expense is saved offline, so sending it
            // again after a dropped connection never adds it twice.
            'id' => $editing ? ['prohibited'] : ['sometimes', 'uuid'],
            'amount' => [$required, 'integer', 'between:1,100000000'],
            'category_id' => [
                'bail',
                $required,
                'uuid',
                // Built-in or this household's own category only.
                function (string $attribute, mixed $value, Closure $fail) {
                    if (! Category::query()->whereKey($value)->exists()) {
                        $fail('Pick a category.');
                    }
                },
            ],
            'spent_on' => ['sometimes', 'date_format:Y-m-d', "before_or_equal:{$today}", 'after:2000-01-01'],
            'payment_method' => ['sometimes', Rule::in(self::PAYMENT_METHODS)],
            'note' => ['nullable', 'string', 'max:120'],
            'is_personal' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Enter an amount.',
            'amount.between' => 'Enter an amount.',
            'category_id.required' => 'Pick a category.',
            'category_id.uuid' => 'Pick a category.',
            'spent_on.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
