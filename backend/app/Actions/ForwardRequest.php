<?php

namespace App\Actions;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * T2: SUBMITTED -> PENDING_APPROVAL (AC2.1–2.3). One transaction:
 *   lock the request -> state (409) -> revision (409) -> quotation rules (422) -> Manager (422)
 *   -> store selection, reason, Manager and status -> FORWARDED audit entry with the snapshot -> commit.
 * Any exception rolls back everything, so a refused or failed forward stores nothing.
 */
class ForwardRequest
{
    /** @param  array{selected_quotation_id: int, recommendation_reason: string, expected_quotation_revision: int, assigned_manager_id: int}  $data */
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

            $locked->selected_quotation_id = $selected->id;
            $locked->recommendation_reason = $data['recommendation_reason'];
            $locked->assigned_manager_id = $manager->id;
            // One level until the threshold policy ships. No threshold: grandfathered as one level.
            $locked->approval_levels = 1;
            $locked->current_approval_level = 1;
            $locked->status = RequestStatus::PendingApproval;
            $locked->save();

            // Historical copy: what was recommended and to whom, as it was at this moment (actor and
            // time are the entry's own columns). The request's assigned_manager_id is the CURRENT
            // Manager and may later change (MANAGER_REASSIGNED); this snapshot never does.
            AuditEntry::record($locked, AuditEvent::Forwarded, RequestStatus::Submitted, RequestStatus::PendingApproval, $actor, null, [
                'selected_quotation_id' => $selected->id,
                'supplier_name' => $selected->supplier_name,
                'total_amount' => $selected->total_amount,
                'currency' => $selected->currency,
                'recommendation_reason' => $locked->recommendation_reason,
                'quotation_revision' => $locked->quotation_revision,
                'assigned_manager_id' => $manager->id,
                'assigned_manager_name' => $manager->name,
            ]);

            return $locked;
        });
    }
}
