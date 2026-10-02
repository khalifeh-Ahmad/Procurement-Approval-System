<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is PENDING_APPROVAL (409) is
 * checked under the row lock in DecideRequest.
 *
 * A whitespace-only reason is blank: the global TrimStrings/ConvertEmptyStringsToNull middleware
 * turns it into null, which `required` refuses.
 */
class RejectDecisionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.decision_note')],
        ];
    }
}
