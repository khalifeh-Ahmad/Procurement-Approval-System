<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Exceptions\ApiException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * T3 / T4: PENDING_APPROVAL -> APPROVED or REJECTED (AC3.1, AC3.2, AC4.1, AC4.2). One transaction:
 *   lock the request -> state (409) -> assigned Manager (403) -> store the final status
 *   -> APPROVED/REJECTED audit entry -> commit.
 * The note (approval comment or rejection reason) lives only on the audit entry, which is where
 * `decision` is read from. Any exception rolls back everything, so a refused or failed decision
 * stores nothing.
 */
class DecideRequest
{
    public function handle(PurchaseRequest $request, User $actor, RequestStatus $outcome, ?string $note): PurchaseRequest
    {
        $event = match ($outcome) {
            RequestStatus::Approved => AuditEvent::Approved,
            RequestStatus::Rejected => AuditEvent::Rejected,
            default => throw new InvalidArgumentException("$outcome->value is not a decision."),
        };

        return DB::transaction(function () use ($request, $actor, $outcome, $event, $note) {
            // Lock first, then check state: a competing decision waits here, and sees this
            // decision's result once it gets the lock (409 ALREADY_DECIDED).
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::PendingApproval) {
                throw RequestStateConflict::notDecidable($locked);
            }

            // Read under the same lock as a reassignment, so a Manager replaced a moment ago is
            // refused. A legacy request with no Manager cannot be decided until one is assigned.
            if ($locked->assigned_manager_id === null || $locked->assigned_manager_id !== $actor->id) {
                throw ApiException::notAssignedManager();
            }

            // Only the status changes: the selection and recommendation reason stay as forwarded.
            $locked->status = $outcome;
            $locked->save();

            // Every request has one level until the threshold policy ships: this is its level-1
            // decision. (On a two-level request the database refuses it: a second level-1 decision,
            // or APPROVED before the last level.)
            AuditEntry::record($locked, $event, RequestStatus::PendingApproval, $outcome, $actor, $note, approvalLevel: 1);

            return $locked;
        });
    }
}
