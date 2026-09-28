<?php

namespace App\Http\Resources\Employee;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Status history as the Employee sees it (AC6.1): event, actor role and time. No actor names,
 * and never any restricted forwarding detail. `note` only ever holds employee-safe text.
 *
 * @mixin AuditEntry
 */
class EmployeeHistoryEntry extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        return [
            'event' => $this->event->value,
            'from_status' => $this->from_status?->value,
            'to_status' => $this->to_status->value,
            'actor_role' => $this->actor_role->value,
            'occurred_at' => $this->iso($this->occurred_at),
            'note' => $this->note,
        ];
    }
}
