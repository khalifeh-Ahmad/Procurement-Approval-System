<?php

namespace App\Http\Controllers;

use App\Actions\CreateDraft;
use App\Actions\ReplaceDraft;
use App\Actions\SubmitRequest;
use App\Enums\AuditEvent;
use App\Http\Requests\ListRequestsRequest;
use App\Http\Requests\SaveDraftRequest;
use App\Http\Resources\Employee\EmployeeRequestDetail;
use App\Http\Resources\Employee\EmployeeRequestSummary;
use App\Http\Resources\Staff\StaffRequestDetail;
use App\Http\Resources\Staff\StaffRequestSummary;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Thin HTTP layer. By the time a method runs:
 *   - auth:sanctum has established the user (401),
 *   - role middleware has checked the role (403),
 *   - {purchaseRequest} has been resolved within the caller's visibility (404),
 *   - the form request has validated input shape (422).
 * State rules (409) and submit completeness (422) live in the actions, under a row lock.
 */
class PurchaseRequestController extends Controller
{
    public function index(ListRequestsRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $page = PurchaseRequest::query()
            ->visibleTo($user)
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->validated('assigned_to'), fn ($query, $assignedTo) => $assignedTo === 'me'
                ? $query->where('assigned_manager_id', $user->id)
                : $query->whereNull('assigned_manager_id'))
            ->when($request->validated('approver'), fn ($query) => $query->whereAny(['assigned_manager_id', 'second_manager_id'], $user->id))
            ->when($request->validated('actionable_for'), fn ($query) => $query->actionableFor($user))
            ->when(
                $user->role->isStaff(),
                fn ($query) => $query->with(['owner', 'assignedManager', 'secondManager']),
                fn ($query) => $query->select(PurchaseRequest::EMPLOYEE_COLUMNS),
            )
            ->orderByDesc('id')
            ->paginate(config('procurement.limits.page_size'));

        return $user->role->isStaff()
            ? StaffRequestSummary::collection($page)
            : EmployeeRequestSummary::collection($page);
    }

    public function show(Request $request, PurchaseRequest $purchaseRequest): JsonResource
    {
        return $this->detail($purchaseRequest, $request->user());
    }

    public function store(SaveDraftRequest $request, CreateDraft $action): JsonResponse
    {
        $created = $action->handle($request->user(), $request->validated());

        return $this->detail($created, $request->user())
            ->response()
            ->setStatusCode(201)
            ->header('Location', url("/api/requests/{$created->id}"));
    }

    public function update(SaveDraftRequest $request, PurchaseRequest $purchaseRequest, ReplaceDraft $action): JsonResource
    {
        return $this->detail($action->handle($purchaseRequest, $request->validated()), $request->user());
    }

    public function submit(Request $request, PurchaseRequest $purchaseRequest, SubmitRequest $action): JsonResource
    {
        return $this->detail($action->handle($purchaseRequest, $request->user()), $request->user());
    }

    /** The response shape is chosen from the authenticated role only, never from client input. */
    private function detail(PurchaseRequest $purchaseRequest, User $viewer): JsonResource
    {
        if ($viewer->role->isStaff()) {
            return StaffRequestDetail::for($purchaseRequest);
        }

        // Employee path loads only employee-safe relations, audit events and audit columns (never restricted_details).
        return new EmployeeRequestDetail($purchaseRequest->load([
            'items',
            'auditEntries' => fn ($query) => $query->select(AuditEntry::EMPLOYEE_COLUMNS)->whereIn('event', AuditEvent::VISIBLE_TO_EMPLOYEE),
        ]));
    }
}
