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
 * T1: DRAFT -> SUBMITTED (AC1.1). Writes the SUBMITTED audit entry in the same transaction (AC5.2).
 * Copies the owner's department to the request, where it stays even if the owner moves later.
 * A second submit finds status SUBMITTED under the lock and gets 409 (N10, N26).
 */
class SubmitRequest
{
    public function handle(PurchaseRequest $request, User $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::Draft) {
                throw RequestStateConflict::notDraft($locked, 'Request has already been submitted.');
            }

            $problems = $this->completenessProblems($locked);

            if ($problems !== []) {
                throw CodedValidationException::make('SUBMISSION_INCOMPLETE', 'The request is incomplete and cannot be submitted.', $problems);
            }

            // Read now, not from $actor, which may be stale. Every Employee has one (CHECK on users).
            $locked->department_id = $locked->owner()->value('department_id');
            $locked->status = RequestStatus::Submitted;
            $locked->save();

            AuditEntry::record($locked, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $actor);

            return $locked;
        });
    }

    /**
     * Every problem at once, so the employee can fix everything in one go (AC1.2).
     *
     * @return array<string, array<int, string>>
     */
    private function completenessProblems(PurchaseRequest $request): array
    {
        $problems = [];

        if (blank($request->title)) {
            $problems['title'][] = 'A title is required.';
        }

        if (blank($request->justification)) {
            $problems['justification'][] = 'A justification is required.';
        }

        if (blank($request->currency)) {
            $problems['currency'][] = 'A currency is required.';
        } elseif (! in_array($request->currency, config('procurement.currencies'), true)) {
            $problems['currency'][] = 'The currency is not supported.';
        }

        $items = $request->items()->get()->values();

        if ($items->isEmpty()) {
            $problems['items'][] = 'At least one item is required.';
        }

        foreach ($items as $index => $item) {
            $number = $index + 1;

            if (blank($item->description)) {
                $problems["items.$index.description"][] = "Item $number needs a description.";
            }

            if ($item->quantity === null || $item->quantity < 1) {
                $problems["items.$index.quantity"][] = "Item $number needs a quantity of at least 1.";
            }
        }

        return $problems;
    }
}
