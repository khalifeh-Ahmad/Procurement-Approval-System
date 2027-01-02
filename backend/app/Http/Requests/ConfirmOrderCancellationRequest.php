<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether cancellation_request_id, the request whose reason the Manager
 * read, is still pending (409) is checked under the row lock in AnswerAboutOrder.
 */
class ConfirmOrderCancellationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'cancellation_request_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
