<?php

namespace App\Http\Resources\Employee;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Http\Resources\Concerns\FormatsDates;
use App\Http\Resources\ItemResource;
use App\Models\PurchaseRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Employee request detail. Explicit allow-list (AC6.1, AC6.2, D11): it must never contain
 * quotations, suppliers, amounts, the selected quotation or the recommendation reason.
 * Contract tests assert the exact key set.
 *
 * @mixin PurchaseRequest
 */
class EmployeeRequestDetail extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        $decision = $this->auditEntries->first(
            fn ($entry) => in_array($entry->event, [AuditEvent::Approved, AuditEvent::Rejected], true)
        );

        return [
            'id' => $this->id,
            'title' => $this->title,
            'justification' => $this->justification,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'items' => ItemResource::collection($this->items),
            'decision' => $decision === null ? null : [
                'outcome' => $decision->to_status->value,
                'note' => $decision->note,
                'decided_at' => $this->iso($decision->occurred_at),
            ],
            'history' => EmployeeHistoryEntry::collection($this->auditEntries),
            'allowed_actions' => $this->status === RequestStatus::Draft ? ['edit', 'submit'] : [],
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
