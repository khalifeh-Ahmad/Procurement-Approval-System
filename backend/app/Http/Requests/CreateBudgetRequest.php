<?php

namespace App\Http\Requests;

use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the department already has a budget for that year
 * and currency (409 BUDGET_EXISTS) is decided by the unique key in CreateBudget.
 *
 * A whitespace-only reason is blank (TrimStrings / ConvertEmptyStringsToNull), which `required` refuses.
 */
class CreateBudgetRequest extends FormRequest
{
    public function rules(): array
    {
        $year = now()->utc()->year;

        return [
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')],
            'year' => ['required', 'integer', Rule::in([$year, $year + 1])],
            'currency' => ['required', 'string', Rule::in(config('procurement.currencies'))],
            'amount' => ['required', ...Money::INPUT_RULES],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.budget_reason')],
        ];
    }

    public function messages(): array
    {
        return [
            'year.in' => 'The year must be the current or the next calendar year (UTC).',
            ...Money::inputMessages('amount', 'amount'),
        ];
    }

    public function attributes(): array
    {
        return ['department_id' => 'department'];
    }
}
