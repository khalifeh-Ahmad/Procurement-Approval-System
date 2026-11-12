<?php

namespace App\Http\Requests;

use App\Enums\RequestStatus;
use App\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * assigned_to (staff only):
 *   me   - requests whose current Manager is the caller (Managers only: the Manager inbox)
 *   none - requests with no Manager (with status=PENDING_APPROVAL: legacy requests to assign)
 */
class ListRequestsRequest extends FormRequest
{
    public function rules(): array
    {
        $role = $this->user()->role;

        return [
            'status' => ['sometimes', Rule::enum(RequestStatus::class)],
            'assigned_to' => match ($role) {
                Role::Manager => ['sometimes', Rule::in(['me', 'none'])],
                Role::Procurement => ['sometimes', Rule::in(['none'])],
                default => ['prohibited'],
            },
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
