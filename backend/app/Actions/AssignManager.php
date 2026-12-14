<?php

namespace App\Actions;

use App\Enums\RequestStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Procurement assigns the Manager of a PENDING_APPROVAL request: the first Manager of a legacy request
 * (MANAGER_ASSIGNED) or a replacement (MANAGER_REASSIGNED). The status does not change. One transaction:
 *   lock the request -> state (409) -> expected current Manager (409) -> new Manager (422)
 *   -> store the Manager -> audit entry -> commit.
 * A decision takes the same row lock, so a decision and a reassignment are serialised: whichever
 * commits first wins, and the other one sees its result (409 ALREADY_DECIDED / 403 NOT_ASSIGNED_MANAGER).
 */
class AssignManager
{
    /** @param  array{assigned_manager_id: int, expected_assigned_manager_id: ?int, reason: string}  $data */
    public function handle(PurchaseRequest $request, User $actor, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::PendingApproval) {
                throw RequestStateConflict::notAssignable($locked);
            }

            $expected = $data['expected_assigned_manager_id'] === null ? null : (int) $data['expected_assigned_manager_id'];

            if ($locked->assigned_manager_id !== $expected) {
                throw RequestStateConflict::assignmentChanged($locked);
            }

            $manager = User::findManager((int) $data['assigned_manager_id']);

            if ($manager === null) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['The selected user is not a Manager.'],
                ]);
            }

            if ($manager->id === $locked->assigned_manager_id) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['This Manager is already assigned.'],
                ]);
            }

            $previous = $locked->assigned_manager_id === null ? null : User::query()->findOrFail($locked->assigned_manager_id);

            $locked->assigned_manager_id = $manager->id;
            $locked->save();

            // The level-1 Manager: the only level until the threshold policy ships.
            AuditEntry::recordAssignment($locked, $previous, $manager, $actor, $data['reason'], approvalLevel: 1);

            return $locked;
        });
    }
}
