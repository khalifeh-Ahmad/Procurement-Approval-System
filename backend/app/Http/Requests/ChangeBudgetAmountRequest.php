<?php

namespace App\Http\Requests;

use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the expected amount is still the current one
 * (409 BUDGET_CHANGED) and whether the new one is allowed (422) are checked under the row lock in
 * ChangeBudgetAmount. Every field is required: only the amount can change, always with a reason.
 */
class ChangeBudgetAmountRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['required', ...Money::INPUT_RULES],
            'expected_amount' => ['required', ...Money::INPUT_RULES],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.budget_reason')],
        ];
    }

    public function messages(): array
    {
        return [
            ...Money::inputMessages('amount', 'amount'),
            ...Money::inputMessages('expected_amount', 'expected amount'),
        ];
    }
}
