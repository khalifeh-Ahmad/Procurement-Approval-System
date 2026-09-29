<?php

namespace App\Actions\Concerns;

use App\Enums\RequestStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\RequestStateConflict;
use App\Models\PurchaseRequest;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Shared by the quotation actions (AC2.0a–c). One transaction:
 *   lock the parent request -> SUBMITTED? (409) -> data rules (422) -> change -> revision + 1 -> commit.
 * Any exception rolls back both the quotation change and the revision, so a refused or failed
 * mutation changes neither. Not business-audited (API contract §7).
 */
trait MutatesQuotations
{
    /** @param  Closure(PurchaseRequest): void  $change  runs under the lock, after the state check */
    private function mutate(PurchaseRequest $request, Closure $change): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $change) {
            // Lock first, then check state: a concurrent forward cannot slip in between, and
            // concurrent quotation changes on one request are serialised.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::Submitted) {
                throw RequestStateConflict::quotationsLocked($locked);
            }

            $change($locked);

            // Exactly once per successful mutation. save() also bumps the request's updated_at.
            $locked->quotation_revision++;
            $locked->save();

            return $locked;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function ensureCurrencyMatches(PurchaseRequest $request, array $data): void
    {
        if (array_key_exists('currency', $data) && $data['currency'] !== $request->currency) {
            throw CodedValidationException::make(
                'CURRENCY_MISMATCH',
                'The quotation currency must match the request currency.',
                ['currency' => ["The quotation currency must be {$request->currency}, the request currency."]],
            );
        }
    }
}
