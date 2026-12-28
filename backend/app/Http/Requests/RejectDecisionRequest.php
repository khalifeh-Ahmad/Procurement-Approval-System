<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is PENDING_APPROVAL and still at
 * expected_approval_level, the level the Manager saw (409), is checked under the row lock in
 * DecideRequest.
 *
 * A whitespace-only reason is blank: the global TrimStrings/ConvertEmptyStringsToNull middleware
 * turns it into null, which `required` refuses.
 */
class RejectDecisionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'expected_approval_level' => ['required', 'integer', Rule::in([1, 2])],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.decision_note')],
        ];
    }
}
