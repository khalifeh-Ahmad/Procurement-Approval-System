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
use Illuminate\Support\Facades\DB;

/**
 * Answers a correction request. Procurement withdraws it (ISSUED), also after a decline; the Manager who gave the final
 * approval declines it (CORRECTION_DECLINED) or confirms it (RECORDED_IN_ERROR). One transaction:
 *   lock the request -> an order that counts (409) -> not closed or cancelled (409)
 *   -> the correction request the caller saw, for a Manager still pending (409) -> the final approver (403)
 *   -> store the order's status -> audit entry -> commit.
 * Nothing else changes, also when confirmed: the record and its lines are kept, and the budget keeps the amount,
 * because the approval still holds and the real order can now be recorded.
 */
class SettleOrderCorrection
{
    /**
     * @param  OrderStatus  $outcome  Issued (withdraw), CorrectionDeclined or RecordedInError (confirm)
     * @param  int  $correctionRequestId  the correction request the caller saw and means to answer
     */
    public function handle(PurchaseRequest $request, User $actor, OrderStatus $outcome, int $correctionRequestId, ?string $reason = null): PurchaseRequest
    {
        $event = match ($outcome) {
            OrderStatus::Issued => AuditEvent::OrderCorrectionWithdrawn,
            OrderStatus::CorrectionDeclined => AuditEvent::OrderCorrectionDeclined,
            OrderStatus::RecordedInError => AuditEvent::OrderRecordedInError,
        };

        return DB::transaction(function () use ($request, $actor, $outcome, $correctionRequestId, $reason, $event) {
            // Lock first. The reads after it take no lock of their own, as in RecordOrder.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $order = $locked->order;

            if ($order === null) {
                throw RequestStateConflict::notOrdered($locked);
            }

            if ($order->status === OrderStatus::Closed || $order->status === OrderStatus::Cancelled) {
                throw RequestStateConflict::orderFinal($locked, $order);
            }

            $byManager = $outcome !== OrderStatus::Issued;
            $current = $locked->currentCorrectionRequest();

            if ($current?->id !== $correctionRequestId || ($byManager && $order->status !== OrderStatus::CorrectionRequested)) {
                throw RequestStateConflict::orderChanged($locked, $order);
            }

            // After an approval, the Manager of the current level is the one who gave it.
            if ($byManager && $locked->currentApproverId() !== $actor->id) {
                throw ApiException::notFinalApprover();
            }

            $order->status = $outcome;
            $order->save();

            AuditEntry::record($locked, $event, RequestStatus::Approved, RequestStatus::Approved, $actor, restrictedDetails: [
                'order_id' => $order->id,
                'correction_request_id' => $current->id,
                // A confirmation has none.
                ...($reason === null ? [] : ['reason' => $reason]),
            ]);

            return $locked;
        });
    }
}
