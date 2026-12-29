<?php

namespace App\Http\Controllers;

use App\Actions\RecordOrder;
use App\Http\Requests\RecordOrderRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\JsonResponse;

/**
 * Procurement records an order it has placed with the supplier. By the time this runs, the role (403), the
 * request's visibility (404) and the input shape (422) have been checked. State, the marker, an existing order and
 * the day of the approval are checked in the action, under the row lock.
 */
class OrderController extends Controller
{
    public function store(RecordOrderRequest $request, PurchaseRequest $purchaseRequest, RecordOrder $action): JsonResponse
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $request->user(), $request->validated()))
            ->response()
            ->setStatusCode(201);
    }
}
