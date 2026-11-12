<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is SUBMITTED and the revision
 * current (409), and whether it has quotations and the selected one is among them (422), are
 * checked under the row lock in ForwardRequest, as is whether assigned_manager_id is a Manager (422).
 *
 * A whitespace-only reason is blank: the global TrimStrings/ConvertEmptyStringsToNull middleware
 * turns it into null, which `required` refuses.
 */
class ForwardToManagerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'selected_quotation_id' => ['required', 'integer', 'min:1'],
            'recommendation_reason' => ['required', 'string', 'max:'.config('procurement.limits.recommendation_reason')],
            'expected_quotation_revision' => ['required', 'integer', 'min:0'],
            'assigned_manager_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
