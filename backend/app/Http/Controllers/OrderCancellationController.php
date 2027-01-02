<?php

namespace App\Http\Controllers;

use App\Actions\AnswerAboutOrder;
use App\Actions\AskAboutOrder;
use App\Enums\AuditEvent;
use App\Http\Requests\AnswerOrderCancellationRequest;
use App\Http\Requests\AskAboutOrderRequest;
use App\Http\Requests\ConfirmOrderCancellationRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order that was cancelled with the supplier: Procurement asks or withdraws, the Manager who gave the final approval
 * declines or confirms. Confirming releases the amount in the budget. Checked before and in the actions as in
 * OrderCorrectionController.
 */
class OrderCancellationController extends Controller
{
    public function store(AskAboutOrderRequest $request, PurchaseRequest $purchaseRequest, AskAboutOrder $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), AuditEvent::OrderCancellationRequested, $request->validated())
        );
    }

    public function withdraw(AnswerOrderCancellationRequest $request, PurchaseRequest $purchaseRequest, AnswerAboutOrder $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), AuditEvent::OrderCancellationWithdrawn, (int) $request->validated('cancellation_request_id'), $request->validated('reason'))
        );
    }

    public function decline(AnswerOrderCancellationRequest $request, PurchaseRequest $purchaseRequest, AnswerAboutOrder $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), AuditEvent::OrderCancellationDeclined, (int) $request->validated('cancellation_request_id'), $request->validated('reason'))
        );
    }

    public function confirm(ConfirmOrderCancellationRequest $request, PurchaseRequest $purchaseRequest, AnswerAboutOrder $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), AuditEvent::OrderCancelled, (int) $request->validated('cancellation_request_id'))
        );
    }
}
