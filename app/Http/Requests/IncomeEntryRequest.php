<?php

namespace App\Http\Requests;

use App\Models\HouseholdMember;
use App\Support\PayPeriod;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Money received once: a remittance, bonus or gift.
 * spread_months > 1 counts it over the following months instead of this one.
 */
class IncomeEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $today = PayPeriod::today()->toDateString();

        return [
            'amount' => ['required', 'integer', 'between:1,100000000'],
            'received_on' => ['sometimes', 'date_format:Y-m-d', "before_or_equal:{$today}"],
            'spread_months' => ['sometimes', 'integer', 'between:1,24'],
            'note' => ['required', 'string', 'max:120'],
            'member_id' => [
                'bail',
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail) {
                    if (! HouseholdMember::query()->whereKey($value)->exists()) {
                        $fail('Pick who received this money.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Enter the amount.',
            'note.required' => 'Say what this money is, e.g. Remittance from Bilal bhai.',
            'received_on.before_or_equal' => 'The date cannot be in the future.',
        ];
    }
}
