<?php

namespace App\Http\Resources\Staff;

use App\Enums\AuditEvent;
use App\Http\Resources\Concerns\FormatsDates;
use App\Http\Resources\ItemResource;
use App\Models\PurchaseRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement/Manager request detail (AC6.3). Slice 1 contains only data that exists yet;
 * the Procurement slice adds quotation_revision, quotations and forwarding.
 *
 * @mixin PurchaseRequest
 */
class StaffRequestDetail extends JsonResource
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
            'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
            'items' => ItemResource::collection($this->items),
            'decision' => $decision === null ? null : [
                'outcome' => $decision->to_status->value,
                'note' => $decision->note,
                'decided_by' => $this->actorOf($decision),
                'decided_at' => $this->iso($decision->occurred_at),
            ],
            'history' => $this->auditEntries->map(fn ($entry) => [
                'event' => $entry->event->value,
                'from_status' => $entry->from_status?->value,
                'to_status' => $entry->to_status->value,
                'actor' => $this->actorOf($entry),
                'occurred_at' => $this->iso($entry->occurred_at),
                'note' => $entry->note,
            ])->all(),
            // Staff actions (quote, forward, decide) arrive in later slices.
            'allowed_actions' => [],
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    private function actorOf($entry): array
    {
        return ['id' => $entry->actor->id, 'name' => $entry->actor->name, 'role' => $entry->actor_role->value];
    }
}
