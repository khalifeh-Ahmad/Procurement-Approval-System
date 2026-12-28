<?php

namespace Tests\Feature\Quotations;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class QuotationTest extends TestCase
{
    use RefreshDatabase;

    private User $procurement;

    private Supplier $supplierA;

    private PurchaseRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->procurement = $this->procurement();
        $this->supplierA = $this->supplier('Supplier A');
        $this->request = $this->requestIn(RequestStatus::Submitted); // currency EUR
    }

    private function body(array $overrides = []): array
    {
        return array_merge(['supplier_id' => $this->supplierA->id, 'total_amount' => '3100.00', 'currency' => 'EUR'], $overrides);
    }

    private function add(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/quotations", $this->body($overrides));
    }

    private function url(Quotation|int|string $quotation, ?PurchaseRequest $request = null): string
    {
        $id = $quotation instanceof Quotation ? $quotation->id : $quotation;

        return '/api/requests/'.($request ?? $this->request)->id."/quotations/$id";
    }

    private function revision(?PurchaseRequest $request = null): int
    {
        return ($request ?? $this->request)->fresh()->quotation_revision;
    }

    /** Quotation rows as stored, for "nothing changed" assertions. */
    private function quotationRows(): array
    {
        return DB::table('quotations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    // --- Create / edit / delete and the revision (AC2.0a–c) -----------------------------------

    public function test_revision_starts_at_zero_and_each_successful_mutation_adds_exactly_one(): void
    {
        $this->assertSame(0, $this->revision());
        $this->actingAs($this->procurement)->getJson("/api/requests/{$this->request->id}")
            ->assertJsonPath('data.quotation_revision', 0)
            ->assertJsonPath('data.quotations', []);

        $first = $this->add()->assertCreated()->assertJsonPath('data.quotation_revision', 1);
        $firstId = $first->json('data.quotations.0.id');

        $second = $this->add(['total_amount' => '2950.00'])->assertCreated()->assertJsonPath('data.quotation_revision', 2);
        $this->assertCount(2, $second->json('data.quotations'));

        $this->actingAs($this->procurement)->patchJson($this->url($firstId), ['total_amount' => '3000.50'])
            ->assertOk()
            ->assertJsonPath('data.quotation_revision', 3)
            ->assertJsonPath('data.quotations.0.total_amount', '3000.50');

        // Resending the current values is still a successful edit.
        $this->actingAs($this->procurement)->patchJson($this->url($firstId), ['total_amount' => '3000.50'])
            ->assertOk()
            ->assertJsonPath('data.quotation_revision', 4);

        $this->actingAs($this->procurement)->deleteJson($this->url($firstId))
            ->assertOk()
            ->assertJsonPath('data.quotation_revision', 5)
            ->assertJsonCount(1, 'data.quotations')
            ->assertJsonPath('data.quotations.0.total_amount', '2950.00');

        $this->assertSame(5, $this->revision());
        $this->assertDatabaseMissing('quotations', ['id' => $firstId]);
    }

    public function test_create_returns_the_staff_detail_with_the_quotation(): void
    {
        $response = $this->add(['total_amount' => '3100.5'])->assertCreated();

        $response->assertJsonPath('data.id', $this->request->id)
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.allowed_actions', ['add_quotation', 'update_quotation', 'delete_quotation', 'forward']);

        $quotation = $response->json('data.quotations.0');
        $this->assertSame(['id', 'supplier_id', 'supplier_name', 'total_amount', 'currency', 'approval_levels_if_selected', 'fits_budget_if_selected', 'updated_at'], array_keys($quotation));
        $this->assertSame($this->supplierA->id, $quotation['supplier_id']);
        $this->assertSame('Supplier A', $quotation['supplier_name']);
        $this->assertSame('3100.50', $quotation['total_amount'], 'Money is a two-decimal string');
        $this->assertSame('EUR', $quotation['currency']);
    }

    public function test_amount_must_be_a_decimal_string_not_a_json_number(): void
    {
        foreach ([1234.5, 7, 3100.00] as $number) {
            $this->assertApiError($this->add(['total_amount' => $number]), 422, 'VALIDATION_FAILED')
                ->assertJsonPath('errors.total_amount.0', 'The total amount must be a decimal string, for example "2950.00".');
        }
        $id = $this->add()->json('data.quotations.0.id');
        $this->assertApiError($this->actingAs($this->procurement)->patchJson($this->url($id), ['total_amount' => 99]), 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('total_amount');

        // Strings without decimals are fine and come back with two.
        $this->add(['total_amount' => '7'])->assertCreated()->assertJsonPath('data.quotations.1.total_amount', '7.00');
        $this->assertSame('3100.00', Quotation::find($id)->total_amount);
    }

    public function test_quotation_changes_are_not_business_audited(): void
    {
        $id = $this->add()->json('data.quotations.0.id');
        $this->actingAs($this->procurement)->patchJson($this->url($id), ['total_amount' => '1.00'])->assertOk();
        $this->actingAs($this->procurement)->deleteJson($this->url($id))->assertOk();

        $this->assertDatabaseCount('audit_entries', 0);
    }

    /**
     * SQL assertion, not a concurrency test: each mutation issues exactly one locking read of the
     * parent request row, before it writes any quotation.
     */
    public function test_mutations_lock_the_parent_request_row_before_writing(): void
    {
        $id = $this->add()->json('data.quotations.0.id');

        $calls = [
            'create' => fn () => $this->add()->assertCreated(),
            'edit' => fn () => $this->actingAs($this->procurement)->patchJson($this->url($id), ['total_amount' => '1.00'])->assertOk(),
            'delete' => fn () => $this->actingAs($this->procurement)->deleteJson($this->url($id))->assertOk(),
        ];

        foreach ($calls as $case => $call) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $call();
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $lock = array_keys(array_filter($queries, fn ($q) => preg_match('/^select .* from `purchase_requests` .*for update$/', $q)));
            $write = array_keys(array_filter($queries, fn ($q) => preg_match('/^(insert into|update|delete from) `quotations`/', $q)));
            $this->assertCount(1, $lock, "$case: one lock on the request row");
            $this->assertCount(1, $write, "$case: one quotation write");
            $this->assertLessThan($write[0], $lock[0], "$case: lock before write");
        }
    }

    // --- Supplier snapshot --------------------------------------------------------------------

    public function test_edit_without_supplier_id_keeps_the_snapshot_even_after_a_supplier_rename(): void
    {
        $id = $this->add()->json('data.quotations.0.id');
        $this->supplierA->update(['name' => 'Supplier A Renamed']);

        $this->actingAs($this->procurement)->patchJson($this->url($id), ['total_amount' => '99.00'])
            ->assertOk()
            ->assertJsonPath('data.quotations.0.supplier_name', 'Supplier A');
    }

    public function test_resending_the_same_supplier_id_keeps_the_snapshot_after_a_rename(): void
    {
        $id = $this->add()->json('data.quotations.0.id');
        $this->supplierA->update(['name' => 'Supplier A Renamed']);

        $this->actingAs($this->procurement)->patchJson($this->url($id), ['supplier_id' => $this->supplierA->id, 'total_amount' => '99.00'])
            ->assertOk()
            ->assertJsonPath('data.quotations.0.supplier_name', 'Supplier A')
            ->assertJsonPath('data.quotation_revision', 2);
    }

    public function test_edit_with_supplier_id_takes_a_new_snapshot(): void
    {
        $supplierB = $this->supplier('Supplier B');
        $id = $this->add()->json('data.quotations.0.id');

        $this->actingAs($this->procurement)->patchJson($this->url($id), ['supplier_id' => $supplierB->id])
            ->assertOk()
            ->assertJsonPath('data.quotations.0.supplier_id', $supplierB->id)
            ->assertJsonPath('data.quotations.0.supplier_name', 'Supplier B')
            ->assertJsonPath('data.quotations.0.total_amount', '3100.00');
    }

    // --- Roles (403) and visibility (404) -----------------------------------------------------

    public function test_employees_and_managers_cannot_mutate_quotations(): void
    {
        $quotation = $this->quotationOn($this->request, $this->supplierA);

        foreach ([$this->request->owner, $this->employee(), $this->manager()] as $user) {
            $this->assertApiError($this->actingAs($user)->postJson("/api/requests/{$this->request->id}/quotations", $this->body()), 403, 'FORBIDDEN_ROLE');
            $this->assertApiError($this->actingAs($user)->patchJson($this->url($quotation), ['total_amount' => '1.00']), 403, 'FORBIDDEN_ROLE');
            $this->assertApiError($this->actingAs($user)->deleteJson($this->url($quotation)), 403, 'FORBIDDEN_ROLE');
            // Decided before loading anything: unknown ids are 403 too.
            $this->assertApiError($this->actingAs($user)->deleteJson('/api/requests/999999/quotations/999999'), 403, 'FORBIDDEN_ROLE');
        }

        $this->assertSame(0, $this->revision());
        $this->assertSame('3100.00', $quotation->fresh()->total_amount);
    }

    public function test_guests_cannot_mutate_quotations(): void
    {
        $this->assertApiError($this->postJson("/api/requests/{$this->request->id}/quotations", $this->body()), 401, 'UNAUTHENTICATED');
    }

    public function test_drafts_are_invisible_to_procurement_so_quotation_calls_are_404(): void
    {
        $draft = $this->draftFor($this->employee());

        $this->assertApiError(
            $this->actingAs($this->procurement)->postJson("/api/requests/{$draft->id}/quotations", $this->body()),
            404, 'NOT_FOUND',
        );
        $this->assertDatabaseCount('quotations', 0);
        $this->assertSame(0, $this->revision($draft));
    }

    public function test_unknown_or_malformed_ids_are_404(): void
    {
        $quotation = $this->quotationOn($this->request, $this->supplierA);

        foreach (['999999', "{$quotation->id}abc", 'abc'] as $qid) {
            $this->assertApiError($this->actingAs($this->procurement)->patchJson($this->url($qid), ['total_amount' => '1.00']), 404, 'NOT_FOUND');
            $this->assertApiError($this->actingAs($this->procurement)->deleteJson($this->url($qid)), 404, 'NOT_FOUND');
        }

        $this->assertApiError($this->actingAs($this->procurement)->postJson('/api/requests/999999/quotations', $this->body()), 404, 'NOT_FOUND');
        $this->assertSame(0, $this->revision());
    }

    public function test_a_quotation_of_another_request_is_404_and_neither_request_changes(): void
    {
        $other = $this->requestIn(RequestStatus::Submitted);
        $foreign = $this->quotationOn($other, $this->supplierA);
        $rowsBefore = $this->quotationRows();

        $this->assertApiError($this->actingAs($this->procurement)->patchJson($this->url($foreign), ['total_amount' => '1.00']), 404, 'NOT_FOUND');
        $this->assertApiError($this->actingAs($this->procurement)->deleteJson($this->url($foreign)), 404, 'NOT_FOUND');

        $this->assertSame($rowsBefore, $this->quotationRows());
        $this->assertSame(0, $this->revision());
        $this->assertSame(0, $this->revision($other));
    }

    // --- State (409 QUOTATIONS_LOCKED / REQUEST_FINAL) ----------------------------------------

    public function test_quotations_are_locked_once_the_request_leaves_submitted(): void
    {
        $expected = [
            RequestStatus::PendingApproval->value => ['QUOTATIONS_LOCKED', 'Quotations are locked because the request has been forwarded.'],
            RequestStatus::Approved->value => ['REQUEST_FINAL', 'Request is final.'],
            RequestStatus::Rejected->value => ['REQUEST_FINAL', 'Request is final.'],
        ];

        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);
            $quotation = $this->quotationOn($request, $this->supplierA);
            $rowsBefore = $this->quotationRows();
            $updatedAt = $request->fresh()->updated_at;

            $calls = [
                $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", $this->body()),
                $this->actingAs($this->procurement)->patchJson($this->url($quotation, $request), ['total_amount' => '1.00']),
                $this->actingAs($this->procurement)->deleteJson($this->url($quotation, $request)),
            ];

            [$code, $message] = $expected[$status->value];
            foreach ($calls as $response) {
                $this->assertApiError($response, 409, $code)
                    ->assertJsonPath('message', $message)
                    ->assertJsonPath('details', ['current_status' => $status->value]);
            }

            $this->assertSame($rowsBefore, $this->quotationRows(), "$status->value: no quotation may change");
            $this->assertSame(0, $this->revision($request), "$status->value: revision must not change");
            $this->assertEquals($updatedAt, $request->fresh()->updated_at);
        }
    }

    public function test_state_conflict_wins_over_currency_mismatch(): void
    {
        foreach ([RequestStatus::PendingApproval->value => 'QUOTATIONS_LOCKED', RequestStatus::Approved->value => 'REQUEST_FINAL'] as $status => $code) {
            $request = $this->requestIn(RequestStatus::from($status));

            $this->assertApiError(
                $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", $this->body(['currency' => 'USD'])),
                409, $code,
            );
        }
    }

    // --- Validation (422) ---------------------------------------------------------------------

    public function test_create_input_is_validated_and_nothing_is_stored(): void
    {
        $invalid = [
            'missing supplier' => [['supplier_id' => null], 'supplier_id'],
            'unknown supplier' => [['supplier_id' => 999999], 'supplier_id'],
            'supplier not an integer' => [['supplier_id' => 'abc'], 'supplier_id'],
            'missing amount' => [['total_amount' => null], 'total_amount'],
            'zero amount' => [['total_amount' => '0'], 'total_amount'],
            'zero amount with decimals' => [['total_amount' => '0.00'], 'total_amount'],
            'negative amount' => [['total_amount' => '-5.00'], 'total_amount'],
            'negative number' => [['total_amount' => -5], 'total_amount'],
            'three decimals' => [['total_amount' => '10.005'], 'total_amount'],
            'exponent' => [['total_amount' => '1e3'], 'total_amount'],
            'thousands separator' => [['total_amount' => '1,000.00'], 'total_amount'],
            'text amount' => [['total_amount' => 'abc'], 'total_amount'],
            'too large for DECIMAL(12,2)' => [['total_amount' => '10000000000.00'], 'total_amount'],
            'boolean amount' => [['total_amount' => true], 'total_amount'],
            'JSON number amount' => [['total_amount' => 3100.5], 'total_amount'],
            'JSON integer amount' => [['total_amount' => 3100], 'total_amount'],
            'missing currency' => [['currency' => null], 'currency'],
            'unsupported currency' => [['currency' => 'JPY'], 'currency'],
            'lowercase currency' => [['currency' => 'eur'], 'currency'],
        ];

        foreach ($invalid as $case => [$overrides, $field]) {
            $response = $this->add($overrides);
            $this->assertSame(422, $response->status(), $case);
            $this->assertSame('VALIDATION_FAILED', $response->json('code'), $case);
            $response->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('quotations', 0);
        $this->assertSame(0, $this->revision());
    }

    public function test_the_largest_amount_that_fits_is_accepted(): void
    {
        $this->add(['total_amount' => '9999999999.99'])->assertCreated()
            ->assertJsonPath('data.quotations.0.total_amount', '9999999999.99');
    }

    public function test_currency_must_match_the_request_currency(): void
    {
        $response = $this->add(['currency' => 'USD']);

        $this->assertApiError($response, 422, 'CURRENCY_MISMATCH')
            ->assertJsonPath('errors.currency.0', 'The quotation currency must be EUR, the request currency.');
        $this->assertDatabaseCount('quotations', 0);
        $this->assertSame(0, $this->revision());
    }

    public function test_edit_is_validated_and_a_refused_edit_changes_nothing(): void
    {
        $id = $this->add()->json('data.quotations.0.id');
        $rowsBefore = $this->quotationRows();

        $validation = [
            'empty body' => [[], ['supplier_id', 'total_amount', 'currency']],
            'null amount' => [['total_amount' => null], ['total_amount']],
            'zero amount' => [['total_amount' => '0.00'], ['total_amount']],
            'negative amount' => [['total_amount' => '-1'], ['total_amount']],
            'JSON number amount' => [['total_amount' => 1.5], ['total_amount']],
            'null supplier' => [['supplier_id' => null], ['supplier_id']],
            'unknown supplier' => [['supplier_id' => 999999], ['supplier_id']],
            'unsupported currency' => [['currency' => 'JPY'], ['currency']],
        ];

        foreach ($validation as $case => [$body, $fields]) {
            $response = $this->actingAs($this->procurement)->patchJson($this->url($id), $body);
            $this->assertSame(422, $response->status(), $case);
            $this->assertSame('VALIDATION_FAILED', $response->json('code'), $case);
            $response->assertJsonValidationErrors($fields);
        }

        $this->assertApiError($this->actingAs($this->procurement)->patchJson($this->url($id), ['currency' => 'GBP', 'total_amount' => '1.00']), 422, 'CURRENCY_MISMATCH');

        $this->assertSame($rowsBefore, $this->quotationRows());
        $this->assertSame(1, $this->revision());
    }

    public function test_edit_may_resend_the_matching_currency(): void
    {
        $id = $this->add()->json('data.quotations.0.id');

        $this->actingAs($this->procurement)->patchJson($this->url($id), ['currency' => 'EUR', 'total_amount' => '10'])
            ->assertOk()
            ->assertJsonPath('data.quotations.0.total_amount', '10.00')
            ->assertJsonPath('data.quotation_revision', 2);
    }

    // --- Stale route binding ------------------------------------------------------------------

    /**
     * Route binding loads the quotation before the action locks the request. Simulate a concurrent
     * delete that commits in that gap: the row disappears right after binding has read it.
     */
    private function deleteQuotationRightAfterBinding(Quotation $quotation): void
    {
        $done = false;
        Quotation::retrieved(function (Quotation $retrieved) use ($quotation, &$done) {
            if (! $done && $retrieved->id === $quotation->id) {
                $done = true;
                DB::table('quotations')->where('id', $quotation->id)->delete();
            }
        });
    }

    public function test_an_edit_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing(): void
    {
        $gone = $this->quotationOn($this->request, $this->supplierA);
        $kept = $this->quotationOn($this->request, $this->supplier('Supplier B'));
        $updatedAt = $this->request->fresh()->updated_at;
        $this->travel(5)->seconds();

        $this->deleteQuotationRightAfterBinding($gone);
        $this->assertApiError($this->actingAs($this->procurement)->patchJson($this->url($gone), ['total_amount' => '1.00']), 404, 'NOT_FOUND');

        $this->assertDatabaseMissing('quotations', ['id' => $gone->id]);
        $this->assertSame([$kept->id], DB::table('quotations')->pluck('id')->all(), 'no row resurrected or added');
        $this->assertSame('3100.00', $kept->fresh()->total_amount);
        $this->assertSame(0, $this->revision());
        $this->assertEquals($updatedAt, $this->request->fresh()->updated_at);
    }

    public function test_a_delete_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing(): void
    {
        $gone = $this->quotationOn($this->request, $this->supplierA);
        $updatedAt = $this->request->fresh()->updated_at;
        $this->travel(5)->seconds();

        $this->deleteQuotationRightAfterBinding($gone);
        $this->assertApiError($this->actingAs($this->procurement)->deleteJson($this->url($gone)), 404, 'NOT_FOUND');

        $this->assertDatabaseCount('quotations', 0);
        $this->assertSame(0, $this->revision());
        $this->assertEquals($updatedAt, $this->request->fresh()->updated_at);
    }

    // --- Atomicity ----------------------------------------------------------------------------

    public function test_a_failure_after_the_quotation_write_rolls_back_quotation_and_revision(): void
    {
        $id = $this->add()->json('data.quotations.0.id');
        $rowsBefore = $this->quotationRows();

        // The quotation is written first; make the revision update that follows it fail.
        PurchaseRequest::updating(fn () => throw new \RuntimeException('simulated failure'));

        $this->add(['total_amount' => '1.00'])->assertStatus(500);
        $this->actingAs($this->procurement)->patchJson($this->url($id), ['total_amount' => '1.00'])->assertStatus(500);
        $this->actingAs($this->procurement)->deleteJson($this->url($id))->assertStatus(500);

        $this->assertSame($rowsBefore, $this->quotationRows());
        $this->assertSame(1, $this->revision());
    }

    // --- Staff reads --------------------------------------------------------------------------

    public function test_procurement_and_managers_see_quotations_in_request_details(): void
    {
        $this->add();
        $this->add(['supplier_id' => $this->supplier('Supplier B')->id, 'total_amount' => '2950.00']);

        $expected = [['Supplier A', '3100.00'], ['Supplier B', '2950.00']];

        foreach ([$this->procurement, $this->manager()] as $staff) {
            $data = $this->actingAs($staff)->getJson("/api/requests/{$this->request->id}")->assertOk()->json('data');

            $this->assertSame(2, $data['quotation_revision']);
            $this->assertSame($expected, array_map(fn ($q) => [$q['supplier_name'], $q['total_amount']], $data['quotations']));
        }

        // Only Procurement is offered quotation actions; a Manager has none on a SUBMITTED request.
        $this->actingAs($this->manager())->getJson("/api/requests/{$this->request->id}")->assertJsonPath('data.allowed_actions', []);
    }

    public function test_procurement_is_offered_no_quotation_actions_once_the_request_is_forwarded(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);

        // Only the Manager can still be changed.
        $this->actingAs($this->procurement)->getJson("/api/requests/{$request->id}")->assertJsonPath('data.allowed_actions', ['assign_manager']);
    }
}
