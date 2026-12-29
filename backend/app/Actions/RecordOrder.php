<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Procurement records an order it has already placed with the supplier. The request stays APPROVED. One transaction:
 *   lock the request -> APPROVED (409) -> not approved before orders (409) -> no order that counts (409)
 *   -> expected previous record (409) -> not before the UTC day of the final approval (422)
 *   -> store the order, a copy of the selected quotation and the requested items -> ORDER_ISSUED audit entry -> commit.
 * Any exception rolls back everything. The request row is never written, not even updated_at: its owner sees that
 * time. No budget changes: the amount has been set aside since the approval.
 */
class RecordOrder
{
    /** @param  array{placed_on: string, previous_order_id: ?int}  $data */
    public function handle(PurchaseRequest $request, User $actor, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            // Lock first: a second call for this request waits here, and then sees the first one's order.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::Approved) {
                throw RequestStateConflict::notApproved($locked);
            }

            if ($locked->approved_before_orders) {
                throw RequestStateConflict::orderNotTracked($locked);
            }

            // A normal read on purpose. FOR UPDATE would lock the gap where no order exists yet, and two
            // different requests that both insert into it deadlock. The request lock is enough.
            if ($locked->order !== null) {
                throw RequestStateConflict::orderExists($locked, $locked->order);
            }

            $previousId = $data['previous_order_id'] === null ? null : (int) $data['previous_order_id'];

            if ($locked->ordersRecordedInError->first()?->id !== $previousId) {
                throw RequestStateConflict::orderChanged($locked);
            }

            $approval = $locked->auditEntries()->where('event', AuditEvent::Approved)->first();

            // Broken data, not something the caller can fix: a 500, neither a 404 nor a 422.
            if ($approval === null) {
                throw new LogicException("Request $locked->id is APPROVED without an APPROVED audit entry.");
            }

            // Days, not times: on the day of the approval itself nobody can tell which came first.
            $approvedOn = $approval->occurred_at->utc()->toDateString();

            if ($data['placed_on'] < $approvedOn) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'placed_on' => ["The date must not be earlier than the day of the final approval ($approvedOn, UTC)."],
                ]);
            }

            $selected = $locked->selectedQuotation;

            $order = new PurchaseOrder;
            $order->purchase_request_id = $locked->id;
            $order->quotation_id = $selected->id;
            $order->supplier_id = $selected->supplier_id;
            $order->supplier_name = $selected->supplier_name;
            $order->currency = $selected->currency;
            $order->total_amount = $selected->total_amount;
            $order->placed_on = $data['placed_on'];
            $order->status = OrderStatus::Issued;
            $order->save();

            PurchaseOrderItem::query()->insert($locked->items->map(fn ($item) => [
                'purchase_order_id' => $order->id,
                'requested_item_id' => $item->id,
                'description' => $item->description,
                'quantity' => $item->quantity,
            ])->all());

            AuditEntry::record($locked, AuditEvent::OrderIssued, RequestStatus::Approved, RequestStatus::Approved, $actor, restrictedDetails: [
                'order_id' => $order->id,
                'placed_on' => $order->placed_on,
            ]);

            return $locked;
        });
    }
}
