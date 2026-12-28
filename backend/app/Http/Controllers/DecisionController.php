<?php

namespace App\Http\Controllers;

use App\Actions\DecideRequest;
use App\Enums\RequestStatus;
use App\Http\Requests\ApproveDecisionRequest;
use App\Http\Requests\RejectDecisionRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Manager of the current level approves or rejects a PENDING_APPROVAL request (T3, T4). By the time a method runs,
 * the role (403), the request's visibility (404: staff never see drafts) and the input shape (422)
 * have been checked. The state, the approval level and the Manager are checked in the action, under the row lock.
 */
class DecisionController extends Controller
{
    public function approve(ApproveDecisionRequest $request, PurchaseRequest $purchaseRequest, DecideRequest $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), RequestStatus::Approved, $request->validated('comment'), (int) $request->validated('expected_approval_level'))
        );
    }

    public function reject(RejectDecisionRequest $request, PurchaseRequest $purchaseRequest, DecideRequest $action): JsonResource
    {
        return StaffRequestDetail::for(
            $action->handle($purchaseRequest, $request->user(), RequestStatus::Rejected, $request->validated('reason'), (int) $request->validated('expected_approval_level'))
        );
    }
}
