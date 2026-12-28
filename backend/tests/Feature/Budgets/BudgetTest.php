<?php

namespace Tests\Feature\Budgets;

use App\Models\Budget;
use App\Models\BudgetChange;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = [
        'id', 'department', 'year', 'currency', 'amount', 'reserved_amount', 'approved_amount', 'available_amount', 'created_at', 'updated_at',
    ];

    private User $finance;

    private Department $operations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->finance = $this->finance();
        $this->operations = Department::factory()->create(['name' => 'Operations']);
    }

    private function add(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->finance)->postJson('/api/budgets', [
            'department_id' => $this->operations->id, 'year' => 2027, 'currency' => 'EUR', 'amount' => '50000.00', 'reason' => 'Plan 2027',
            ...$overrides,
        ]);
    }

    private function change(Budget $budget, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->finance)->patchJson("/api/budgets/{$budget->id}", [
            'amount' => '60000.00', 'expected_amount' => '50000.00', 'reason' => 'More work', ...$overrides,
        ]);
    }

    /** A budget of 50000.00 with 37500.00 in use, as forwards and approvals leave it. */
    private function budgetInUse(): Budget
    {
        return Budget::factory()->for($this->operations)->create(['reserved_amount' => '7500.00', 'approved_amount' => '30000.00']);
    }

    /** Both tables as stored, for "nothing written" assertions. */
    private function stored(): array
    {
        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), ['budgets', 'budget_changes']);
    }

    private function assertRefused(callable $call, string $field, ?string $message = null): void
    {
        $before = $this->stored();
        $response = $this->assertApiError($call(), 422, 'VALIDATION_FAILED')->assertJsonValidationErrors($field);

        if ($message !== null) {
            $this->assertSame([$field => [$message]], $response->json('errors'));
        }
        $this->assertSame($before, $this->stored(), 'Nothing written');
    }

    // --- Departments ----------------------------------------------------------------------------

    public function test_departments_are_listed_by_name(): void
    {
        $it = Department::factory()->create(['name' => 'IT']);

        $this->actingAs($this->finance)->getJson('/api/departments')->assertOk()
            ->assertExactJson(['data' => [['id' => $it->id, 'name' => 'IT'], ['id' => $this->operations->id, 'name' => 'Operations']]]);
    }

    // --- Create ---------------------------------------------------------------------------------

    public function test_creating_a_budget_returns_it_with_its_first_change(): void
    {
        $response = $this->add()->assertCreated();
        $id = $response->json('data.id');

        $response->assertHeader('Location', url("/api/budgets/$id"));
        $this->assertSame([...self::KEYS, 'changes'], array_keys($response->json('data')));
        $response->assertExactJson(['data' => [
            'id' => $id,
            'department' => ['id' => $this->operations->id, 'name' => 'Operations'],
            'year' => 2027,
            'currency' => 'EUR',
            'amount' => '50000.00',
            'reserved_amount' => '0.00',
            'approved_amount' => '0.00',
            'available_amount' => '50000.00',
            'created_at' => '2026-12-28T10:00:00Z',
            'updated_at' => '2026-12-28T10:00:00Z',
            'changes' => [[
                'previous_amount' => null,
                'new_amount' => '50000.00',
                'reason' => 'Plan 2027',
                'changed_by' => ['id' => $this->finance->id, 'name' => $this->finance->name],
                'occurred_at' => '2026-12-28T10:00:00Z',
            ]],
        ]]);
        $this->actingAs($this->finance)->getJson("/api/budgets/$id")->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('budget_changes', 1);
    }

    public function test_amounts_are_stored_with_two_decimals(): void
    {
        foreach (['EUR' => ['50000', '50000.00'], 'USD' => ['7.5', '7.50'], 'GBP' => ['9999999999.99', '9999999999.99']] as $currency => [$sent, $stored]) {
            $this->add(['currency' => $currency, 'amount' => $sent])->assertCreated()
                ->assertJsonPath('data.amount', $stored)
                ->assertJsonPath('data.available_amount', $stored)
                ->assertJsonPath('data.changes.0.new_amount', $stored);
        }
    }

    public function test_a_second_budget_for_the_same_department_year_and_currency_is_a_conflict(): void
    {
        $id = $this->add()->json('data.id');
        $before = $this->stored();

        $response = $this->assertApiError($this->add(['amount' => '1.00']), 409, 'BUDGET_EXISTS');

        $this->assertSame(['budget_id' => $id], $response->json('details'));
        $this->assertSame($before, $this->stored(), 'Nothing written');

        // Any other department, year or currency is another budget.
        $this->add(['department_id' => Department::factory()->create()->id])->assertCreated();
        $this->add(['year' => 2026])->assertCreated();
        $this->add(['currency' => 'USD'])->assertCreated();
    }

    public function test_invalid_input_is_refused_and_stores_nothing(): void
    {
        $invalid = [
            'department_id' => [null, 'abc', 999999, [1]],
            'year' => [null, 'abc', '27', 2025, 2028, [2027]],
            'currency' => [null, 'CHF', 'eur', ['EUR']],
            'reason' => [null, '', "  \n ", str_repeat('a', 2001), ['x']],
        ];

        foreach ($invalid as $field => $values) {
            foreach ($values as $value) {
                $this->assertRefused(fn () => $this->add([$field => $value]), $field);
            }
        }

        $this->assertRefused(fn () => $this->add(['department_id' => null]), 'department_id', 'The department field is required.');
        $this->add(['reason' => str_repeat('ä', 2000)])->assertCreated();
    }

    /** @return array<int, mixed> */
    private function invalidAmounts(): array
    {
        return [null, '', 50000, 50000.5, '0', '0.00', '-1.00', '1.005', '10000000000.00', '1e3', '1,000.00', '50.000,00', 'abc', ['1.00']];
    }

    public function test_an_amount_must_be_a_positive_decimal_string(): void
    {
        foreach ($this->invalidAmounts() as $amount) {
            $this->assertRefused(fn () => $this->add(['amount' => $amount]), 'amount');
        }

        $budget = Budget::factory()->create();
        foreach (['amount', 'expected_amount'] as $field) {
            foreach ($this->invalidAmounts() as $amount) {
                $this->assertRefused(fn () => $this->change($budget, [$field => $amount]), $field);
            }
        }

        $this->assertRefused(fn () => $this->add(['amount' => 50000]), 'amount', 'The amount must be a decimal string, for example "2950.00".');
        $this->assertRefused(fn () => $this->add(['amount' => '0']), 'amount', 'The amount must be greater than zero.');
        $this->assertRefused(fn () => $this->change($budget, ['expected_amount' => '1.005']), 'expected_amount', 'The expected amount must be a positive decimal with at most 2 decimal places.');
    }

    public function test_the_year_is_the_current_or_next_one_in_utc(): void
    {
        $message = 'The year must be the current or the next calendar year (UTC).';

        // Already 2027 in Berlin, still 2026 in UTC.
        $this->travelTo('2026-12-31T23:59:59Z');
        $this->assertRefused(fn () => $this->add(['year' => 2025]), 'year', $message);
        $this->assertRefused(fn () => $this->add(['year' => 2028]), 'year', $message);
        $this->add(['year' => 2026, 'currency' => 'USD'])->assertCreated();
        $this->add(['year' => 2027, 'currency' => 'USD'])->assertCreated();

        $this->travelTo('2027-01-01T00:00:00Z');
        $this->assertRefused(fn () => $this->add(['year' => 2026]), 'year', $message);
        $this->add(['year' => 2027])->assertCreated();
        $this->add(['year' => 2028])->assertCreated();
    }

    // --- Change the amount ----------------------------------------------------------------------

    public function test_every_change_is_recorded_once_oldest_first(): void
    {
        $budget = Budget::query()->findOrFail($this->add()->json('data.id'));

        $this->travel(1)->hours();
        $this->change($budget, ['amount' => '60000.5'])->assertOk()
            ->assertJsonPath('data.amount', '60000.50')
            ->assertJsonPath('data.updated_at', '2026-12-28T11:00:00Z');

        $other = $this->finance();
        $this->travel(1)->hours();
        $response = $this->actingAs($other)->patchJson("/api/budgets/{$budget->id}", [
            'amount' => '40000', 'expected_amount' => '60000.50', 'reason' => 'Cut',
        ])->assertOk();

        $this->assertSame([
            [null, '50000.00', 'Plan 2027', $this->finance->id, '2026-12-28T10:00:00Z'],
            ['50000.00', '60000.50', 'More work', $this->finance->id, '2026-12-28T11:00:00Z'],
            ['60000.50', '40000.00', 'Cut', $other->id, '2026-12-28T12:00:00Z'],
        ], array_map(
            fn (array $change) => [$change['previous_amount'], $change['new_amount'], $change['reason'], $change['changed_by']['id'], $change['occurred_at']],
            $response->json('data.changes'),
        ));
        $this->assertDatabaseCount('budget_changes', 3);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_the_expected_amount_is_compared_by_value(): void
    {
        foreach (['50000', '50000.0', '50000.00', '050000'] as $expected) {
            $this->change(Budget::factory()->create(), ['expected_amount' => $expected])->assertOk()->assertJsonPath('data.amount', '60000.00');
        }
    }

    public function test_a_stale_expected_amount_is_a_conflict(): void
    {
        $budget = $this->budgetInUse();
        $before = $this->stored();

        // It wins over "below use" and over "no change".
        foreach (['60000.00', '1.00', '50000.00'] as $amount) {
            $response = $this->assertApiError($this->change($budget, ['amount' => $amount, 'expected_amount' => '50000.01']), 409, 'BUDGET_CHANGED');
            $this->assertSame(['current_amount' => '50000.00'], $response->json('details'));
        }

        $this->assertSame($before, $this->stored(), 'Nothing written');
    }

    public function test_the_amount_can_go_down_to_what_is_in_use_and_no_further(): void
    {
        $budget = $this->budgetInUse();

        foreach (['37499.99', '9.00'] as $amount) {
            $this->assertRefused(fn () => $this->change($budget, ['amount' => $amount]), 'amount', 'The amount cannot be below EUR 37500.00, which is already reserved or approved.');
        }

        $this->change($budget, ['amount' => '37500'])->assertOk()
            ->assertJsonPath('data.amount', '37500.00')
            ->assertJsonPath('data.available_amount', '0.00');
    }

    public function test_the_current_amount_is_not_a_change(): void
    {
        $budget = Budget::factory()->create();

        foreach (['50000.00', '50000'] as $amount) {
            $this->assertRefused(fn () => $this->change($budget, ['amount' => $amount]), 'amount', 'The amount is already EUR 50000.00.');
        }
    }

    public function test_a_change_needs_every_field(): void
    {
        $budget = Budget::factory()->create();

        $this->assertApiError($this->actingAs($this->finance)->patchJson("/api/budgets/{$budget->id}", []), 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['amount', 'expected_amount', 'reason']);
        foreach (['', '   ', str_repeat('a', 2001)] as $reason) {
            $this->assertRefused(fn () => $this->change($budget, ['reason' => $reason]), 'reason');
        }
    }

    public function test_only_the_amount_changes_and_a_past_year_may_still_be_changed(): void
    {
        $budget = Budget::factory()->for($this->operations)->create(['budget_year' => 2024]);

        $this->change($budget, ['department_id' => Department::factory()->create()->id, 'year' => 2027, 'currency' => 'USD', 'reserved_amount' => '1.00'])
            ->assertOk()
            ->assertJsonPath('data.amount', '60000.00')
            ->assertJsonPath('data.department.id', $this->operations->id)
            ->assertJsonPath('data.year', 2024)
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.reserved_amount', '0.00');
    }

    // --- Atomicity ------------------------------------------------------------------------------

    public function test_an_amount_is_never_stored_without_its_change_entry(): void
    {
        $budget = Budget::factory()->create();
        $before = $this->stored();

        // The budget row is written first; make the entry that follows it fail.
        BudgetChange::creating(fn () => throw new RuntimeException('simulated failure'));

        $this->add()->assertStatus(500);
        $this->change($budget)->assertStatus(500);

        $this->assertSame($before, $this->stored(), 'Nothing written');
    }

    // --- Read -----------------------------------------------------------------------------------

    public function test_available_is_what_is_neither_reserved_nor_approved_to_the_cent(): void
    {
        $cases = [
            ['50000.00', '7500.00', '30000.00', '12500.00'],
            ['0.30', '0.10', '0.10', '0.10'],
            ['9999999999.99', '0.01', '9999999999.97', '0.01'],
            ['100.00', '40.00', '60.00', '0.00'],
        ];

        foreach ($cases as [$amount, $reserved, $approved, $available]) {
            $budget = Budget::factory()->create(['amount' => $amount, 'reserved_amount' => $reserved, 'approved_amount' => $approved]);
            $data = $this->actingAs($this->finance)->getJson("/api/budgets/{$budget->id}")->assertOk()->json('data');

            $this->assertSame([$amount, $reserved, $approved, $available], [$data['amount'], $data['reserved_amount'], $data['approved_amount'], $data['available_amount']]);
        }
    }

    public function test_the_list_is_ordered_by_year_department_and_currency(): void
    {
        $it = Department::factory()->create(['name' => 'IT']);
        $expected = [[2027, 'IT', 'EUR'], [2027, 'Operations', 'EUR'], [2027, 'Operations', 'USD'], [2026, 'IT', 'GBP'], [2026, 'Operations', 'EUR']];
        foreach (array_reverse($expected) as [$year, $department, $currency]) {
            Budget::factory()->for($department === 'IT' ? $it : $this->operations)->create(['budget_year' => $year, 'currency' => $currency]);
        }
        $rows = fn (string $query) => array_map(
            fn (array $row) => [$row['year'], $row['department']['name'], $row['currency']],
            $this->actingAs($this->finance)->getJson("/api/budgets$query")->assertOk()->json('data'),
        );

        $this->assertSame($expected, $rows(''));
        $this->assertSame(array_slice($expected, 3), $rows('?year=2026'));
        $this->assertSame([], $rows('?year=2019'));
        $this->assertSame(self::KEYS, array_keys($this->getJson('/api/budgets')->json('data.0')), 'No changes in the list');
    }

    public function test_the_list_is_paginated_and_its_links_keep_the_year(): void
    {
        foreach (range(1, 26) as $n) {
            Budget::factory()->create(['budget_year' => 2027]);
        }
        Budget::factory()->create(['budget_year' => 2026]);

        $first = $this->actingAs($this->finance)->getJson('/api/budgets?year=2027')->assertOk()
            ->assertJsonCount(25, 'data')->assertJsonPath('meta.total', 26)->assertJsonPath('meta.last_page', 2);
        $this->assertStringContainsString('year=2027', $first->json('links.next'));
        $this->getJson($first->json('links.next'))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_list_query_is_validated(): void
    {
        foreach (['year=27' => 'year', 'year=abcd' => 'year', 'year=' => 'year', 'year[]=2027' => 'year', 'page=0' => 'page', 'page=x' => 'page', 'page=999999999999999999' => 'page'] as $query => $field) {
            $this->assertApiError($this->actingAs($this->finance)->getJson("/api/budgets?$query"), 422, 'VALIDATION_FAILED')->assertJsonValidationErrors($field);
        }
    }

    public function test_an_unknown_or_malformed_id_is_404_and_there_is_no_delete(): void
    {
        $budget = Budget::factory()->create();

        foreach (['999999', "{$budget->id}abc", 'abc'] as $id) {
            $this->assertApiError($this->actingAs($this->finance)->getJson("/api/budgets/$id"), 404, 'NOT_FOUND');
            // Before the input is considered.
            $this->assertApiError($this->actingAs($this->finance)->patchJson("/api/budgets/$id", []), 404, 'NOT_FOUND');
        }

        $this->assertApiError($this->actingAs($this->finance)->deleteJson("/api/budgets/{$budget->id}"), 405, 'METHOD_NOT_ALLOWED');
        $this->assertDatabaseCount('budgets', 1);
    }

    public function test_recorded_changes_are_immutable(): void
    {
        $this->add();
        $change = BudgetChange::query()->sole();

        foreach ([fn () => $change->forceFill(['reason' => 'Other'])->save(), fn () => $change->delete()] as $write) {
            try {
                $write();
                $this->fail('The change was altered.');
            } catch (LogicException $e) {
                $this->assertSame('Budget changes are immutable.', $e->getMessage());
            }
        }
        $this->assertDatabaseHas('budget_changes', ['id' => $change->id, 'reason' => 'Plan 2027']);
    }
}
