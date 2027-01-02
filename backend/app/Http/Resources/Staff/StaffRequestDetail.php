<?php

namespace App\Http\Resources\Staff;

use App\Enums\AuditEvent;
use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Http\Resources\BudgetResource;
use App\Http\Resources\Concerns\FormatsDates;
use App\Http\Resources\ItemResource;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Support\ApprovalPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement/Manager request detail (AC6.3). `department`, `budget`, `assigned_manager`, `approval`,
 * `approval_policy`, `forwarding`, `approved_before_orders`, `order`, `orders_recorded_in_error`, every `approval_level`
 * and each history entry's `forwarding_snapshot`, `assignment` and `order` are staff-only (AC6.2).
 *
 * `assigned_manager` (level 1) and `approval.second_manager` (level 2) are the CURRENT Managers;
 * `forwarding_snapshot` holds the ones chosen at forwarding time and never changes. They differ after
 * a MANAGER_REASSIGNED entry.
 *
 * @mixin PurchaseRequest
 */
class StaffRequestDetail extends JsonResource
{
    use FormatsDates;

    /** @param  ?Budget  $budget  while SUBMITTED the one forwarding would use now, afterwards the one it used */
    public function __construct(PurchaseRequest $purchaseRequest, private ?Budget $budget)
    {
        parent::__construct($purchaseRequest);
    }

    /** Loads exactly the relations this resource renders, and reads the budget as it is now. */
    public static function for(PurchaseRequest $purchaseRequest): self
    {
        $budget = $purchaseRequest->status === RequestStatus::Submitted
            ? Budget::query()->of($purchaseRequest->department_id, now()->utc()->year, $purchaseRequest->currency)
            : $purchaseRequest->budget();

        $purchaseRequest->load([
            'owner', 'department', 'assignedManager', 'secondManager', 'items', 'quotations',
            'order.items', 'ordersRecordedInError',
            'auditEntries.actor', 'auditEntries.previousManager', 'auditEntries.assignedManager',
        ]);

        // The budget is always one of the request's own department.
        return new self($purchaseRequest, $budget->first()?->setRelation('department', $purchaseRequest->department));
    }

    public function toArray(Request $request): array
    {
        $decision = $this->auditEntries->first(
            fn ($entry) => in_array($entry->event, [AuditEvent::Approved, AuditEvent::Rejected], true)
        );
        $submitted = $this->status === RequestStatus::Submitted;
        $forwarded = $this->auditEntries->first(fn ($entry) => $entry->event === AuditEvent::Forwarded);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'justification' => $this->justification,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
            // The owner's department when submitting. Null: forwarded before departments existed.
            'department' => $this->department === null ? null : ['id' => $this->department->id, 'name' => $this->department->name],
            // Null: none exists yet (SUBMITTED), or forwarded before budgets were used.
            'budget' => $this->budget === null ? null : BudgetResource::figures($this->budget),
            'assigned_manager' => $this->userRef($this->assignedManager),
            'approval' => $this->approval_levels === null ? null : [
                'levels' => $this->approval_levels,
                'current_level' => $this->current_approval_level,
                // The threshold frozen at forwarding. Null: forwarded before the policy, one level.
                'threshold' => $this->approval_threshold === null ? null : ['amount' => $this->approval_threshold, 'currency' => $this->currency],
                'second_manager' => $this->userRef($this->secondManager),
            ],
            // What forwarding would apply now; once forwarded, `approval.threshold` is what counts.
            'approval_policy' => $submitted ? ['amount' => ApprovalPolicy::thresholdFor($this->currency), 'currency' => $this->currency] : null,
            'items' => ItemResource::collection($this->items),
            'quotation_revision' => $this->quotation_revision,
            'quotations' => $this->quotations->map(fn ($quotation) => new QuotationResource($quotation, $submitted, $this->budget))->all(),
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
                'approval_level' => $this->approvalLevelOf($decision),
            ],
            // Approved before orders were recorded here: `order` stays null, and that says nothing about a purchase.
            'approved_before_orders' => $this->approved_before_orders,
            'order' => $this->order === null ? null : [
                'id' => $this->order->id,
                'status' => $this->order->status->value,
                'placed_on' => $this->order->placed_on,
                'supplier_name' => $this->order->supplier_name,
                'total_amount' => $this->order->total_amount,
                'currency' => $this->order->currency,
                'items' => $this->order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'received_quantity' => $item->received_quantity,
                ])->all(),
                'unsettled_request' => $this->unsettledRequest(),
            ],
            'orders_recorded_in_error' => $this->ordersRecordedInError->map(fn ($order) => [
                'id' => $order->id,
                'placed_on' => $order->placed_on,
            ])->all(),
            'history' => $this->auditEntries->map(fn ($entry) => [
                'event' => $entry->event->value,
                'from_status' => $entry->from_status?->value,
                'to_status' => $entry->to_status->value,
                'actor' => $this->actorOf($entry),
                'occurred_at' => $this->iso($entry->occurred_at),
                'note' => $entry->note,
                'forwarding_snapshot' => $this->snapshotOf($entry),
                'assignment' => $this->assignmentOf($entry),
                'approval_level' => $this->approvalLevelOf($entry),
                'order' => $this->orderDetailsOf($entry),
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

        // Every Manager sees the request; only the Manager of the current level may decide it.
        if ($role === Role::Manager && $this->status === RequestStatus::PendingApproval) {
            return $this->currentApproverId() === $user->id ? ['approve', 'reject'] : [];
        }

        if ($role === Role::Procurement && $this->status === RequestStatus::PendingApproval) {
            // Level 1 is frozen once it has approved.
            return [
                ...($this->current_approval_level === 1 ? ['assign_manager'] : []),
                ...($this->approval_levels === 2 ? ['assign_second_manager'] : []),
            ];
        }

        if ($role === Role::Procurement && $this->status === RequestStatus::Submitted) {
            // Forward is offered only once there is a quotation to select; the action still
            // refuses a forward without one (422 NO_QUOTATIONS).
            return $this->quotations->isEmpty()
                ? ['add_quotation', 'update_quotation', 'delete_quotation']
                : ['add_quotation', 'update_quotation', 'delete_quotation', 'forward'];
        }

        if ($role === Role::Procurement && $this->status === RequestStatus::Approved) {
            return match ($this->order?->status) {
                null => $this->approved_before_orders ? [] : ['issue_order'],
                OrderStatus::Issued => ['request_order_cancellation', 'request_order_correction'],
                // Asking for the other kind replaces the current one.
                OrderStatus::CorrectionRequested => ['withdraw_order_correction', 'request_order_cancellation'],
                OrderStatus::CorrectionDeclined => ['withdraw_order_correction', 'request_order_correction', 'request_order_cancellation'],
                OrderStatus::CancellationRequested => ['withdraw_order_cancellation', 'request_order_correction'],
                OrderStatus::CancellationDeclined => ['withdraw_order_cancellation', 'request_order_cancellation', 'request_order_correction'],
                default => [],
            };
        }

        // Only the Manager who gave the final approval, and only while a request is pending.
        if ($role === Role::Manager && $this->currentApproverId() === $user->id) {
            return match ($this->order?->status) {
                OrderStatus::CorrectionRequested => ['confirm_order_correction', 'decline_order_correction'],
                // No endpoint confirms a cancellation yet.
                OrderStatus::CancellationRequested => ['decline_order_cancellation'],
                default => [],
            };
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
            // Absent on entries written before the threshold policy (v2.2).
            'approval_levels' => $details['approval_levels'] ?? null,
            'approval_threshold' => $details['approval_threshold'] ?? null,
            'second_manager' => isset($details['second_manager_id'])
                ? ['id' => $details['second_manager_id'], 'name' => $details['second_manager_name']]
                : null,
            // Absent on entries written before forwarding used budgets (v2.5).
            'budget' => isset($details['budget_id']) ? [
                'id' => $details['budget_id'],
                'department' => ['id' => $details['budget_department_id'], 'name' => $details['budget_department_name']],
                'year' => $details['budget_year'],
            ] : null,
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

    /** The correction or cancellation that is pending or was declined; null when the order has none. `order.status` says which. */
    private function unsettledRequest(): ?array
    {
        $asked = $this->currentOrderRequest();

        if ($asked === null) {
            return null;
        }

        // The id of an entry, so it fits only one kind.
        $declined = $this->auditEntries->first(fn ($entry) => match ($entry->event) {
            AuditEvent::OrderCorrectionDeclined => $entry->restricted_details['correction_request_id'] === $asked->id,
            AuditEvent::OrderCancellationDeclined => $entry->restricted_details['cancellation_request_id'] === $asked->id,
            default => false,
        });

        return [
            'id' => $asked->id,
            'reason' => $asked->restricted_details['reason'],
            'requested_by' => $this->actorOf($asked),
            'requested_at' => $this->iso($asked->occurred_at),
            // The Manager of currentApproverId(): the one who gave the final approval.
            'confirming_manager' => $this->userRef($this->current_approval_level === 2 ? $this->secondManager : $this->assignedManager),
            'decline_reason' => $declined?->restricted_details['reason'],
        ];
    }

    /** Null for every event but the order events; a key that does not apply to the event is null. */
    private function orderDetailsOf($entry): ?array
    {
        if (! $entry->event->isOrder()) {
            return null;
        }

        $details = $entry->restricted_details;

        return [
            'order_id' => $details['order_id'],
            'placed_on' => $details['placed_on'] ?? null,
            // On the entry that asks, its own id: the one a withdrawal, decline or confirmation names.
            'correction_request_id' => $entry->event === AuditEvent::OrderCorrectionRequested ? $entry->id : $details['correction_request_id'] ?? null,
            'cancellation_request_id' => $entry->event === AuditEvent::OrderCancellationRequested ? $entry->id : $details['cancellation_request_id'] ?? null,
            'replaces_request_id' => $details['replaces_request_id'] ?? null,
            'reason' => $details['reason'] ?? null,
            'note' => $details['note'] ?? null,
            'released_amount' => $details['released_amount'] ?? null,
        ];
    }

    /** Stored NULL on entries older than approval levels, which all belong to level 1. */
    private function approvalLevelOf($entry): ?int
    {
        return $entry->event->hasApprovalLevel() ? $entry->approval_level ?? 1 : null;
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
