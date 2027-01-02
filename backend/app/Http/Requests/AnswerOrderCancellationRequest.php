<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Withdraw and decline. Input shape only (-> 422 VALIDATION_FAILED). Whether cancellation_request_id, the request the
 * caller saw, is still the current one (409) is checked under the row lock in AnswerAboutOrder.
 *
 * A whitespace-only reason is blank, as in AnswerOrderCorrectionRequest.
 */
class AnswerOrderCancellationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'cancellation_request_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.order_reason')],
        ];
    }
}
