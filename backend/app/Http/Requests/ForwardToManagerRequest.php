<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is SUBMITTED and the revision
 * current (409), and whether it has quotations and the selected one is among them (422), are
 * checked under the row lock in ForwardRequest, as is whether assigned_manager_id is a Manager (422)
 * and whether the selected amount needs a second_manager_id (422).
 *
 * second_manager_id must be sent, as null when one approval is enough: the caller states that they
 * saw how many approvals the amount needs.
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
            'second_manager_id' => ['present', 'nullable', 'integer', 'min:1'],
        ];
    }
}
