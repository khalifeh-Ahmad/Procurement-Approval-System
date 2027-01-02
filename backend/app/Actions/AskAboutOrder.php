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
 * Procurement states that the recorded order was never placed (a correction), or that it was cancelled with the
 * supplier (a cancellation), and asks the final approver to confirm it. One transaction:
 *   lock the request -> an order that counts (409) -> not closed or cancelled (409) -> the order the caller saw (409)
 *   -> the same kind not pending already (409) -> the request the caller saw, which this one replaces (409)
 *   -> store the order's status -> audit entry -> commit.
 * An order has at most one request that is pending or was declined, so asking for the other kind replaces it: to
 * withdraw it first would state that the order still stands.
 * Only the order's status changes. It still counts, so no other order can be recorded, and the budget keeps the amount.
 */
class AskAboutOrder
{
    /**
     * @param  AuditEvent  $event  OrderCorrectionRequested or OrderCancellationRequested
     * @param  array{order_id: int, replaces_request_id: ?int, reason: string}  $data
     */
    public function handle(PurchaseRequest $request, User $actor, AuditEvent $event, array $data): PurchaseRequest
    {
        $status = match ($event) {
            AuditEvent::OrderCorrectionRequested => OrderStatus::CorrectionRequested,
            AuditEvent::OrderCancellationRequested => OrderStatus::CancellationRequested,
        };

        return DB::transaction(function () use ($request, $actor, $event, $data, $status) {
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

            if ($order->status === $status) {
                throw RequestStateConflict::orderUnsettled($locked, $order);
            }

            // Null while ISSUED, otherwise the pending or declined request, of either kind.
            $replacesId = $locked->currentOrderRequest()?->id;
            $expectedId = $data['replaces_request_id'] === null ? null : (int) $data['replaces_request_id'];

            if ($replacesId !== $expectedId) {
                throw RequestStateConflict::orderChanged($locked, $order);
            }

            $order->status = $status;
            $order->save();

            AuditEntry::record($locked, $event, RequestStatus::Approved, RequestStatus::Approved, $actor, restrictedDetails: [
                'order_id' => $order->id,
                'replaces_request_id' => $replacesId,
                'reason' => $data['reason'],
            ]);

            return $locked;
        });
    }
}
