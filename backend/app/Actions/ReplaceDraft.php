<?php

namespace App\Actions;

use App\Actions\Concerns\WritesDraftContent;
use App\Enums\RequestStatus;
use App\Exceptions\RequestStateConflict;
use App\Models\PurchaseRequest;
use Illuminate\Support\Facades\DB;

/**
 * Draft edit (AC0.3): replaces title, justification, currency and the whole item list.
 * Only allowed in DRAFT (AC0.4, AC1.3). Not audited (AC5.3).
 */
class ReplaceDraft
{
    use WritesDraftContent;

    /** @param  array<string, mixed>  $data */
    public function handle(PurchaseRequest $request, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $data) {
            // Lock first, then check state: a concurrent submit cannot slip in between.
            $locked = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RequestStatus::Draft) {
                throw RequestStateConflict::notDraft($locked, 'Only draft requests can be edited.');
            }

            $this->applyFields($locked, $data);
            $locked->updated_at = $locked->freshTimestamp();
            $locked->save();

            $this->replaceItems($locked, $data['items']);

            return $locked;
        });
    }
}
