<?php

namespace App\Http\Requests;

use App\Enums\RequestStatus;
use App\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * assigned_to (staff only):
 *   me   - requests whose level-1 Manager is the caller, in any status (Managers only)
 *   none - requests with no Manager (with status=PENDING_APPROVAL: legacy requests to assign)
 * approver (Managers only):
 *   me   - requests whose Manager at level 1 or level 2 is the caller, in any status
 * actionable_for (Managers only):
 *   me   - requests awaiting the caller's decision now (PurchaseRequest::scopeActionableFor)
 * All filters are combined with AND, so actionable_for with another status finds nothing.
 */
class ListRequestsRequest extends FormRequest
{
    public function rules(): array
    {
        $role = $this->user()->role;
        $managersOnlyMe = $role === Role::Manager ? ['sometimes', Rule::in(['me'])] : ['missing'];

        return [
            'status' => ['sometimes', Rule::enum(RequestStatus::class)],
            'assigned_to' => match ($role) {
                Role::Manager => ['sometimes', Rule::in(['me', 'none'])],
                Role::Procurement => ['sometimes', Rule::in(['none'])],
                default => ['prohibited'],
            },
            'approver' => $managersOnlyMe,
            'actionable_for' => $managersOnlyMe,
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
