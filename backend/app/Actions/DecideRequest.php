<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Exceptions\ApiException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Support\BudgetReservation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * T3 / T4: PENDING_APPROVAL -> APPROVED or REJECTED (AC3.1, AC3.2, AC4.1, AC4.2). One transaction:
 *   lock the request -> state (409) -> expected approval level (409) -> Manager of that level (403)
 *   -> a final decision: lock the budget, then release the reserved amount or make it approved
 *   -> store the final status, or the next level -> decision audit entry -> commit.
 * Approving level 1 of a two-level request is not final: the request stays PENDING_APPROVAL and moves
 * to level 2 (LEVEL_1_APPROVED), and its reservation stays as it is. Approving the last level, or
 * rejecting at any level, is final.
 * The note (approval comment or rejection reason) lives only on the audit entry, which is where
 * `decision` is read from. Any exception rolls back everything, so a refused or failed decision
 * stores nothing.
 */
class DecideRequest
{
    /** @param  int  $expectedLevel  the approval level the caller saw and means to decide */
    public function handle(PurchaseRequest $request, User $actor, RequestStatus $outcome, ?string $note, int $expectedLevel): PurchaseRequest
    {
        if (! $outcome->isFinal()) {
            throw new InvalidArgumentException("$outcome->value is not a decision.");
        }

        return DB::transaction(function () use ($request, $actor, $outcome, $note, $expectedLevel) {
            // Lock first, then check state: a competing decision waits here, and sees this
            // decision's result once it gets the lock (409 ALREADY_DECIDED / APPROVAL_LEVEL_CHANGED).
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::PendingApproval) {
                throw RequestStateConflict::notDecidable($locked);
            }

            $level = $locked->current_approval_level;

            // Before the Manager check: a first approval sent twice is a conflict, not a 403.
            if ($level !== $expectedLevel) {
                throw RequestStateConflict::approvalLevelChanged($locked);
            }

            // Read under the same lock as a reassignment, so a Manager replaced a moment ago is
            // refused. A legacy request with no Manager cannot be decided until one is assigned.
            if ($locked->currentApproverId() !== $actor->id) {
                throw ApiException::notAssignedManager();
            }

            // Only the status or the level changes: the selection and recommendation reason stay as forwarded.
            if ($outcome === RequestStatus::Approved && $level < $locked->approval_levels) {
                $event = AuditEvent::Level1Approved;
                $locked->current_approval_level = $level + 1;
            } else {
                if ($outcome === RequestStatus::Approved) {
                    $event = AuditEvent::Approved;
                    BudgetReservation::approve($locked);
                } else {
                    $event = AuditEvent::Rejected;
                    BudgetReservation::release($locked);
                }
                $locked->status = $outcome;
            }
            $locked->save();

            AuditEntry::record($locked, $event, RequestStatus::PendingApproval, $locked->status, $actor, $note, approvalLevel: $level);

            return $locked;
        });
    }
}
