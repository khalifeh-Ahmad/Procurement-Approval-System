<?php

namespace App\Actions;

use App\Actions\Concerns\MutatesQuotations;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Supplier;

/** Procurement records a quotation on a SUBMITTED request (AC2.0a). Revision + 1. */
class CreateQuotation
{
    use MutatesQuotations;

    /** @param  array{supplier_id: int, total_amount: string, currency: string}  $data */
    public function handle(PurchaseRequest $request, array $data): PurchaseRequest
    {
        return $this->mutate($request, function (PurchaseRequest $locked) use ($data) {
            $this->ensureCurrencyMatches($locked, $data);

            $supplier = Supplier::query()->findOrFail($data['supplier_id']);

            $quotation = new Quotation;
            $quotation->purchase_request_id = $locked->id;
            $quotation->supplier_id = $supplier->id;
            $quotation->supplier_name = $supplier->name;
            $quotation->total_amount = $data['total_amount'];
            $quotation->currency = $data['currency'];
            $quotation->save();
        });
    }
}
