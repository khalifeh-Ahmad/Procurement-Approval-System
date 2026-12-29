<?php

namespace App\Http\Resources\Employee;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Status history as the Employee sees it (AC6.1): event, actor role and time. No actor names,
 * and never any restricted forwarding detail. `note` only ever holds employee-safe text. The query leaves
 * out every event that is not in AuditEvent::VISIBLE_TO_EMPLOYEE.
 *
 * The first approval of a two-level request is shown as LEVEL_1_APPROVED with its comment (v2.2); its
 * note is as employee-visible as a decision's. No level number, level count or threshold is added.
 *
 * Both Manager assignment events are shown as one generic MANAGER_ASSIGNMENT_CHANGED (decision B5):
 * the Employee learns that an approver changed, never who, at which level, nor why. The Employee path does not even
 * select the Manager columns or restricted_details (AuditEntry::EMPLOYEE_COLUMNS).
 *
 * @mixin AuditEntry
 */
class EmployeeHistoryEntry extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        return [
            'event' => $this->event->isAssignment() ? 'MANAGER_ASSIGNMENT_CHANGED' : $this->event->value,
            'from_status' => $this->from_status?->value,
            'to_status' => $this->to_status->value,
            'actor_role' => $this->actor_role->value,
            'occurred_at' => $this->iso($this->occurred_at),
            'note' => $this->note,
        ];
    }
}
