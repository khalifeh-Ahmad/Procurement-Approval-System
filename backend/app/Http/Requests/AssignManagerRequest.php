<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is PENDING_APPROVAL (409), whether
 * the expected Manager is still the current one (409 ASSIGNMENT_CHANGED) and whether the new user is
 * a Manager other than the current one (422) are checked under the row lock in AssignManager.
 *
 * expected_assigned_manager_id must be sent, as null for a request that has no Manager yet: the
 * caller states which assignment it is replacing. A whitespace-only reason is blank (TrimStrings /
 * ConvertEmptyStringsToNull), which `required` refuses.
 */
class AssignManagerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'assigned_manager_id' => ['required', 'integer', 'min:1'],
            'expected_assigned_manager_id' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.assignment_reason')],
        ];
    }
}
