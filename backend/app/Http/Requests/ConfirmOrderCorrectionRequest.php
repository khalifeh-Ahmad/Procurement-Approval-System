<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether correction_request_id, the request whose reason the Manager
 * read, is still pending (409) is checked under the row lock in SettleOrderCorrection.
 */
class ConfirmOrderCorrectionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'correction_request_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
