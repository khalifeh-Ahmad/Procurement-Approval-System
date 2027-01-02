<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Ask for a correction or a cancellation. Input shape only (-> 422 VALIDATION_FAILED). Whether order_id and
 * replaces_request_id are still what the caller saw (409) is checked under the row lock in AskAboutOrder.
 *
 * replaces_request_id must be sent, as null when the caller saw no pending or declined request. A whitespace-only reason is
 * blank: the global TrimStrings/ConvertEmptyStringsToNull middleware turns it into null, which `required` refuses.
 */
class AskAboutOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'order_id' => ['required', 'integer', 'min:1'],
            'replaces_request_id' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.order_reason')],
        ];
    }
}
