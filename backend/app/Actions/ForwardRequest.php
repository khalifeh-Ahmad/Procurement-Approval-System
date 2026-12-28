<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Support\ApprovalPolicy;
use App\Support\BudgetReservation;
use Illuminate\Support\Facades\DB;

/**
 * T2: SUBMITTED -> PENDING_APPROVAL (AC2.1–2.3). One transaction:
 *   lock the request -> state (409) -> revision (409) -> quotation rules (422) -> Manager (422)
 *   -> second Manager, required exactly when the selected amount needs two approvals (422)
 *   -> lock the budget of the request's department, this UTC year and the currency; none, or not enough (422)
 *   -> reserve the selected amount in it
 *   -> store selection, reason, approval levels, Managers, budget and status
 *   -> FORWARDED audit entry with the snapshot -> commit.
 * Any exception rolls back everything, so a refused or failed forward stores nothing.
 */
class ForwardRequest
{
    /** @param  array{selected_quotation_id: int, recommendation_reason: string, expected_quotation_revision: int, assigned_manager_id: int, second_manager_id: ?int}  $data */
    public function handle(PurchaseRequest $request, User $actor, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            // Lock first, then check state and revision: a concurrent forward or quotation change
            // waits here, and sees this forward's result once it gets the lock.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::Submitted) {
                throw RequestStateConflict::notForwardable($locked);
            }

            if ($locked->quotation_revision !== (int) $data['expected_quotation_revision']) {
                throw RequestStateConflict::quotationsChanged($locked);
            }

            // Read under the request lock (quotation changes take it too), as a locking read so it
            // sees the latest committed rows whatever this transaction's read snapshot is.
            $quotations = $locked->quotations()->lockForUpdate()->get();

            if ($quotations->isEmpty()) {
                throw CodedValidationException::make('NO_QUOTATIONS', 'The request has no quotations to forward.', [
                    'selected_quotation_id' => ['Record at least one quotation before forwarding.'],
                ]);
            }

            $selected = $quotations->firstWhere('id', (int) $data['selected_quotation_id']);

            if ($selected === null) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'selected_quotation_id' => ['The selected quotation does not belong to this request.'],
                ]);
            }

            $manager = User::findManager((int) $data['assigned_manager_id']);

            if ($manager === null) {
                throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', [
                    'assigned_manager_id' => ['The selected user is not a Manager.'],
                ]);
            }

            // From the locked quotation, never from the client: it only chooses the Managers.
            $threshold = ApprovalPolicy::thresholdFor($selected->currency);
            $levels = ApprovalPolicy::levelsFor($selected->total_amount, $selected->currency);
            $secondManager = $this->secondManager($data['second_manager_id'], $levels, $manager, "$selected->currency $threshold");

            // Last: the budget is shared with other requests, so it is locked only once nothing else can refuse.
            $budget = BudgetReservation::reserve($locked, $selected);

            $locked->budget_id = $budget->id;
            $locked->selected_quotation_id = $selected->id;
            $locked->recommendation_reason = $data['recommendation_reason'];
            $locked->assigned_manager_id = $manager->id;
            // Frozen here: later config changes do not affect this request. The threshold is stored for
            // one level too; NULL is left to requests forwarded before the policy (always one level).
            $locked->approval_levels = $levels;
            $locked->current_approval_level = 1;
            $locked->approval_threshold = $threshold;
            $locked->second_manager_id = $secondManager?->id;
            $locked->status = RequestStatus::PendingApproval;
            $locked->save();

            // Historical copy: what was recommended and to whom, as it was at this moment (actor and
            // time are the entry's own columns). The request's Managers may later change
            // (MANAGER_REASSIGNED); this snapshot never does.
            AuditEntry::record($locked, AuditEvent::Forwarded, RequestStatus::Submitted, RequestStatus::PendingApproval, $actor, null, [
                'selected_quotation_id' => $selected->id,
                'supplier_name' => $selected->supplier_name,
                'total_amount' => $selected->total_amount,
                'currency' => $selected->currency,
                'recommendation_reason' => $locked->recommendation_reason,
                'quotation_revision' => $locked->quotation_revision,
                'assigned_manager_id' => $manager->id,
                'assigned_manager_name' => $manager->name,
                'approval_levels' => $levels,
                'approval_threshold' => $threshold,
                'second_manager_id' => $secondManager?->id,
                'second_manager_name' => $secondManager?->name,
                'budget_id' => $budget->id,
                'budget_department_id' => $budget->department_id,
                'budget_department_name' => $locked->department->name,
                'budget_year' => $budget->budget_year,
            ]);

            return $locked;
        });
    }

    /** The level-2 Manager, or null when one approval is enough. */
    private function secondManager(?int $id, int $levels, User $first, string $threshold): ?User
    {
        if ($levels === 1 && $id === null) {
            return null;
        }

        $second = $id === null ? null : User::findManager($id);

        $problem = match (true) {
            $id === null => "A second Manager is required: the amount is at or above $threshold.",
            $levels === 1 => 'This amount needs one approval; do not choose a second Manager.',
            $second === null => 'The selected user is not a Manager.',
            $second->id === $first->id => 'The second Manager must differ from the first.',
            default => null,
        };

        if ($problem !== null) {
            throw CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', ['second_manager_id' => [$problem]]);
        }

        return $second;
    }
}
