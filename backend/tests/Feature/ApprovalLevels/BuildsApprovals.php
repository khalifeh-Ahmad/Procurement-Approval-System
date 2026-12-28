<?php

namespace Tests\Feature\ApprovalLevels;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The people, requests and API calls the two-level tests share. Requests are quoted, forwarded,
 * decided and reassigned through the API, so every stage is one the application really produces.
 */
trait BuildsApprovals
{
    protected User $owner;

    protected User $procurement;

    protected User $alpha;

    protected User $beta;

    protected User $gamma;

    /** Alpha is the first Manager, Beta the second; Gamma has no part in a request until reassigned. */
    protected function createPeople(): void
    {
        $this->owner = User::factory()->employee()->create(['name' => 'Employee E']);
        $this->procurement = User::factory()->procurement()->create(['name' => 'Procurement P']);
        $this->alpha = User::factory()->manager()->create(['name' => 'Manager Alpha']);
        $this->beta = User::factory()->manager()->create(['name' => 'Manager Beta']);
        $this->gamma = User::factory()->manager()->create(['name' => 'Manager Gamma']);
    }

    /** A SUBMITTED request with its history, one quotation of $amount (revision 1) and a budget to forward against. */
    protected function quoted(string $amount, string $currency = 'EUR'): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $request->forceFill(['currency' => $currency])->save();
        $this->budgetFor($request);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $this->owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $this->owner);

        $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $this->supplier('Confidential Supplier Ltd')->id, 'total_amount' => $amount, 'currency' => $currency,
        ])->assertCreated();

        return $request->refresh();
    }

    protected function forward(PurchaseRequest $request, ?User $second, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/forward", array_merge([
            'selected_quotation_id' => $request->quotations()->value('id'),
            'recommendation_reason' => 'Secret recommendation text',
            'expected_quotation_revision' => 1,
            'assigned_manager_id' => $this->alpha->id,
            'second_manager_id' => $second?->id,
        ], $overrides));
    }

    /** Awaiting Alpha at level 1 of 2, then Beta. */
    protected function atLevel1(string $amount = '18400.55'): PurchaseRequest
    {
        $request = $this->quoted($amount);
        $this->forward($request, $this->beta)->assertOk();

        return $request->refresh();
    }

    /** Approved by Alpha, awaiting Beta at level 2 of 2. */
    protected function atLevel2(string $amount = '18400.55'): PurchaseRequest
    {
        $request = $this->atLevel1($amount);
        $this->approve($this->alpha, $request, 1, 'Fine for the team')->assertOk();

        return $request->refresh();
    }

    /** Awaiting Alpha at its only level. */
    protected function oneLevel(string $amount = '2950.00'): PurchaseRequest
    {
        $request = $this->quoted($amount);
        $this->forward($request, null)->assertOk();

        return $request->refresh();
    }

    /** Forwarded before v2.2: one level, no threshold, a FORWARDED snapshot without the new keys, whatever the amount. */
    protected function legacy(?User $manager, string $amount = '250000.00'): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $quotation = $this->quotationOn($request, $this->supplier('Confidential Supplier Ltd'), $amount);
        $request->forceFill([
            'status' => RequestStatus::PendingApproval,
            'selected_quotation_id' => $quotation->id,
            'recommendation_reason' => 'Old recommendation',
            'assigned_manager_id' => $manager?->id,
            'approval_levels' => 1,
            'current_approval_level' => 1,
        ])->save();
        AuditEntry::record($request, AuditEvent::Forwarded, RequestStatus::Submitted, RequestStatus::PendingApproval, $this->procurement, restrictedDetails: [
            'selected_quotation_id' => $quotation->id,
            'supplier_name' => 'Confidential Supplier Ltd',
            'total_amount' => $amount,
            'currency' => 'EUR',
            'recommendation_reason' => 'Old recommendation',
            'quotation_revision' => 1,
        ]);

        return $request->refresh();
    }

    protected function approve(User $as, PurchaseRequest $request, mixed $level, ?string $comment = null): TestResponse
    {
        return $this->actingAs($as)->postJson("/api/requests/{$request->id}/approve", ['comment' => $comment, 'expected_approval_level' => $level]);
    }

    protected function reject(User $as, PurchaseRequest $request, mixed $level, string $reason = 'No budget'): TestResponse
    {
        return $this->actingAs($as)->postJson("/api/requests/{$request->id}/reject", ['reason' => $reason, 'expected_approval_level' => $level]);
    }

    protected function assign(PurchaseRequest $request, mixed $level, User $to, ?User $expected, string $reason = 'Secret leave reason'): TestResponse
    {
        return $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/assignment", [
            'level' => $level,
            'assigned_manager_id' => $to->id,
            'expected_assigned_manager_id' => $expected?->id,
            'reason' => $reason,
        ]);
    }

    protected function detail(User $as, PurchaseRequest $request): array
    {
        return $this->actingAs($as)->getJson("/api/requests/{$request->id}")->assertOk()->json('data');
    }

    /** The approval columns of the request row, as stored. */
    protected function approvalRow(PurchaseRequest $request): array
    {
        return (array) DB::table('purchase_requests')->where('id', $request->id)
            ->first(['status', 'assigned_manager_id', 'second_manager_id', 'approval_levels', 'current_approval_level', 'approval_threshold']);
    }

    /** [event, approval_level, actor id, note] of every entry from FORWARDED on, oldest first. */
    protected function trail(PurchaseRequest $request): array
    {
        return DB::table('audit_entries')->where('purchase_request_id', $request->id)->orderBy('id')
            ->whereNotIn('event', ['CREATED', 'SUBMITTED'])->get()
            ->map(fn (object $row) => [$row->event, $row->approval_level, $row->actor_id, $row->note])->all();
    }

    /** Everything stored about the request, for "nothing was stored" assertions. */
    protected function stored(PurchaseRequest $request): array
    {
        return [
            (array) DB::table('purchase_requests')->find($request->id),
            DB::table('audit_entries')->where('purchase_request_id', $request->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    /** Runs $call, which must be refused with this 409 and store nothing. */
    protected function assertConflict(PurchaseRequest $request, callable $call, string $code, array $details): void
    {
        $before = $this->stored($request);
        $response = $this->assertApiError($call(), 409, $code);

        $this->assertSame($details, $response->json('details'));
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
    }

    /** Runs $call, which must be refused with exactly these field errors and store nothing. */
    protected function assertInvalid(PurchaseRequest $request, callable $call, array $errors): void
    {
        $before = $this->stored($request);
        $response = $this->assertApiError($call(), 422, 'VALIDATION_FAILED');

        $this->assertSame($errors, $response->json('errors'));
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
    }

    protected function assertNotYours(PurchaseRequest $request, callable $call): void
    {
        $before = $this->stored($request);
        $this->assertApiError($call(), 403, 'NOT_ASSIGNED_MANAGER');
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
    }

    /** @return array{id: int, name: string} */
    protected function ref(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name];
    }
}
