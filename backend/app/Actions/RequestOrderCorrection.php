<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Procurement states that the recorded order was never placed, and asks the final approver to confirm it. One transaction:
 *   lock the request -> an order that counts (409) -> not closed or cancelled (409) -> the order the caller saw (409)
 *   -> nothing pending (409) -> the declined request the caller saw (409)
 *   -> CORRECTION_REQUESTED -> ORDER_CORRECTION_REQUESTED audit entry -> commit.
 * Only the order's status changes. It still counts, so no other order can be recorded, and the budget keeps the amount.
 */
class RequestOrderCorrection
{
    /** @param  array{order_id: int, replaces_request_id: ?int, reason: string}  $data */
    public function handle(PurchaseRequest $request, User $actor, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            // Lock first. The reads after it take no lock of their own, as in RecordOrder.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $order = $locked->order;

            if ($order === null) {
                throw RequestStateConflict::notOrdered($locked);
            }

            if ($order->status === OrderStatus::Closed || $order->status === OrderStatus::Cancelled) {
                throw RequestStateConflict::orderFinal($locked, $order);
            }

            if ($order->id !== (int) $data['order_id']) {
                throw RequestStateConflict::orderChanged($locked, $order);
            }

            if ($order->status !== OrderStatus::Issued && $order->status !== OrderStatus::CorrectionDeclined) {
                throw RequestStateConflict::orderUnsettled($locked, $order);
            }

            // Null while ISSUED, otherwise the declined request.
            $replacesId = $locked->currentCorrectionRequest()?->id;
            $expectedId = $data['replaces_request_id'] === null ? null : (int) $data['replaces_request_id'];

            if ($replacesId !== $expectedId) {
                throw RequestStateConflict::orderChanged($locked, $order);
            }

            $order->status = OrderStatus::CorrectionRequested;
            $order->save();

            AuditEntry::record($locked, AuditEvent::OrderCorrectionRequested, RequestStatus::Approved, RequestStatus::Approved, $actor, restrictedDetails: [
                'order_id' => $order->id,
                'replaces_request_id' => $replacesId,
                'reason' => $data['reason'],
            ]);

            return $locked;
        });
    }
}
