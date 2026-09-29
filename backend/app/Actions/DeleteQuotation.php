<?php

namespace App\Actions;

use App\Actions\Concerns\MutatesQuotations;
use App\Models\PurchaseRequest;
use App\Models\Quotation;

/** Procurement removes a quotation from a SUBMITTED request (AC2.0c). Revision + 1. */
class DeleteQuotation
{
    use MutatesQuotations;

    public function handle(PurchaseRequest $request, Quotation $quotation): PurchaseRequest
    {
        return $this->mutate($request, function (PurchaseRequest $locked) use ($quotation) {
            // Route binding loaded $quotation before the lock was taken, so it may be stale.
            // Re-read it under the lock, scoped to this request: if a concurrent delete removed it,
            // this throws (404) and the transaction rolls back with the revision unchanged. A locking
            // read sees the latest committed row, whatever this transaction's read snapshot is.
            $locked->quotations()->whereKey($quotation->id)->lockForUpdate()->firstOrFail()->delete();
        });
    }
}
