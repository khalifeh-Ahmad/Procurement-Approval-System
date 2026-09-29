<?php

namespace App\Http\Resources\Staff;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Http\Resources\Concerns\FormatsDates;
use App\Http\Resources\ItemResource;
use App\Models\PurchaseRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement/Manager request detail (AC6.3). Contains only data that exists yet;
 * the forwarding slice adds forwarding and the history forwarding_snapshot.
 *
 * @mixin PurchaseRequest
 */
class StaffRequestDetail extends JsonResource
{
    use FormatsDates;

    /** Loads exactly the relations this resource renders. */
    public static function for(PurchaseRequest $purchaseRequest): self
    {
        return new self($purchaseRequest->load(['owner', 'items', 'quotations', 'auditEntries.actor']));
    }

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
            'quotation_revision' => $this->quotation_revision,
            'quotations' => QuotationResource::collection($this->quotations),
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
            'allowed_actions' => $this->allowedActions($request),
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    /** UI hint only; the server enforces every action. Forward and decisions arrive in later slices. */
    private function allowedActions(Request $request): array
    {
        if ($request->user()?->role === Role::Procurement && $this->status === RequestStatus::Submitted) {
            return ['add_quotation', 'update_quotation', 'delete_quotation'];
        }

        return [];
    }

    private function actorOf($entry): array
    {
        return ['id' => $entry->actor->id, 'name' => $entry->actor->name, 'role' => $entry->actor_role->value];
    }
}
