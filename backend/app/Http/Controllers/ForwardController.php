<?php

namespace App\Http\Controllers;

use App\Actions\ForwardRequest;
use App\Http\Requests\ForwardToManagerRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement forwards a SUBMITTED request to the Manager, or to two Managers (T2). By the time this runs, the role
 * (403), the request's visibility (404: staff never see drafts) and the input shape (422) have been
 * checked. State, revision, quotation rules and Managers are checked in the action, under the row lock.
 */
class ForwardController extends Controller
{
    public function __invoke(ForwardToManagerRequest $request, PurchaseRequest $purchaseRequest, ForwardRequest $action): JsonResource
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $request->user(), $request->validated()));
    }
}
