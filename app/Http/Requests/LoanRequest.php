<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit udhaar, a qist or a loan.
 */
class LoanRequest extends FormRequest
{
    public const KINDS = ['shop_udhaar', 'qist', 'personal_loan', 'bank_loan'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $editing = $this->isMethod('put') || $this->isMethod('patch');
        $required = $editing ? 'sometimes' : 'required';

        return [
            'kind' => [$required, Rule::in(self::KINDS)],
            'direction' => ['sometimes', Rule::in(['i_owe', 'owed_to_me'])],
            'counterparty' => [$required, 'string', 'max:80'],
            'principal' => [$required, 'integer', 'between:1,1000000000'],
            'monthly_payment' => ['nullable', 'integer', 'min:1', 'lte:principal'],
            'installments_total' => ['nullable', 'integer', 'between:1,360'],
            'due_day' => ['nullable', 'integer', 'between:1,31'],
            'clear_by' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:120'],
            // Only when adding: how much was already paid before using GharKharcha.
            'already_paid' => ['nullable', 'integer', 'min:0', 'lte:principal'],
        ];
    }

    public function messages(): array
    {
        return [
            'kind.required' => 'Pick udhaar, qist or loan.',
            'counterparty.required' => 'Enter the shop, item or person.',
            'principal.required' => 'Enter the total amount.',
            'principal.between' => 'Enter the total amount.',
            'monthly_payment.lte' => 'The monthly payment cannot be more than the total.',
            'already_paid.lte' => 'Already paid cannot be more than the total.',
        ];
    }
}
