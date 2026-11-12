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
 * Procurement/Manager request detail (AC6.3). `assigned_manager`, `forwarding` and each history
 * entry's `forwarding_snapshot` and `assignment` are staff-only (AC6.2).
 *
 * `assigned_manager` is the CURRENT Manager; `forwarding_snapshot.assigned_manager` is the one chosen
 * at forwarding time and never changes. They differ after a MANAGER_REASSIGNED entry.
 *
 * @mixin PurchaseRequest
 */
class StaffRequestDetail extends JsonResource
{
    use FormatsDates;

    /** Loads exactly the relations this resource renders. */
    public static function for(PurchaseRequest $purchaseRequest): self
    {
        return new self($purchaseRequest->load([
            'owner', 'assignedManager', 'items', 'quotations',
            'auditEntries.actor', 'auditEntries.previousManager', 'auditEntries.assignedManager',
        ]));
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
            'assigned_manager' => $this->userRef($this->assignedManager),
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
                'assignment' => $this->assignmentOf($entry),
            ])->all(),
            'allowed_actions' => $this->allowedActions($request),
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }

    /** UI hint only; the server enforces every action. */
    private function allowedActions(Request $request): array
    {
        $user = $request->user();
        $role = $user?->role;

        // Every Manager sees the request; only the assigned one may decide it.
        if ($role === Role::Manager && $this->status === RequestStatus::PendingApproval) {
            return $this->assigned_manager_id !== null && $this->assigned_manager_id === $user->id ? ['approve', 'reject'] : [];
        }

        if ($role === Role::Procurement && $this->status === RequestStatus::PendingApproval) {
            return ['assign_manager'];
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
        if ($entry->event !== AuditEvent::Forwarded) {
            return null;
        }

        $details = $entry->restricted_details;

        return [
            'selected_quotation_id' => $details['selected_quotation_id'],
            'supplier_name' => $details['supplier_name'],
            'total_amount' => $details['total_amount'],
            'currency' => $details['currency'],
            'recommendation_reason' => $details['recommendation_reason'],
            'quotation_revision' => $details['quotation_revision'],
            // Absent on entries written before Manager assignment existed.
            'assigned_manager' => isset($details['assigned_manager_id'])
                ? ['id' => $details['assigned_manager_id'], 'name' => $details['assigned_manager_name']]
                : null,
        ];
    }

    /** Null for every event but MANAGER_ASSIGNED / MANAGER_REASSIGNED. */
    private function assignmentOf($entry): ?array
    {
        if (! $entry->event->isAssignment()) {
            return null;
        }

        return [
            'previous_manager' => $this->userRef($entry->previousManager),
            'assigned_manager' => $this->userRef($entry->assignedManager),
            'reason' => $entry->restricted_details['reason'],
        ];
    }

    private function userRef($user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name];
    }

    private function actorOf($entry): array
    {
        return ['id' => $entry->actor->id, 'name' => $entry->actor->name, 'role' => $entry->actor_role->value];
    }
}
