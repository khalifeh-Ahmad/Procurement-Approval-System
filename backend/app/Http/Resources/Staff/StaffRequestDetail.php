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
 * Procurement/Manager request detail (AC6.3). `forwarding` and each history entry's
 * `forwarding_snapshot` are staff-only (AC6.2).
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
        $forwarded = $this->auditEntries->first(fn ($entry) => $entry->event === AuditEvent::Forwarded);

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
            // Who forwarded and when come from the FORWARDED audit entry, the single record of it.
            'forwarding' => $this->selected_quotation_id === null ? null : [
                'selected_quotation_id' => $this->selected_quotation_id,
                'recommendation_reason' => $this->recommendation_reason,
                'forwarded_by' => $forwarded === null ? null : $this->actorOf($forwarded),
                'forwarded_at' => $this->iso($forwarded?->occurred_at),
            ],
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
                'forwarding_snapshot' => $this->snapshotOf($entry),
            ])->all(),
            'allowed_actions' => $this->allowedActions($request),
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    /** UI hint only; the server enforces every action. */
    private function allowedActions(Request $request): array
    {
        $role = $request->user()?->role;

        if ($role === Role::Manager && $this->status === RequestStatus::PendingApproval) {
            return ['approve', 'reject'];
        }

        if ($role === Role::Procurement && $this->status === RequestStatus::Submitted) {
            // Forward is offered only once there is a quotation to select; the action still
            // refuses a forward without one (422 NO_QUOTATIONS).
            return $this->quotations->isEmpty()
                ? ['add_quotation', 'update_quotation', 'delete_quotation']
                : ['add_quotation', 'update_quotation', 'delete_quotation', 'forward'];
        }

        return [];
    }

    /** Fixed key order (MySQL JSON does not keep it); null for every event but FORWARDED. */
    private function snapshotOf($entry): ?array
    {
        $details = $entry->restricted_details;

        if ($details === null) {
            return null;
        }

        return [
            'selected_quotation_id' => $details['selected_quotation_id'],
            'supplier_name' => $details['supplier_name'],
            'total_amount' => $details['total_amount'],
            'currency' => $details['currency'],
            'recommendation_reason' => $details['recommendation_reason'],
            'quotation_revision' => $details['quotation_revision'],
        ];
    }

    private function actorOf($entry): array
    {
        return ['id' => $entry->actor->id, 'name' => $entry->actor->name, 'role' => $entry->actor_role->value];
    }
}
