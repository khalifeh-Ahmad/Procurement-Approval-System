<?php

namespace App\Http\Controllers;

use App\Actions\AssignManager;
use App\Http\Requests\AssignManagerRequest;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\PurchaseRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement assigns or reassigns the Manager of one level of a PENDING_APPROVAL request. By the time this runs,
 * the role (403), the request's visibility (404) and the input shape (422) have been checked. State,
 * the level, its expected current Manager and the new Manager are checked in the action, under the row lock.
 */
class AssignmentController extends Controller
{
    public function __invoke(AssignManagerRequest $request, PurchaseRequest $purchaseRequest, AssignManager $action): JsonResource
    {
        return StaffRequestDetail::for($action->handle($purchaseRequest, $request->user(), $request->validated()));
    }
}
