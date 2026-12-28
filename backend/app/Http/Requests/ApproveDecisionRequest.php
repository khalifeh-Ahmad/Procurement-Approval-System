<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is PENDING_APPROVAL and still at
 * expected_approval_level, the level the Manager saw (409), is checked under the row lock in
 * DecideRequest.
 *
 * The comment is optional. A missing, empty or whitespace-only comment is stored as null
 * (API contract §8.4): the global TrimStrings/ConvertEmptyStringsToNull middleware turns blank
 * text into null.
 */
class ApproveDecisionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'expected_approval_level' => ['required', 'integer', Rule::in([1, 2])],
            'comment' => ['nullable', 'string', 'max:'.config('procurement.limits.decision_note')],
        ];
    }
}
