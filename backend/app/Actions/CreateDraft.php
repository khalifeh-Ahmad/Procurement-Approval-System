<?php

namespace App\Actions;

use App\Actions\Concerns\WritesDraftContent;
use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** T0: an Employee creates a request in DRAFT (AC0.1). Writes the CREATED audit entry atomically. */
class CreateDraft
{
    use WritesDraftContent;

    /** @param  array<string, mixed>  $data */
    public function handle(User $owner, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($owner, $data) {
            $request = new PurchaseRequest;
            $request->owner_id = $owner->id;
            $request->status = RequestStatus::Draft;
            $this->applyFields($request, $data);
            $request->save();

            $this->replaceItems($request, $data['items'] ?? []);

            AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);

            return $request;
        });
    }
}
