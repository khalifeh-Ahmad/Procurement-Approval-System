<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Withdraw and decline. Input shape only (-> 422 VALIDATION_FAILED). Whether correction_request_id, the request the
 * caller saw, is still the current one (409) is checked under the row lock in SettleOrderCorrection.
 *
 * A whitespace-only reason is blank: the global TrimStrings/ConvertEmptyStringsToNull middleware
 * turns it into null, which `required` refuses.
 */
class AnswerOrderCorrectionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'correction_request_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.order_reason')],
        ];
    }
}
