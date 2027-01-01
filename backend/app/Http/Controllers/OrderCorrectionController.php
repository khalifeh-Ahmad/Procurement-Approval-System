<?php

namespace App\Http\Controllers;

use App\Actions\RequestOrderCorrection;
use App\Actions\SettleOrderCorrection;
use App\Enums\OrderStatus;
use App\Http\Requests\AnswerOrderCorrectionRequest;
use App\Http\Requests\ConfirmOrderCorrectionRequest;
use App\Http\Requests\RequestOrderCorrectionRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Corrects the record of an order that was never placed: Procurement asks or withdraws, the Manager who gave the final
 * approval declines or confirms. By the time a method runs, the role (403), the request's visibility (404) and the
 * input shape (422) have been checked. The order's state and that Manager are checked in the actions, under the row lock.
 */
class OrderCorrectionController extends Controller
{
    public function store(RequestOrderCorrectionRequest $request, PurchaseRequest $purchaseRequest, RequestOrderCorrection $action): JsonResource
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $request->user(), $request->validated()));
    }

    public function withdraw(AnswerOrderCorrectionRequest $request, PurchaseRequest $purchaseRequest, SettleOrderCorrection $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), OrderStatus::Issued, (int) $request->validated('correction_request_id'), $request->validated('reason'))
        );
    }

    public function decline(AnswerOrderCorrectionRequest $request, PurchaseRequest $purchaseRequest, SettleOrderCorrection $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), OrderStatus::CorrectionDeclined, (int) $request->validated('correction_request_id'), $request->validated('reason'))
        );
    }

    public function confirm(ConfirmOrderCorrectionRequest $request, PurchaseRequest $purchaseRequest, SettleOrderCorrection $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), OrderStatus::RecordedInError, (int) $request->validated('correction_request_id'))
        );
    }
}
