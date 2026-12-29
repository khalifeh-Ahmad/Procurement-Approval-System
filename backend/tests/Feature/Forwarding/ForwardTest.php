<?php

namespace Tests\Feature\Forwarding;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ForwardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $procurement;

    private User $manager;

    private Supplier $supplierB;

    private PurchaseRequest $request;

    private Budget $budget;

    /** Quotation ids on $request: [Supplier A 3100.00, Supplier B 2950.00]. Revision is 2. */
    private array $quotationIds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->employee();
        $this->procurement = $this->procurement();
        $this->manager = $this->manager();
        $this->request = $this->submittedRequestWithHistory($this->owner);
        $this->budget = $this->budgetFor($this->request);

        $supplierA = $this->supplier('Supplier A');
        $this->supplierB = $this->supplier('Supplier B');
        $this->quotationIds = [
            $this->addQuotation($this->request, $supplierA, '3100.00'),
            $this->addQuotation($this->request, $this->supplierB, '2950.00'),
        ];
    }

    private function submittedRequestWithHistory(User $owner): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        return $request;
    }

    /** Through the API, so the revision is real. */
    private function addQuotation(PurchaseRequest $request, Supplier $supplier, string $amount): int
    {
        $quotations = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $supplier->id, 'total_amount' => $amount, 'currency' => 'EUR',
        ])->assertCreated()->json('data.quotations');

        return end($quotations)['id'];
    }

    private function body(array $overrides = []): array
    {
        return array_merge([
            'selected_quotation_id' => $this->quotationIds[1],
            'recommendation_reason' => 'Lowest price, 5-day delivery',
            'expected_quotation_revision' => 2,
            'assigned_manager_id' => $this->manager->id,
            'second_manager_id' => null,
        ], $overrides);
    }

    private function forward(array $overrides = [], ?PurchaseRequest $request = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->procurement)
            ->postJson('/api/requests/'.($request ?? $this->request)->id.'/forward', $this->body($overrides));
    }

    /** The request row and its audit entries as stored, for "nothing was stored" assertions. */
    private function stored(?PurchaseRequest $request = null): array
    {
        $id = ($request ?? $this->request)->id;

        return [
            'request' => (array) DB::table('purchase_requests')->find($id),
            'audit' => DB::table('audit_entries')->where('purchase_request_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'quotations' => DB::table('quotations')->where('purchase_request_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    // --- Success (AC2.1, AC2.2) ---------------------------------------------------------------

    public function test_forward_selects_the_quotation_stores_the_reason_changes_status_and_audits_once(): void
    {
        $this->travelTo(now()->startOfSecond());
        $response = $this->forward()->assertOk();

        $response->assertJsonPath('data.id', $this->request->id)
            ->assertJsonPath('data.status', 'PENDING_APPROVAL')
            ->assertJsonPath('data.quotation_revision', 2)
            // No quotation actions any more; Procurement may only change the Manager.
            ->assertJsonPath('data.allowed_actions', ['assign_manager'])
            ->assertJsonPath('data.assigned_manager', ['id' => $this->manager->id, 'name' => $this->manager->name])
            ->assertJsonCount(2, 'data.quotations');

        $this->assertSame([
            'selected_quotation_id' => $this->quotationIds[1],
            'recommendation_reason' => 'Lowest price, 5-day delivery',
            'forwarded_by' => ['id' => $this->procurement->id, 'name' => $this->procurement->name, 'role' => 'PROCUREMENT'],
            'forwarded_at' => now()->utc()->toIso8601ZuluString(),
        ], $response->json('data.forwarding'));

        $history = $response->json('data.history');
        $this->assertSame(['CREATED', 'SUBMITTED', 'FORWARDED'], array_column($history, 'event'));
        $this->assertNull($history[0]['forwarding_snapshot']);
        $this->assertNull($history[1]['forwarding_snapshot']);
        $this->assertSame([
            'event' => 'FORWARDED',
            'from_status' => 'SUBMITTED',
            'to_status' => 'PENDING_APPROVAL',
            'actor' => ['id' => $this->procurement->id, 'name' => $this->procurement->name, 'role' => 'PROCUREMENT'],
            'occurred_at' => now()->utc()->toIso8601ZuluString(),
            'note' => null,
            'forwarding_snapshot' => [
                'selected_quotation_id' => $this->quotationIds[1],
                'supplier_name' => 'Supplier B',
                'total_amount' => '2950.00',
                'currency' => 'EUR',
                'recommendation_reason' => 'Lowest price, 5-day delivery',
                'quotation_revision' => 2,
                'assigned_manager' => ['id' => $this->manager->id, 'name' => $this->manager->name],
                'approval_levels' => 1,
                'approval_threshold' => '10000.00',
                'second_manager' => null,
                'budget' => [
                    'id' => $this->budget->id,
                    'department' => ['id' => $this->budget->department_id, 'name' => $this->budget->department->name],
                    'year' => now()->utc()->year,
                ],
            ],
            'assignment' => null,
            'approval_level' => null,
            'order' => null,
        ], $history[2]);

        $row = $this->request->fresh();
        $this->assertSame(RequestStatus::PendingApproval, $row->status);
        $this->assertSame($this->quotationIds[1], $row->selected_quotation_id);
        $this->assertSame('Lowest price, 5-day delivery', $row->recommendation_reason);
        $this->assertSame($this->manager->id, $row->assigned_manager_id);
        $this->assertSame(2, $row->quotation_revision, 'Forwarding does not change the revision');

        $forwarded = AuditEntry::query()->where('purchase_request_id', $this->request->id)->where('event', 'FORWARDED')->get();
        $this->assertCount(1, $forwarded);
        $this->assertSame($this->procurement->id, $forwarded[0]->actor_id);
    }

    public function test_the_audit_snapshot_is_historical_and_survives_later_changes(): void
    {
        $this->forward()->assertOk();

        // Neither a supplier rename nor a (backstop-bypassing) change to the stored quotation
        // changes what the FORWARDED entry recorded.
        $this->actingAs($this->procurement)->patchJson("/api/suppliers/{$this->supplierB->id}", ['name' => 'Renamed B'])->assertOk();
        DB::table('quotations')->where('id', $this->quotationIds[1])->update(['total_amount' => '1.00', 'supplier_name' => 'Changed']);

        $snapshot = $this->actingAs($this->manager())->getJson("/api/requests/{$this->request->id}")
            ->assertOk()->json('data.history.2.forwarding_snapshot');

        $this->assertSame('Supplier B', $snapshot['supplier_name']);
        $this->assertSame('2950.00', $snapshot['total_amount']);
        $this->assertSame('Lowest price, 5-day delivery', $snapshot['recommendation_reason']);
    }

    public function test_managers_see_the_forwarding_and_only_the_assigned_one_is_offered_the_decision(): void
    {
        $this->forward()->assertOk();

        foreach ([[$this->manager, ['approve', 'reject']], [$this->manager(), []]] as [$viewer, $actions]) {
            $this->actingAs($viewer)->getJson("/api/requests/{$this->request->id}")
                ->assertOk()
                ->assertJsonPath('data.status', 'PENDING_APPROVAL')
                ->assertJsonPath('data.assigned_manager.id', $this->manager->id)
                ->assertJsonPath('data.forwarding.selected_quotation_id', $this->quotationIds[1])
                ->assertJsonPath('data.forwarding.recommendation_reason', 'Lowest price, 5-day delivery')
                ->assertJsonPath('data.allowed_actions', $actions);
        }
    }

    public function test_a_submitted_request_shows_null_forwarding_and_offers_forward(): void
    {
        $this->actingAs($this->procurement)->getJson("/api/requests/{$this->request->id}")
            ->assertOk()
            ->assertJsonPath('data.forwarding', null)
            ->assertJsonPath('data.history.1.forwarding_snapshot', null)
            ->assertJsonPath('data.allowed_actions', ['add_quotation', 'update_quotation', 'delete_quotation', 'forward']);
    }

    public function test_forward_is_offered_only_while_the_request_has_a_quotation(): void
    {
        $actions = fn (PurchaseRequest $request) => $this->actingAs($this->procurement)
            ->getJson("/api/requests/{$request->id}")->assertOk()->json('data.allowed_actions');

        $empty = $this->submittedRequestWithHistory($this->owner);
        $this->assertSame(['add_quotation', 'update_quotation', 'delete_quotation'], $actions($empty));

        // Adding the first quotation offers forward, in the mutation response and on reload.
        $added = $this->actingAs($this->procurement)->postJson("/api/requests/{$empty->id}/quotations", [
            'supplier_id' => $this->supplierB->id, 'total_amount' => '10.00', 'currency' => 'EUR',
        ])->assertCreated();
        $this->assertContains('forward', $added->json('data.allowed_actions'));
        $this->assertContains('forward', $actions($empty));

        // Deleting the last one withdraws it again.
        $deleted = $this->actingAs($this->procurement)->deleteJson("/api/requests/{$empty->id}/quotations/".$added->json('data.quotations.0.id'))->assertOk();
        $this->assertNotContains('forward', $deleted->json('data.allowed_actions'));

        // The hint is not the guard: forwarding anyway is still refused.
        $this->assertApiError($this->forward(['expected_quotation_revision' => 2], $empty), 422, 'NO_QUOTATIONS');
    }

    public function test_the_reason_is_trimmed(): void
    {
        $this->forward(['recommendation_reason' => "  Fastest delivery \n"])->assertOk()
            ->assertJsonPath('data.forwarding.recommendation_reason', 'Fastest delivery');
    }

    // --- Who may forward (403 / 404 / 401) ----------------------------------------------------

    public function test_only_procurement_may_forward(): void
    {
        $before = $this->stored();

        foreach ([$this->owner, $this->manager()] as $user) {
            // 403 is decided without loading the request or validating the body.
            $this->assertApiError($this->actingAs($user)->postJson("/api/requests/{$this->request->id}/forward", []), 403, 'FORBIDDEN_ROLE');
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_guests_cannot_forward(): void
    {
        $this->app['auth']->forgetGuards();

        $this->assertApiError($this->postJson("/api/requests/{$this->request->id}/forward", $this->body()), 401, 'UNAUTHENTICATED');
        $this->assertSame(RequestStatus::Submitted, $this->request->fresh()->status);
    }

    public function test_drafts_unknown_and_malformed_ids_are_404_before_input_validation(): void
    {
        $draft = $this->draftFor($this->owner);

        foreach ([$draft->id, 999999, 'abc', '1x'] as $id) {
            $this->assertApiError($this->actingAs($this->procurement)->postJson("/api/requests/$id/forward", []), 404, 'NOT_FOUND');
        }

        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status);
    }

    // --- Input shape (422 VALIDATION_FAILED) --------------------------------------------------

    public function test_a_blank_or_missing_reason_is_refused_and_nothing_is_stored(): void
    {
        $before = $this->stored();

        foreach (['', '   ', "\n\t", null, 42, str_repeat('x', 2001)] as $reason) {
            $this->assertApiError($this->forward(['recommendation_reason' => $reason]), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors('recommendation_reason');
        }
        $body = $this->body();
        unset($body['recommendation_reason']);
        $this->assertApiError($this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/forward", $body), 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('recommendation_reason');

        $this->assertSame($before, $this->stored());
    }

    public function test_the_longest_reason_is_accepted(): void
    {
        $this->forward(['recommendation_reason' => str_repeat('x', 2000)])->assertOk();
    }

    public function test_selection_and_revision_input_is_validated(): void
    {
        $before = $this->stored();

        $cases = [
            ['selected_quotation_id' => null],
            ['selected_quotation_id' => 'abc'],
            ['selected_quotation_id' => 0],
            ['selected_quotation_id' => 1.5],
            ['expected_quotation_revision' => null],
            ['expected_quotation_revision' => -1],
            ['expected_quotation_revision' => 'two'],
        ];

        foreach ($cases as $overrides) {
            $this->assertApiError($this->forward($overrides), 422, 'VALIDATION_FAILED')
                ->assertJsonValidationErrors(array_keys($overrides));
        }

        $this->assertSame($before, $this->stored());
    }

    // --- Quotation rules (422, checked under the lock after state and revision) ---------------

    public function test_a_request_without_quotations_cannot_be_forwarded(): void
    {
        $empty = $this->submittedRequestWithHistory($this->owner);
        $before = $this->stored($empty);

        $this->assertApiError($this->forward(['expected_quotation_revision' => 0], $empty), 422, 'NO_QUOTATIONS')
            ->assertJsonValidationErrors('selected_quotation_id');

        $this->assertSame($before, $this->stored($empty));
    }

    public function test_a_request_whose_quotations_were_all_deleted_cannot_be_forwarded(): void
    {
        foreach ($this->quotationIds as $id) {
            $this->actingAs($this->procurement)->deleteJson("/api/requests/{$this->request->id}/quotations/$id")->assertOk();
        }
        $before = $this->stored();

        $this->assertApiError($this->forward(['expected_quotation_revision' => 4]), 422, 'NO_QUOTATIONS');

        $this->assertSame($before, $this->stored());
    }

    public function test_a_quotation_of_another_request_or_an_unknown_one_cannot_be_selected(): void
    {
        $other = $this->submittedRequestWithHistory($this->employee());
        $foreign = $this->addQuotation($other, $this->supplierB, '10.00');
        $before = [$this->stored(), $this->stored($other)];

        foreach ([$foreign, 999999] as $id) {
            $this->assertApiError($this->forward(['selected_quotation_id' => $id]), 422, 'VALIDATION_FAILED')
                ->assertJsonPath('errors.selected_quotation_id.0', 'The selected quotation does not belong to this request.');
        }

        $this->assertSame($before, [$this->stored(), $this->stored($other)]);
    }

    // --- Conflicts (409, under the lock) ------------------------------------------------------

    public function test_a_stale_revision_is_quotations_changed_and_nothing_is_stored(): void
    {
        $before = $this->stored();

        foreach ([0, 1, 3] as $revision) {
            $this->assertApiError($this->forward(['expected_quotation_revision' => $revision]), 409, 'QUOTATIONS_CHANGED')
                ->assertJsonPath('message', 'Quotations changed; review and retry.')
                ->assertJsonPath('details', ['current_status' => 'SUBMITTED']);
        }

        $this->assertSame($before, $this->stored());
    }

    public function test_an_edit_after_the_caller_loaded_the_request_makes_their_forward_stale(): void
    {
        $seen = $this->actingAs($this->procurement)->getJson("/api/requests/{$this->request->id}")->json('data.quotation_revision');

        // Someone else edits the selected quotation's amount before the forward arrives.
        $this->actingAs($this->procurement())->patchJson("/api/requests/{$this->request->id}/quotations/{$this->quotationIds[1]}", ['total_amount' => '9999.00'])->assertOk();

        $this->assertApiError($this->forward(['expected_quotation_revision' => $seen]), 409, 'QUOTATIONS_CHANGED');
        $this->assertNull($this->request->fresh()->selected_quotation_id);

        // After reloading, the caller forwards what they now see, and the snapshot has the new amount.
        $this->forward(['expected_quotation_revision' => 3])->assertOk()
            ->assertJsonPath('data.history.2.forwarding_snapshot.total_amount', '9999.00')
            ->assertJsonPath('data.history.2.forwarding_snapshot.quotation_revision', 3);
    }

    public function test_the_revision_conflict_wins_over_quotation_rules(): void
    {
        // Stale revision and a wrong quotation: 409 (state/revision) comes before 422 (data rules).
        $this->assertApiError($this->forward(['expected_quotation_revision' => 1, 'selected_quotation_id' => 999999]), 409, 'QUOTATIONS_CHANGED');
    }

    public function test_a_second_forward_is_already_forwarded_and_changes_nothing(): void
    {
        $this->forward()->assertOk();
        $after = $this->stored();

        // Same body, a different selection, and a stale revision: the state conflict wins in each.
        foreach ([[], ['selected_quotation_id' => $this->quotationIds[0], 'recommendation_reason' => 'Other'], ['expected_quotation_revision' => 1]] as $overrides) {
            $this->assertApiError($this->forward($overrides), 409, 'ALREADY_FORWARDED')
                ->assertJsonPath('details', ['current_status' => 'PENDING_APPROVAL']);
        }

        $this->assertSame($after, $this->stored());
        $this->assertSame(1, AuditEntry::query()->where('purchase_request_id', $this->request->id)->where('event', 'FORWARDED')->count());
    }

    public function test_final_requests_are_request_final(): void
    {
        foreach ([RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);
            $before = $this->stored($request);

            $this->assertApiError($this->forward(['expected_quotation_revision' => 0], $request), 409, 'REQUEST_FINAL')
                ->assertJsonPath('details', ['current_status' => $status->value]);

            $this->assertSame($before, $this->stored($request));
        }
    }

    // --- Atomicity (AC5.2) --------------------------------------------------------------------

    public function test_a_failing_audit_write_rolls_back_selection_reason_and_status(): void
    {
        $before = $this->stored();

        // The request row is updated first; make the audit insert that follows it fail.
        AuditEntry::creating(fn () => throw new \RuntimeException('simulated audit failure'));

        $this->forward()->assertStatus(500);

        $this->assertSame($before, $this->stored());
        $row = $this->request->fresh();
        $this->assertSame(RequestStatus::Submitted, $row->status);
        $this->assertNull($row->selected_quotation_id);
        $this->assertNull($row->recommendation_reason);
    }

    public function test_the_database_refuses_a_forwarded_entry_without_a_snapshot_and_the_forward_rolls_back(): void
    {
        $before = $this->stored();

        // Drop the snapshot on its way to the database: the CHECK constraint refuses the row.
        AuditEntry::creating(function (AuditEntry $entry) {
            $entry->restricted_details = null;
        });

        $this->forward()->assertStatus(500);

        $this->assertSame($before, $this->stored());
    }

    /**
     * SQL assertion, not a concurrency test: the forward takes exactly one locking read of the
     * request row, before it reads the quotations, then one of the budget, before any write.
     */
    public function test_forward_locks_the_request_row_before_reading_quotations_and_writing(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->forward()->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $find = fn (string $pattern) => array_keys(array_filter($queries, fn ($q) => preg_match($pattern, $q)));

        $lock = $find('/^select .* from `purchase_requests` .*for update$/');
        $quotations = $find('/^select .* from `quotations` .*for update$/');
        $budget = $find('/^select .* from `budgets` .*for update$/');
        $update = $find('/^update `purchase_requests`/');
        $audit = $find('/^insert into `audit_entries`/');

        $this->assertCount(1, $lock);
        $this->assertCount(1, $quotations);
        $this->assertCount(1, $budget);
        $this->assertCount(1, $update);
        $this->assertCount(1, $audit);
        $this->assertLessThan($quotations[0], $lock[0], 'lock before reading quotations');
        $this->assertLessThan($budget[0], $quotations[0], 'the budget is locked last');
        $this->assertLessThan($update[0], $budget[0], 'budget locked before the write');
        $this->assertLessThan($audit[0], $update[0], 'status change before the audit entry');
    }

    // --- After forwarding ---------------------------------------------------------------------

    public function test_quotations_stay_locked_after_forwarding(): void
    {
        $this->forward()->assertOk();
        $after = $this->stored();
        $url = "/api/requests/{$this->request->id}/quotations";

        $responses = [
            $this->actingAs($this->procurement)->postJson($url, ['supplier_id' => $this->supplierB->id, 'total_amount' => '1.00', 'currency' => 'EUR']),
            $this->actingAs($this->procurement)->patchJson("$url/{$this->quotationIds[0]}", ['total_amount' => '1.00']),
            $this->actingAs($this->procurement)->deleteJson("$url/{$this->quotationIds[1]}"),
            $this->actingAs($this->procurement)->deleteJson("$url/{$this->quotationIds[0]}"),
        ];

        foreach ($responses as $response) {
            $this->assertApiError($response, 409, 'QUOTATIONS_LOCKED')->assertJsonPath('details', ['current_status' => 'PENDING_APPROVAL']);
        }

        $this->assertSame($after, $this->stored());
    }
}
