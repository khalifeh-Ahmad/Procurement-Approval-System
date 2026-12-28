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
 * Procurement assigns the Manager of one approval level of a PENDING_APPROVAL request: the first Manager
 * of a legacy request (MANAGER_ASSIGNED) or a replacement (MANAGER_REASSIGNED). The status and the
 * current level do not change. One transaction:
 *   lock the request -> state (409) -> level 1 already approved (409) -> expected Manager of that
 *   level (409) -> the level exists (422) -> new Manager, not the other level's (422)
 *   -> store the Manager -> audit entry -> commit.
 * Once level 1 has approved, its Manager is history and stays. Level 2 may change at either level.
 * A decision takes the same row lock, so a decision and a reassignment are serialised: whichever
 * commits first wins, and the other one sees its result (a decision: 409 ALREADY_DECIDED or
 * 403 NOT_ASSIGNED_MANAGER; a reassignment: 409 REQUEST_FINAL or APPROVAL_LEVEL_CHANGED).
 */
class AssignManager
{
    /** @param  array{level: int, assigned_manager_id: int, expected_assigned_manager_id: ?int, reason: string}  $data */
    public function handle(PurchaseRequest $request, User $actor, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::PendingApproval) {
                throw RequestStateConflict::notAssignable($locked);
            }

            $level = (int) $data['level'];

            if ($level === 1 && $locked->current_approval_level === 2) {
                throw RequestStateConflict::approvalLevelChanged($locked);
            }

            [$column, $otherColumn] = $level === 1
                ? ['assigned_manager_id', 'second_manager_id']
                : ['second_manager_id', 'assigned_manager_id'];

            $expected = $data['expected_assigned_manager_id'] === null ? null : (int) $data['expected_assigned_manager_id'];

            if ($locked->{$column} !== $expected) {
                throw RequestStateConflict::assignmentChanged($locked);
            }

            if ($level > $locked->approval_levels) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'level' => ['This request has one approval level.'],
                ]);
            }

            $manager = User::findManager((int) $data['assigned_manager_id']);

            if ($manager === null) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['The selected user is not a Manager.'],
                ]);
            }

            if ($manager->id === $locked->{$column}) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['This Manager is already assigned.'],
                ]);
            }

            if ($manager->id === $locked->{$otherColumn}) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['This Manager already has the other approval level.'],
                ]);
            }

            // Null only for a legacy request at level 1: a level-2 Manager is always set at forwarding.
            $previous = $locked->{$column} === null ? null : User::query()->findOrFail($locked->{$column});

            $locked->{$column} = $manager->id;
            $locked->save();

            AuditEntry::recordAssignment($locked, $previous, $manager, $actor, $data['reason'], approvalLevel: $level);

            return $locked;
        });
    }
}
