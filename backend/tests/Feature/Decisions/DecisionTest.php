<?php

namespace Tests\Feature\Decisions;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DecisionTest extends TestCase
{
    use RefreshDatabase;

    private const EMPLOYEE_FORBIDDEN = [
        'quotations', 'quotation', 'quotation_revision', 'supplier', 'supplier_id', 'supplier_name', 'suppliers',
        'total_amount', 'amount', 'selected_quotation_id', 'recommendation_reason', 'forwarding',
        'forwarding_snapshot', 'restricted_details', 'owner', 'owner_id', 'actor', 'actor_id', 'decided_by',
        'approval', 'approval_policy', 'approval_level', 'approval_levels', 'approval_levels_if_selected',
        'current_level', 'current_approval_level', 'threshold', 'approval_threshold', 'second_manager', 'second_manager_id',
    ];

    private User $owner;

    private User $procurement;

    private User $manager;

    private PurchaseRequest $request;

    private int $quotationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->employee();
        $this->procurement = $this->procurement();
        $this->manager = $this->manager();
        $this->request = $this->pendingRequestWithHistory($this->owner);
    }

    /** CREATED and SUBMITTED recorded directly; the quotation and the forward go through the API. */
    private function pendingRequestWithHistory(User $owner): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        $this->budgetFor($request);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        $this->quotationId = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $this->supplier('Confidential Supplier Ltd')->id, 'total_amount' => '4321.99', 'currency' => 'EUR',
        ])->assertCreated()->json('data.quotations.0.id');

        $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/forward", [
            'selected_quotation_id' => $this->quotationId,
            'recommendation_reason' => 'Secret recommendation text',
            'expected_quotation_revision' => 1,
            'assigned_manager_id' => $this->manager->id,
            'second_manager_id' => null,
        ])->assertOk();

        return $request->fresh();
    }

    private function approve(array $body = ['comment' => 'OK for Q4'], ?PurchaseRequest $request = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->manager)
            ->postJson('/api/requests/'.($request ?? $this->request)->id.'/approve', $body + ['expected_approval_level' => 1]);
    }

    private function reject(array $body = ['reason' => 'Over budget this quarter'], ?PurchaseRequest $request = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->manager)
            ->postJson('/api/requests/'.($request ?? $this->request)->id.'/reject', $body + ['expected_approval_level' => 1]);
    }

    /** The request row and its audit entries as stored, for "nothing was stored" assertions. */
    private function stored(?PurchaseRequest $request = null): array
    {
        $id = ($request ?? $this->request)->id;

        return [
            'request' => (array) DB::table('purchase_requests')->find($id),
            'audit' => DB::table('audit_entries')->where('purchase_request_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    private function decisionEntries(): array
    {
        return DB::table('audit_entries')->where('purchase_request_id', $this->request->id)
            ->whereIn('event', ['APPROVED', 'REJECTED'])->get()->map(fn ($row) => (array) $row)->all();
    }

    // --- Success (AC3.1, AC3.2, AC4.1, AC4.2) -------------------------------------------------

    public function test_approve_sets_approved_and_audits_exactly_once(): void
    {
        $forwarding = $this->actingAs($this->manager)->getJson("/api/requests/{$this->request->id}")->json('data.forwarding');

        $response = $this->approve()->assertOk();

        $data = $response->json('data');
        $this->assertSame('APPROVED', $data['status']);
        $this->assertSame([], $data['allowed_actions']);
        $this->assertSame(
            ['outcome' => 'APPROVED', 'note' => 'OK for Q4', 'decided_by' => ['id' => $this->manager->id, 'name' => $this->manager->name, 'role' => 'MANAGER'], 'decided_at' => $data['decision']['decided_at'], 'approval_level' => 1],
            $data['decision'],
        );
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['decision']['decided_at']);
        // The forwarding is left exactly as it was.
        $this->assertSame($forwarding, $data['forwarding']);

        $this->assertSame(['CREATED', 'SUBMITTED', 'FORWARDED', 'APPROVED'], array_column($data['history'], 'event'));
        $this->assertSame(
            ['event' => 'APPROVED', 'from_status' => 'PENDING_APPROVAL', 'to_status' => 'APPROVED', 'actor' => ['id' => $this->manager->id, 'name' => $this->manager->name, 'role' => 'MANAGER'], 'occurred_at' => $data['decision']['decided_at'], 'note' => 'OK for Q4', 'forwarding_snapshot' => null, 'assignment' => null, 'approval_level' => 1, 'order' => null],
            $data['history'][3],
        );

        $entries = $this->decisionEntries();
        $this->assertCount(1, $entries);
        $this->assertSame(['APPROVED', 'PENDING_APPROVAL', 'APPROVED', $this->manager->id, 'MANAGER', 'OK for Q4', null], [
            $entries[0]['event'], $entries[0]['from_status'], $entries[0]['to_status'], $entries[0]['actor_id'],
            $entries[0]['actor_role'], $entries[0]['note'], $entries[0]['restricted_details'],
        ]);

        $row = $this->request->fresh();
        $this->assertSame(RequestStatus::Approved, $row->status);
        $this->assertSame($this->quotationId, $row->selected_quotation_id);
        $this->assertSame('Secret recommendation text', $row->recommendation_reason);
    }

    public function test_reject_sets_rejected_with_the_reason_and_audits_exactly_once(): void
    {
        $data = $this->reject()->assertOk()->json('data');

        $this->assertSame('REJECTED', $data['status']);
        $this->assertSame([], $data['allowed_actions']);
        $this->assertSame('REJECTED', $data['decision']['outcome']);
        $this->assertSame('Over budget this quarter', $data['decision']['note']);
        $this->assertSame(['id' => $this->manager->id, 'name' => $this->manager->name, 'role' => 'MANAGER'], $data['decision']['decided_by']);
        $this->assertSame(['CREATED', 'SUBMITTED', 'FORWARDED', 'REJECTED'], array_column($data['history'], 'event'));

        $entries = $this->decisionEntries();
        $this->assertCount(1, $entries);
        $this->assertSame(['REJECTED', 'PENDING_APPROVAL', 'REJECTED', 'MANAGER', 'Over budget this quarter'], [
            $entries[0]['event'], $entries[0]['from_status'], $entries[0]['to_status'], $entries[0]['actor_role'], $entries[0]['note'],
        ]);
        $this->assertSame(RequestStatus::Rejected, $this->request->fresh()->status);
    }

    // --- Approval comment (optional; blank -> null, §8.4) --------------------------------------

    public function test_an_approval_comment_is_optional_and_blank_is_stored_as_null(): void
    {
        foreach (['missing' => [], 'null' => ['comment' => null], 'empty' => ['comment' => ''], 'whitespace' => ['comment' => " \t\n "]] as $case => $body) {
            $request = $this->pendingRequestWithHistory($this->employee());

            $this->approve($body, $request)->assertOk()->assertJsonPath('data.decision.note', null);
            $this->assertNull(
                DB::table('audit_entries')->where('purchase_request_id', $request->id)->where('event', 'APPROVED')->value('note'),
                $case,
            );
        }
    }

    public function test_an_approval_comment_is_trimmed_and_limited(): void
    {
        $this->approve(['comment' => '  OK for Q4  '])->assertOk()->assertJsonPath('data.decision.note', 'OK for Q4');

        $longest = $this->pendingRequestWithHistory($this->employee());
        $this->approve(['comment' => str_repeat('a', 2000)], $longest)->assertOk();
    }

    public function test_an_invalid_approval_comment_is_refused_and_nothing_is_stored(): void
    {
        $before = $this->stored();

        foreach ([str_repeat('a', 2001), 12, ['OK'], true] as $comment) {
            $this->assertApiError($this->approve(['comment' => $comment]), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors(['comment']);
        }

        $this->assertSame($before, $this->stored());
    }

    // --- Rejection reason (required, non-blank) -----------------------------------------------

    public function test_a_missing_or_blank_rejection_reason_is_refused_and_nothing_is_stored(): void
    {
        $before = $this->stored();

        foreach (['missing' => [], 'null' => ['reason' => null], 'empty' => ['reason' => ''], 'whitespace' => ['reason' => " \t\n "]] as $case => $body) {
            $this->assertApiError($this->reject($body), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors(['reason']);
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_an_invalid_rejection_reason_is_refused_and_nothing_is_stored(): void
    {
        $before = $this->stored();

        foreach ([str_repeat('a', 2001), 12, ['Too much'], false] as $reason) {
            $this->assertApiError($this->reject(['reason' => $reason]), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors(['reason']);
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_a_rejection_reason_is_trimmed_and_the_longest_is_accepted(): void
    {
        $this->reject(['reason' => "  Over budget\n"])->assertOk()->assertJsonPath('data.decision.note', 'Over budget');

        $longest = $this->pendingRequestWithHistory($this->employee());
        $this->reject(['reason' => str_repeat('a', 2000)], $longest)->assertOk();
    }

    // --- Roles (403) and visibility (404) -----------------------------------------------------

    public function test_only_managers_may_decide(): void
    {
        $before = $this->stored();

        foreach ([$this->owner, $this->employee(), $this->procurement] as $user) {
            $this->assertApiError($this->approve(as: $user), 403, 'FORBIDDEN_ROLE');
            $this->assertApiError($this->reject(as: $user), 403, 'FORBIDDEN_ROLE');
            // The role is decided before input: an invalid body is still 403.
            $this->assertApiError($this->reject([], as: $user), 403, 'FORBIDDEN_ROLE');
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_guests_cannot_decide(): void
    {
        $this->app['auth']->forgetGuards();

        $this->assertApiError($this->postJson("/api/requests/{$this->request->id}/approve", []), 401, 'UNAUTHENTICATED');
        $this->assertApiError($this->postJson("/api/requests/{$this->request->id}/reject", ['reason' => 'No']), 401, 'UNAUTHENTICATED');
        $this->assertSame(RequestStatus::PendingApproval, $this->request->fresh()->status);
    }

    public function test_drafts_unknown_and_malformed_ids_are_404_before_input_validation(): void
    {
        $draft = $this->draftFor($this->employee());

        foreach ([$draft->id, 999999, 'abc', '1.5'] as $id) {
            $this->assertApiError($this->actingAs($this->manager)->postJson("/api/requests/$id/approve", ['comment' => ['bad']]), 404, 'NOT_FOUND');
            $this->assertApiError($this->actingAs($this->manager)->postJson("/api/requests/$id/reject", []), 404, 'NOT_FOUND');
        }

        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status);
        $this->assertSame(0, DB::table('audit_entries')->where('purchase_request_id', $draft->id)->count());
    }

    // --- State (409, under the lock) ----------------------------------------------------------

    public function test_a_submitted_request_is_not_pending_approval(): void
    {
        $submitted = $this->requestIn(RequestStatus::Submitted);
        $before = $this->stored($submitted);

        foreach ([$this->approve(request: $submitted), $this->reject(request: $submitted)] as $response) {
            $this->assertApiError($response, 409, 'NOT_PENDING_APPROVAL')
                ->assertJsonPath('details', ['current_status' => 'SUBMITTED']);
        }

        $this->assertSame($before, $this->stored($submitted));
    }

    public function test_a_repeated_or_opposite_decision_is_already_decided_and_changes_nothing(): void
    {
        $cases = [
            ['approve', 'approve', 'APPROVED'],
            ['approve', 'reject', 'APPROVED'],
            ['reject', 'reject', 'REJECTED'],
            ['reject', 'approve', 'REJECTED'],
        ];

        foreach ($cases as [$first, $second, $final]) {
            $request = $this->pendingRequestWithHistory($this->employee());
            $this->{$first}(request: $request)->assertOk();
            $after = $this->stored($request);

            $this->assertApiError($this->{$second}(request: $request), 409, 'ALREADY_DECIDED')
                ->assertJsonPath('message', 'This request has already been decided by another user. Reload to see the outcome.')
                ->assertJsonPath('details', ['current_status' => $final]);

            $this->assertSame($after, $this->stored($request), "$first then $second");
        }
    }

    public function test_a_second_manager_loses_the_race_with_already_decided(): void
    {
        // Both managers loaded the pending request; the first to decide wins.
        $this->approve()->assertOk();
        $after = $this->stored();

        $this->assertApiError($this->reject(as: $this->manager()), 409, 'ALREADY_DECIDED')
            ->assertJsonPath('details', ['current_status' => 'APPROVED']);
        $this->assertSame($after, $this->stored());
    }

    public function test_input_validation_is_reported_before_the_state_conflict(): void
    {
        // API contract §2: malformed input (422) wins over the state (409).
        $this->approve()->assertOk();

        $this->assertApiError($this->reject(['reason' => ' ']), 422, 'VALIDATION_FAILED');
        $this->assertApiError($this->approve(['comment' => str_repeat('a', 2001)]), 422, 'VALIDATION_FAILED');
    }

    // --- Atomicity (AC5.2) and backstops ------------------------------------------------------

    public function test_a_failing_audit_write_rolls_back_the_decision(): void
    {
        $before = $this->stored();

        // The request row is updated first; make the audit insert that follows it fail.
        AuditEntry::creating(fn () => throw new \RuntimeException('simulated audit failure'));

        $this->approve()->assertStatus(500);
        $this->reject()->assertStatus(500);

        $this->assertSame($before, $this->stored());
        $this->assertSame(RequestStatus::PendingApproval, $this->request->fresh()->status);
    }

    public function test_the_database_refuses_a_rejected_entry_without_a_reason_and_the_rejection_rolls_back(): void
    {
        $before = $this->stored();

        // Drop the reason on its way to the database: audit_entries_decision_shape refuses the row.
        AuditEntry::creating(function (AuditEntry $entry) {
            $entry->note = null;
        });

        $this->reject()->assertStatus(500);

        $this->assertSame($before, $this->stored());
    }

    public function test_the_one_decision_key_stops_a_second_decision_that_slipped_past_the_state_check(): void
    {
        // A stray APPROVED entry, as if an earlier decision had written its audit entry but the
        // request still read PENDING_APPROVAL (e.g. a missing lock). The UNIQUE(request, step)
        // key refuses the REJECTED entry, and the whole rejection rolls back.
        DB::table('audit_entries')->insert([
            'purchase_request_id' => $this->request->id, 'event' => 'APPROVED', 'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'APPROVED', 'actor_id' => $this->manager->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(),
        ]);
        $before = $this->stored();

        $this->reject()->assertStatus(500);

        $this->assertSame($before, $this->stored());
        $this->assertSame(RequestStatus::PendingApproval, $this->request->fresh()->status);
    }

    /**
     * SQL assertion, not a concurrency test: the decision takes exactly one locking read of the
     * request row, then one of the budget, before the status change, which comes before the audit entry.
     */
    public function test_a_decision_locks_the_request_row_before_writing(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->reject()->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $find = fn (string $pattern) => array_keys(array_filter($queries, fn ($q) => preg_match($pattern, $q)));

        $lock = $find('/^select .* from `purchase_requests` .*for update$/');
        $budget = $find('/^select .* from `budgets` .*for update$/');
        $update = $find('/^update `purchase_requests`/');
        $audit = $find('/^insert into `audit_entries`/');

        $this->assertCount(1, $lock);
        $this->assertCount(1, $budget);
        $this->assertCount(1, $update);
        $this->assertCount(1, $audit);
        $this->assertLessThan($budget[0], $lock[0], 'the budget is locked last');
        $this->assertLessThan($update[0], $budget[0], 'locks before the write');
        $this->assertLessThan($audit[0], $update[0], 'status change before the audit entry');
    }

    // --- Reads ------------------------------------------------------------------------------

    public function test_managers_read_pending_requests_with_quotations_forwarding_and_the_decision_actions(): void
    {
        $this->draftFor($this->employee());
        $submitted = $this->requestIn(RequestStatus::Submitted);

        $list = $this->actingAs($this->manager)->getJson('/api/requests?status=PENDING_APPROVAL')->assertOk();
        $this->assertSame([$this->request->id], array_column($list->json('data'), 'id'));

        // Staff see every non-draft request, never drafts.
        $all = array_column($this->actingAs($this->manager)->getJson('/api/requests')->json('data'), 'status');
        $this->assertNotContains('DRAFT', $all);
        $this->assertContains('SUBMITTED', $all);

        $data = $this->actingAs($this->manager)->getJson("/api/requests/{$this->request->id}")->assertOk()->json('data');
        $this->assertSame(['approve', 'reject'], $data['allowed_actions']);
        $this->assertNull($data['decision']);
        $this->assertSame([['Confidential Supplier Ltd', '4321.99']], array_map(fn ($q) => [$q['supplier_name'], $q['total_amount']], $data['quotations']));
        $this->assertSame($this->quotationId, $data['forwarding']['selected_quotation_id']);
        $this->assertSame('Secret recommendation text', $data['forwarding']['recommendation_reason']);
        $this->assertSame('Confidential Supplier Ltd', $data['history'][2]['forwarding_snapshot']['supplier_name']);

        // No decision is offered on a request that is not pending, nor to Procurement (who may only
        // change the Manager), nor to a Manager who is not assigned.
        $this->actingAs($this->manager)->getJson("/api/requests/{$submitted->id}")->assertJsonPath('data.allowed_actions', []);
        $this->actingAs($this->procurement)->getJson("/api/requests/{$this->request->id}")->assertJsonPath('data.allowed_actions', ['assign_manager']);
        $this->actingAs($this->manager())->getJson("/api/requests/{$this->request->id}")->assertJsonPath('data.allowed_actions', []);
    }

    public function test_decided_requests_offer_nothing_but_recording_the_order_of_an_approved_one_to_procurement(): void
    {
        $rejected = $this->request;
        $this->reject()->assertOk();
        $approved = $this->pendingRequestWithHistory($this->owner);
        $this->approve(request: $approved)->assertOk();

        foreach ([$this->manager, $this->procurement, $this->owner] as $user) {
            $offered = fn (PurchaseRequest $request) => $this->actingAs($user)->getJson("/api/requests/{$request->id}")->assertOk()->json('data.allowed_actions');

            $this->assertSame([], $offered($rejected), "{$user->role->value}, rejected");
            $this->assertSame($user === $this->procurement ? ['issue_order'] : [], $offered($approved), "{$user->role->value}, approved");
        }
    }

    public function test_decided_requests_are_final_for_procurement(): void
    {
        $this->reject()->assertOk();
        $after = $this->stored();
        $base = "/api/requests/{$this->request->id}";

        $responses = [
            $this->actingAs($this->procurement)->postJson("$base/quotations", ['supplier_id' => $this->supplier()->id, 'total_amount' => '1.00', 'currency' => 'EUR']),
            $this->actingAs($this->procurement)->patchJson("$base/quotations/{$this->quotationId}", ['total_amount' => '1.00']),
            $this->actingAs($this->procurement)->deleteJson("$base/quotations/{$this->quotationId}"),
            $this->actingAs($this->procurement)->postJson("$base/forward", ['selected_quotation_id' => $this->quotationId, 'recommendation_reason' => 'Again', 'expected_quotation_revision' => 1, 'assigned_manager_id' => $this->manager->id, 'second_manager_id' => null]),
            $this->actingAs($this->procurement)->postJson("$base/assignment", ['level' => 1, 'assigned_manager_id' => $this->manager()->id, 'expected_assigned_manager_id' => $this->manager->id, 'reason' => 'Too late']),
        ];

        foreach ($responses as $response) {
            $this->assertApiError($response, 409, 'REQUEST_FINAL')->assertJsonPath('details', ['current_status' => 'REJECTED']);
        }

        $this->assertSame($after, $this->stored());
    }

    // --- Employee confidentiality (AC6.1, AC6.2) ----------------------------------------------

    public function test_the_employee_sees_the_outcome_and_note_but_no_staff_data(): void
    {
        foreach (['approve' => ['comment' => 'OK for Q4'], 'reject' => ['reason' => 'Over budget this quarter']] as $decision => $body) {
            $owner = $this->employee();
            $request = $this->pendingRequestWithHistory($owner);
            $this->{$decision}($body, $request)->assertOk();
            $note = reset($body);
            $outcome = $decision === 'approve' ? 'APPROVED' : 'REJECTED';

            $detail = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk();
            $list = $this->actingAs($owner)->getJson('/api/requests')->assertOk();

            $data = $detail->json('data');
            $this->assertSame(
                ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'],
                array_keys($data),
            );
            $this->assertSame($outcome, $data['status']);
            $this->assertSame(['outcome' => $outcome, 'note' => $note, 'decided_at' => $data['decision']['decided_at']], $data['decision']);
            $this->assertSame(
                ['event' => $outcome, 'from_status' => 'PENDING_APPROVAL', 'to_status' => $outcome, 'actor_role' => 'MANAGER', 'occurred_at' => $data['decision']['decided_at'], 'note' => $note],
                $data['history'][3],
            );
            $this->assertSame([], $data['allowed_actions']);

            foreach ([$detail, $list] as $response) {
                $this->assertSame([], array_values(array_intersect(self::EMPLOYEE_FORBIDDEN, $this->allKeys($response->json()))));
                foreach (['Confidential Supplier Ltd', '4321.99', 'Secret recommendation text', $this->manager->name] as $secret) {
                    $this->assertStringNotContainsString($secret, $response->getContent());
                }
            }
        }
    }
}
