<?php

namespace App\Actions;

use App\Actions\Concerns\MutatesQuotations;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Supplier;

/**
 * Procurement edits a quotation on a SUBMITTED request (AC2.0b). Revision + 1.
 * The supplier_name snapshot is retaken only when supplier_id changes to a different supplier;
 * otherwise it is kept, even if the supplier has been renamed since (resending the same id
 * keeps it too).
 */
class UpdateQuotation
{
    use MutatesQuotations;

    /** @param  array{supplier_id?: int, total_amount?: string, currency?: string}  $data */
    public function handle(PurchaseRequest $request, Quotation $quotation, array $data): PurchaseRequest
    {
        return $this->mutate($request, function (PurchaseRequest $locked) use ($quotation, $data) {
            $this->ensureCurrencyMatches($locked, $data);

            // Route binding loaded $quotation before the lock was taken, so it may be stale.
            // Re-read it under the lock, scoped to this request: if a concurrent delete removed it,
            // this throws (404) and the transaction rolls back with the revision unchanged. A locking
            // read sees the latest committed row, whatever this transaction's read snapshot is.
            $current = $locked->quotations()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('supplier_id', $data) && (int) $data['supplier_id'] !== $current->supplier_id) {
                $supplier = Supplier::query()->findOrFail($data['supplier_id']);
                $current->supplier_id = $supplier->id;
                $current->supplier_name = $supplier->name;
            }

            if (array_key_exists('total_amount', $data)) {
                $current->total_amount = $data['total_amount'];
            }

            if (array_key_exists('currency', $data)) {
                $current->currency = $data['currency'];
            }

            // Every successful edit counts, even one that resends the current values.
            $current->updated_at = $current->freshTimestamp();
            $current->save();
        });
    }
}
