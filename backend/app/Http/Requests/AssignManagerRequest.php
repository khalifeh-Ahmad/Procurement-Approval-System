<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is PENDING_APPROVAL (409), whether
 * level 1 is still open (409 APPROVAL_LEVEL_CHANGED), whether the expected Manager is still that
 * level's (409 ASSIGNMENT_CHANGED), whether the request has that level and whether the new user is a
 * Manager of neither level (422) are checked under the row lock in AssignManager.
 *
 * expected_assigned_manager_id is the current Manager of `level`. It must be sent, as null for a
 * request that has no Manager yet: the caller states which assignment it is replacing. A
 * whitespace-only reason is blank (TrimStrings / ConvertEmptyStringsToNull), which `required` refuses.
 */
class AssignManagerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'level' => ['required', 'integer', Rule::in([1, 2])],
            'assigned_manager_id' => ['required', 'integer', 'min:1'],
            'expected_assigned_manager_id' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.config('procurement.limits.assignment_reason')],
        ];
    }
}
