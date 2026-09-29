<?php

namespace App\Http\Controllers;

use App\Actions\CreateQuotation;
use App\Actions\DeleteQuotation;
use App\Actions\UpdateQuotation;
use App\Http\Requests\SaveQuotationRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement-only quotation endpoints. By the time a method runs, the role (403), the request's
 * visibility (404: staff never see drafts) and, via scoped bindings, the quotation's membership
 * of that request (404) have been checked, and the input shape validated (422).
 * Each returns the updated staff request detail.
 */
class QuotationController extends Controller
{
    public function store(SaveQuotationRequest $request, PurchaseRequest $purchaseRequest, CreateQuotation $action): JsonResponse
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $request->validated()))
            ->response()
            ->setStatusCode(201);
    }

    public function update(SaveQuotationRequest $request, PurchaseRequest $purchaseRequest, Quotation $quotation, UpdateQuotation $action): JsonResource
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $quotation, $request->validated()));
    }

    public function destroy(PurchaseRequest $purchaseRequest, Quotation $quotation, DeleteQuotation $action): JsonResource
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $quotation));
    }
}
