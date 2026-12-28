<?php

namespace Tests\Feature\Budgets;

use App\Http\Resources\Staff\StaffRequestDetail;
use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\Department;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\ApprovalLevels\BuildsApprovals;
use Tests\TestCase;

/**
 * Forwarding reserves the selected amount in the budget of the department, year and currency, a rejection
 * releases it and the final approval keeps it as approved. Two requests competing for the same budget in two
 * sessions are tested elsewhere.
 */
class BudgetReservationTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    /** Operations, 2027, EUR 20000.00. */
    private Budget $budget;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 09:00:00');
        $this->createPeople();
        $this->owner->department->forceFill(['name' => 'Operations'])->save();
        $this->budget = $this->budgetOf(['amount' => '20000.00']);
    }

    private function budgetOf(array $columns): Budget
    {
        return Budget::factory()->create(['department_id' => $this->owner->department_id, 'budget_year' => 2027, ...$columns])->refresh();
    }

    private function row(?Budget $budget = null): array
    {
        return (array) DB::table('budgets')->find(($budget ?? $this->budget)->id);
    }

    /** The budget's figures, and that every budget agrees with its requests. */
    private function assertFigures(string $reserved, string $approved, string $available, ?Budget $budget = null): void
    {
        $budget = ($budget ?? $this->budget)->refresh();
        $this->assertSame([$reserved, $approved, $available], [$budget->reserved_amount, $budget->approved_amount, $budget->availableAmount()]);
        $this->assertBudgetsMatchTheirRequests();
    }

    /** Everything a forward could write. */
    private function everything(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            ['purchase_requests', 'quotations', 'audit_entries', 'budgets', 'budget_changes'],
        );
    }

    /** Runs $forward, which must be refused with this 422 on the selected quotation and store nothing. */
    private function assertRefused(callable $forward, string $code, string $summary, string $message): void
    {
        $before = $this->everything();
        $response = $this->assertApiError($forward(), 422, $code);

        $this->assertSame(['code' => $code, 'message' => $summary, 'errors' => ['selected_quotation_id' => [$message]]], $response->json());
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    private function assertExceeded(callable $forward, string $message): void
    {
        $this->assertRefused($forward, 'BUDGET_EXCEEDED', 'The selected quotation is more than the available budget.', $message);
    }

    private function assertNoBudget(callable $forward, string $message): void
    {
        $this->assertRefused($forward, 'NO_BUDGET', 'There is no budget for this request.', $message);
    }

    /** Runs $action and returns how often it locked a budget. */
    private function budgetLocks(callable $action): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        $locks = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, '`budgets`') && str_contains($sql, 'for update'));
        DB::disableQueryLog();

        return count($locks);
    }

    // --- Forwarding -----------------------------------------------------------------------------

    public function test_a_forward_reserves_the_selected_amount_and_exactly_the_available_amount_still_fits(): void
    {
        DB::table('budgets')->where('id', $this->budget->id)->update(['amount' => '12500.00']);

        $first = $this->oneLevel('8400.00');
        $this->assertSame($this->budget->id, $first->budget_id);
        $this->assertFigures('8400.00', '0.00', '4100.00');

        [$tooMuch, $oneCentMore, $oneCent] = [$this->quoted('9800.00'), $this->quoted('4100.01'), $this->quoted('0.01')];
        $this->assertExceeded(fn () => $this->forward($tooMuch, null), 'EUR 9800.00 is more than the EUR 4100.00 available to Operations in 2027.');
        $this->assertExceeded(fn () => $this->forward($oneCentMore, null), 'EUR 4100.01 is more than the EUR 4100.00 available to Operations in 2027.');

        $this->oneLevel('4100.00');
        $this->assertFigures('12500.00', '0.00', '0.00');
        $this->assertExceeded(fn () => $this->forward($oneCent, null), 'EUR 0.01 is more than the EUR 0.00 available to Operations in 2027.');
    }

    public function test_a_refused_forward_goes_through_once_another_request_is_rejected(): void
    {
        $first = $this->oneLevel('9000.00');
        $this->oneLevel('8000.00');
        $waiting = $this->quoted('9500.00');
        $this->assertExceeded(fn () => $this->forward($waiting, null), 'EUR 9500.00 is more than the EUR 3000.00 available to Operations in 2027.');

        $this->reject($this->alpha, $first, 1)->assertOk();
        $this->forward($waiting, null)->assertOk();

        $this->assertFigures('17500.00', '0.00', '2500.00');
    }

    public function test_only_a_budget_of_the_same_department_year_and_currency_counts(): void
    {
        $euros = $this->quoted('100.00');
        $dollars = $this->quoted('100.00', 'USD');
        DB::table('budgets')->delete();

        $this->assertNoBudget(fn () => $this->forward($euros, null), 'Operations has no EUR budget for 2027.');

        // Another year, currency or department each.
        $this->budgetOf(['budget_year' => 2026]);
        $this->budgetOf(['budget_year' => 2028]);
        $this->budgetOf(['currency' => 'GBP']);
        $this->budgetOf(['department_id' => Department::factory()->create()->id]);
        $this->assertNoBudget(fn () => $this->forward($euros, null), 'Operations has no EUR budget for 2027.');
        $this->assertNoBudget(fn () => $this->forward($dollars, null), 'Operations has no USD budget for 2027.');

        $own = $this->budgetOf(['currency' => 'USD']);
        $this->forward($dollars, null)->assertOk();
        $this->assertFigures('100.00', '0.00', '49900.00', $own);
        $this->assertSame(1, DB::table('budgets')->where('reserved_amount', '>', 0)->count(), 'No other budget was touched');
        $this->assertNoBudget(fn () => $this->forward($euros, null), 'Operations has no EUR budget for 2027.');
    }

    public function test_the_budget_is_that_of_the_request_not_of_where_its_owner_works_now(): void
    {
        $request = $this->quoted('100.00');
        $this->owner->forceFill(['department_id' => Department::factory()->create()->id])->save();

        $this->forward($request, null)->assertOk()->assertJsonPath('data.budget.department.name', 'Operations');

        $this->assertFigures('100.00', '0.00', '19900.00');
    }

    public function test_every_other_check_comes_before_the_budget(): void
    {
        $request = $this->quoted('20000.01');
        $before = $this->everything();
        $cases = [
            [['expected_quotation_revision' => 0], 409, 'QUOTATIONS_CHANGED', null],
            [['selected_quotation_id' => 999999], 422, 'VALIDATION_FAILED', 'selected_quotation_id'],
            [['assigned_manager_id' => $this->owner->id], 422, 'VALIDATION_FAILED', 'assigned_manager_id'],
            [['second_manager_id' => null], 422, 'VALIDATION_FAILED', 'second_manager_id'],
            [['second_manager_id' => $this->alpha->id], 422, 'VALIDATION_FAILED', 'second_manager_id'],
        ];

        foreach ([false, true] as $noBudget) {
            if ($noBudget) {
                DB::table('budgets')->delete();
                $before = $this->everything();
            }
            foreach ($cases as [$overrides, $status, $code, $field]) {
                $response = null;
                $locks = $this->budgetLocks(function () use ($request, $overrides, &$response) {
                    $response = $this->forward($request, $this->beta, $overrides);
                });
                $this->assertApiError($response, $status, $code);
                $this->assertSame($field === null ? null : [$field], $field === null ? $response->json('errors') : array_keys($response->json('errors')));
                $this->assertSame(0, $locks, 'The shared budget is not locked for a refusal that does not need it');
            }
            $this->assertSame($before, $this->everything());
        }

        // With nothing else wrong, the budget refuses.
        $this->assertNoBudget(fn () => $this->forward($request, $this->beta), 'Operations has no EUR budget for 2027.');
    }

    public function test_a_forward_refused_by_its_state_or_its_quotations_locks_no_budget(): void
    {
        $forwarded = $this->oneLevel('100.00');
        $decided = $this->oneLevel('100.00');
        $this->reject($this->alpha, $decided, 1)->assertOk();
        $empty = $this->quoted('100.00');
        $empty->quotations()->delete();
        $oneApproval = $this->quoted('100.00');
        $before = $this->everything();

        foreach ([
            [$forwarded, null, [], 409, 'ALREADY_FORWARDED'],
            [$decided, null, [], 409, 'REQUEST_FINAL'],
            [$empty, null, ['selected_quotation_id' => 1], 422, 'NO_QUOTATIONS'],
            [$oneApproval, $this->beta, [], 422, 'VALIDATION_FAILED'], // no second Manager needed
        ] as [$request, $second, $overrides, $status, $code]) {
            $locks = $this->budgetLocks(function () use ($request, $second, $overrides, $status, $code) {
                $this->assertApiError($this->forward($request, $second, $overrides), $status, $code);
            });
            $this->assertSame(0, $locks, $code);
        }
        $this->assertSame($before, $this->everything());
    }

    // --- Decisions ------------------------------------------------------------------------------

    public function test_a_first_approval_and_a_reassignment_leave_the_reservation_and_the_final_approval_makes_it_approved(): void
    {
        $request = $this->atLevel1('18400.55');
        $this->assertFigures('18400.55', '0.00', '1599.45');
        $reserved = $this->row();
        $this->travel(5)->minutes();

        $locks = $this->budgetLocks(function () use ($request) {
            $this->assign($request, 1, $this->gamma, $this->alpha)->assertOk();
            $this->approve($this->gamma, $request, 1)->assertOk()->assertJsonPath('data.budget.reserved_amount', '18400.55');
            $this->assign($request, 2, $this->alpha, $this->beta)->assertOk();
        });
        $this->assertSame(0, $locks);
        $this->assertSame($reserved, $this->row(), 'updated_at included');
        $this->assertBudgetsMatchTheirRequests();

        $this->approve($this->alpha, $request, 2)->assertOk();
        $this->assertFigures('0.00', '18400.55', '1599.45');
    }

    public function test_the_only_approval_makes_the_reservation_approved(): void
    {
        $approved = $this->oneLevel('2950.10');
        $this->oneLevel('100.05');

        $this->approve($this->alpha, $approved, 1)->assertOk();

        $this->assertFigures('100.05', '2950.10', '16949.85');
    }

    public function test_a_rejection_at_either_level_releases_the_whole_amount(): void
    {
        $kept = $this->oneLevel('1000.00');

        $this->reject($this->alpha, $this->oneLevel('2950.00'), 1)->assertOk();
        $this->assertFigures('1000.00', '0.00', '19000.00');

        $this->reject($this->alpha, $this->atLevel1('18400.55'), 1)->assertOk();
        $this->assertFigures('1000.00', '0.00', '19000.00');

        $this->reject($this->beta, $this->atLevel2('18400.55'), 2)->assertOk();
        $this->assertFigures('1000.00', '0.00', '19000.00');

        $this->reject($this->alpha, $kept, 1)->assertOk();
        $this->assertFigures('0.00', '0.00', '20000.00');
    }

    public function test_a_refused_decision_changes_no_budget(): void
    {
        $request = $this->atLevel2('18400.55');
        $before = $this->everything();

        $this->assertApiError($this->approve($this->alpha, $request, 1), 409, 'APPROVAL_LEVEL_CHANGED');
        $this->assertApiError($this->reject($this->alpha, $request, 2), 403, 'NOT_ASSIGNED_MANAGER');
        $this->assertSame($before, $this->everything());

        $this->approve($this->beta, $request, 2)->assertOk();
        $before = $this->everything();
        $this->assertApiError($this->reject($this->beta, $request, 2), 409, 'ALREADY_DECIDED');
        $this->assertSame($before, $this->everything());
        $this->assertFigures('0.00', '18400.55', '1599.45');
    }

    public function test_a_request_forwarded_before_budgets_were_used_is_decided_without_one(): void
    {
        $before = $this->row();

        foreach (['approve' => 'APPROVED', 'reject' => 'REJECTED'] as $decision => $status) {
            $request = $this->legacy($this->alpha); // 250000.00, more than the budget
            $shown = $this->detail($this->procurement, $request);
            $this->assertSame([null, null], [$shown['budget'], $shown['history'][0]['forwarding_snapshot']['budget']]);
            $this->assertSame([null], array_column($shown['quotations'], 'fits_budget_if_selected'));

            $this->assertSame(0, $this->budgetLocks(fn () => $this->{$decision}($this->alpha, $request, 1)
                ->assertOk()->assertJsonPath('data.status', $status)->assertJsonPath('data.budget', null)));
        }

        $this->assertSame($before, $this->row());
        $this->assertFigures('0.00', '0.00', '20000.00');
    }

    // --- The year -------------------------------------------------------------------------------

    public function test_a_request_forwarded_in_december_stays_in_that_years_budget(): void
    {
        $next = $this->budgetOf(['budget_year' => 2028, 'amount' => '20000.00']);
        $this->travelTo('2027-12-31 23:59:59');
        $approved = $this->oneLevel('5000.00');
        $rejected = $this->oneLevel('3000.00');

        $this->travelTo('2028-01-04 09:00:00');
        $this->approve($this->alpha, $approved, 1)->assertOk()->assertJsonPath('data.budget.year', 2027);
        $this->reject($this->alpha, $rejected, 1)->assertOk()->assertJsonPath('data.budget.year', 2027);
        $this->assertFigures('0.00', '5000.00', '15000.00');
        $this->assertFigures('0.00', '0.00', '20000.00', $next);

        $this->oneLevel('700.00');
        $this->assertFigures('0.00', '5000.00', '15000.00');
        $this->assertFigures('700.00', '0.00', '19300.00', $next);
    }

    public function test_the_year_is_the_utc_one_whatever_the_clocks_time_zone(): void
    {
        $next = $this->budgetOf(['budget_year' => 2028, 'amount' => '20000.00']);
        $request = $this->quoted('100.00');
        $this->assertSame('UTC', date_default_timezone_get());

        try {
            date_default_timezone_set('Europe/Berlin');
            $this->travelTo(CarbonImmutable::parse('2028-01-01 00:30', 'Europe/Berlin')); // 23:30 UTC the day before
            $this->assertSame(2028, now()->year);

            $this->assertSame(2027, $this->detail($this->procurement, $request)['budget']['year']);
            $this->forward($request, null)->assertOk()->assertJsonPath('data.budget.year', 2027);
        } finally {
            date_default_timezone_set('UTC');
        }

        $this->assertFigures('100.00', '0.00', '19900.00');
        $this->assertFigures('0.00', '0.00', '20000.00', $next);
    }

    // --- Finance --------------------------------------------------------------------------------

    public function test_finance_cannot_go_below_what_real_requests_use_and_a_raise_lets_more_through(): void
    {
        $this->approve($this->alpha, $this->oneLevel('3000.00'), 1)->assertOk();
        $this->oneLevel('4000.50');
        $finance = $this->finance();
        $change = fn (string $amount, string $expected): TestResponse => $this->actingAs($finance)
            ->patchJson("/api/budgets/{$this->budget->id}", ['amount' => $amount, 'expected_amount' => $expected, 'reason' => 'Plan']);

        $before = $this->everything();
        $this->assertApiError($change('7000.49', '20000.00'), 422, 'VALIDATION_FAILED')
            ->assertJsonPath('errors.amount', ['The amount cannot be below EUR 7000.50, which is already reserved or approved.']);
        $this->assertSame($before, $this->everything());

        $change('7000.50', '20000.00')->assertOk()
            ->assertJsonPath('data.reserved_amount', '4000.50')->assertJsonPath('data.approved_amount', '3000.00')->assertJsonPath('data.available_amount', '0.00');

        $waiting = $this->quoted('500.00');
        $this->assertExceeded(fn () => $this->forward($waiting, null), 'EUR 500.00 is more than the EUR 0.00 available to Operations in 2027.');
        $change('7500.50', '7000.50')->assertOk();
        $this->forward($waiting, null)->assertOk();
        $this->assertFigures('4500.50', '3000.00', '0.00');
    }

    // --- Atomicity ------------------------------------------------------------------------------

    public function test_a_failing_audit_write_rolls_the_budget_back_with_the_transition(): void
    {
        $submitted = $this->quoted('100.00');
        $pending = $this->oneLevel('200.00');
        $before = $this->everything();
        AuditEntry::creating(fn () => throw new RuntimeException('simulated audit failure'));

        $this->forward($submitted, null)->assertStatus(500);
        $this->assertSame($before, $this->everything(), 'forward');
        $this->reject($this->alpha, $pending, 1)->assertStatus(500);
        $this->assertSame($before, $this->everything(), 'reject');
        $this->approve($this->alpha, $pending, 1)->assertStatus(500);
        $this->assertSame($before, $this->everything(), 'approve');

        $this->assertFigures('200.00', '0.00', '19800.00');
    }

    // --- Responses ------------------------------------------------------------------------------

    /** @return array<string, mixed> `budget` in a staff detail */
    private function shown(string $reserved, string $approved, string $available): array
    {
        return [
            'id' => $this->budget->id,
            'department' => ['id' => $this->owner->department_id, 'name' => 'Operations'],
            'year' => 2027,
            'currency' => 'EUR',
            'amount' => '20000.00',
            'reserved_amount' => $reserved,
            'approved_amount' => $approved,
            'available_amount' => $available,
        ];
    }

    /** @return list<?bool> */
    private function fits(array $detail): array
    {
        return array_column($detail['quotations'], 'fits_budget_if_selected');
    }

    public function test_a_submitted_request_shows_the_budget_forwarding_would_use_and_which_quotations_fit(): void
    {
        $this->oneLevel('1000.00');
        $request = $this->quoted('19000.00');
        $this->quotationOn($request, $this->supplier(), '19000.01');

        foreach ([$this->procurement, $this->alpha] as $staff) {
            $detail = $this->detail($staff, $request);
            $this->assertSame($this->shown('1000.00', '0.00', '19000.00'), $detail['budget']);
            $this->assertSame([true, false], $this->fits($detail));
        }

        // Another request takes some of it: the next read shows that.
        $this->oneLevel('0.01');
        $detail = $this->detail($this->procurement, $request);
        $this->assertSame($this->shown('1000.01', '0.00', '18999.99'), $detail['budget']);
        $this->assertSame([false, false], $this->fits($detail));

        DB::table('purchase_requests')->update(['budget_id' => null]);
        DB::table('budgets')->delete();
        $detail = $this->detail($this->procurement, $request);
        $this->assertNull($detail['budget']);
        $this->assertSame([false, false], $this->fits($detail));
    }

    public function test_every_action_returns_the_budget_as_it_left_it(): void
    {
        $request = $this->quoted('12000.00');

        $forwarded = $this->forward($request, $this->beta)->assertOk()->json('data');
        $this->assertSame($this->shown('12000.00', '0.00', '8000.00'), $forwarded['budget']);
        $this->assertSame([null], $this->fits($forwarded));
        $this->assertSame(
            ['id' => $this->budget->id, 'department' => ['id' => $this->owner->department_id, 'name' => 'Operations'], 'year' => 2027],
            collect($forwarded['history'])->firstWhere('event', 'FORWARDED')['forwarding_snapshot']['budget'],
        );

        $this->assertSame($forwarded['budget'], $this->assign($request, 2, $this->gamma, $this->beta)->assertOk()->json('data.budget'));
        $this->assertSame($forwarded['budget'], $this->approve($this->alpha, $request, 1)->assertOk()->json('data.budget'));
        $approved = $this->approve($this->gamma, $request, 2)->assertOk()->json('data');
        $this->assertSame($this->shown('0.00', '12000.00', '8000.00'), $approved['budget']);
        $this->assertSame([null], $this->fits($approved));

        $rejected = $this->reject($this->alpha, $this->oneLevel('500.00'), 1)->assertOk()->json('data');
        $this->assertSame($this->shown('0.00', '12000.00', '8000.00'), $rejected['budget']);

        // After the decision it still shows the budget it used, as that is now.
        $this->oneLevel('8000.00');
        $this->assertSame($this->shown('8000.00', '12000.00', '0.00'), $this->detail($this->procurement, $request)['budget']);
        $this->assertBudgetsMatchTheirRequests();
    }

    public function test_an_action_ignores_a_budget_the_model_had_already_loaded(): void
    {
        $request = $this->oneLevel('500.00');
        $request->load('budget');
        $this->oneLevel('250.00');

        $shown = StaffRequestDetail::for($request)->toArray(request());

        $this->assertSame('750.00', $shown['budget']['reserved_amount']);
    }

    public function test_list_rows_name_no_budget(): void
    {
        $this->quoted('100.00');
        $this->oneLevel('200.00');

        foreach ([$this->procurement, $this->alpha] as $staff) {
            $rows = $this->actingAs($staff)->getJson('/api/requests')->assertOk();
            $this->assertCount(2, $rows->json('data'));
            $this->assertStringNotContainsString('budget', $rows->getContent());
        }
    }
}
