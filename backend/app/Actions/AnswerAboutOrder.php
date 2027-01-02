<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Exceptions\ApiException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Support\BudgetReservation;
use Illuminate\Support\Facades\DB;

/**
 * Answers a correction or cancellation request (AskAboutOrder). Procurement withdraws it, also after a decline; the
 * Manager who gave the final approval declines or confirms it. One transaction:
 *   lock the request -> an order that counts (409) -> not closed or cancelled (409)
 *   -> the request the caller saw, of this kind, for a Manager still pending (409) -> the final approver (403)
 *   -> store the order's status -> a confirmed cancellation: lock the budget and release the approved amount
 *   -> audit entry -> commit.
 * Nothing else changes, also when a correction is confirmed: the record and its lines are kept, and the budget keeps
 * the amount, because the approval still holds and the real order can now be recorded. After a confirmed cancellation
 * the order still counts, so no other one can be recorded: buying needs a new request.
 */
class AnswerAboutOrder
{
    /**
     * @param  AuditEvent  $event  the answer: one of the events in the match below
     * @param  int  $requestId  the correction or cancellation request the caller saw and means to answer
     */
    public function handle(PurchaseRequest $request, User $actor, AuditEvent $event, int $requestId, ?string $reason = null): PurchaseRequest
    {
        // The order's new status, the kind of request this answers, and the key that names that request in the audit entry.
        [$status, $asked, $key] = match ($event) {
            AuditEvent::OrderCorrectionWithdrawn => [OrderStatus::Issued, AuditEvent::OrderCorrectionRequested, 'correction_request_id'],
            AuditEvent::OrderCorrectionDeclined => [OrderStatus::CorrectionDeclined, AuditEvent::OrderCorrectionRequested, 'correction_request_id'],
            AuditEvent::OrderRecordedInError => [OrderStatus::RecordedInError, AuditEvent::OrderCorrectionRequested, 'correction_request_id'],
            AuditEvent::OrderCancellationWithdrawn => [OrderStatus::Issued, AuditEvent::OrderCancellationRequested, 'cancellation_request_id'],
            AuditEvent::OrderCancellationDeclined => [OrderStatus::CancellationDeclined, AuditEvent::OrderCancellationRequested, 'cancellation_request_id'],
            AuditEvent::OrderCancelled => [OrderStatus::Cancelled, AuditEvent::OrderCancellationRequested, 'cancellation_request_id'],
        };

        return DB::transaction(function () use ($request, $actor, $event, $requestId, $reason, $status, $asked, $key) {
            // Lock first. The reads after it take no lock of their own, as in RecordOrder.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $order = $locked->order;

            if ($order === null) {
                throw RequestStateConflict::notOrdered($locked);
            }

            if ($order->status === OrderStatus::Closed || $order->status === OrderStatus::Cancelled) {
                throw RequestStateConflict::orderFinal($locked, $order);
            }

            $byManager = $status !== OrderStatus::Issued;
            $pending = $order->status === OrderStatus::CorrectionRequested || $order->status === OrderStatus::CancellationRequested;
            $current = $locked->currentOrderRequest();

            // The id alone is not enough: that of a correction must not work as a cancellation, or the reverse.
            if ($current?->id !== $requestId || $current->event !== $asked || ($byManager && ! $pending)) {
                throw RequestStateConflict::orderChanged($locked, $order);
            }

            // After an approval, the Manager of the current level is the one who gave it.
            if ($byManager && $locked->currentApproverId() !== $actor->id) {
                throw ApiException::notFinalApprover();
            }

            $order->status = $status;
            $order->save();

            // Both null when the request has no budget.
            $released = $event === AuditEvent::OrderCancelled
                ? ['released_amount' => BudgetReservation::releaseApproved($locked), 'budget_id' => $locked->budget_id]
                : [];

            AuditEntry::record($locked, $event, RequestStatus::Approved, RequestStatus::Approved, $actor, restrictedDetails: [
                'order_id' => $order->id,
                $key => $current->id,
                // A confirmation has none.
                ...($reason === null ? [] : ['reason' => $reason]),
                ...$released,
            ]);

            return $locked;
        });
    }
}
