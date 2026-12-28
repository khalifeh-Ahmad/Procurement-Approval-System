<?php

namespace Tests\Feature\Budgets;

use App\Enums\RequestStatus;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What MySQL itself refuses about budgets, whatever the code does: 3819 is a CHECK, 1452 a missing
 * foreign key target, 1451 a row still referenced, 1062 a duplicate, 1048 a NULL, 1265 an unknown ENUM value.
 */
class BudgetBackstopTest extends TestCase
{
    use RefreshDatabase;

    private Budget $budget;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->budget = Budget::factory()->create(['reserved_amount' => '7500.00', 'approved_amount' => '30000.00']);
        $this->finance = $this->finance();
    }

    private function assertRefused(int $error, callable $write, string $case = ''): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertSame($error, $e->errorInfo[1], $case);

            return;
        }

        $this->fail("The database accepted the row: $case");
    }

    private function writeBudget(array $columns): void
    {
        DB::table('budgets')->where('id', $this->budget->id)->update($columns);
    }

    private function insertChange(array $columns = []): void
    {
        DB::table('budget_changes')->insert([
            'budget_id' => $this->budget->id, 'actor_id' => $this->finance->id, 'previous_amount' => null,
            'new_amount' => '50000.00', 'reason' => 'Plan', 'occurred_at' => now(), ...$columns,
        ]);
    }

    public function test_budget_amounts(): void
    {
        $refused = [
            'over-reserved' => ['reserved_amount' => '20000.01'],
            'over-approved' => ['approved_amount' => '42500.01'],
            'cut below use' => ['amount' => '37499.99'],
            'negative reserved' => ['reserved_amount' => '-0.01'],
            'negative approved' => ['approved_amount' => '-0.01'],
            'zero amount' => ['amount' => '0.00', 'reserved_amount' => '0.00', 'approved_amount' => '0.00'],
            'negative amount' => ['amount' => '-1.00', 'reserved_amount' => '0.00', 'approved_amount' => '0.00'],
        ];
        foreach ($refused as $case => $columns) {
            $this->assertRefused(3819, fn () => $this->writeBudget($columns), $case);
        }

        $this->writeBudget(['amount' => '37500.00']); // exactly what is in use
        $this->assertSame('0.00', $this->budget->refresh()->availableAmount());
    }

    public function test_one_budget_per_department_year_and_currency(): void
    {
        $this->assertRefused(1062, fn () => Budget::factory()->create([
            'department_id' => $this->budget->department_id, 'budget_year' => $this->budget->budget_year, 'currency' => 'EUR',
        ]));
    }

    public function test_a_change_has_a_reason_and_really_changes_the_amount(): void
    {
        foreach (['', '   ', "\n\t"] as $reason) {
            $this->assertRefused(3819, fn () => $this->insertChange(['reason' => $reason]), 'blank reason');
        }
        $this->assertRefused(1048, fn () => $this->insertChange(['reason' => null]), 'no reason');
        $this->assertRefused(3819, fn () => $this->insertChange(['previous_amount' => '50000.00']), 'same amount');

        $this->insertChange();
        $this->insertChange(['previous_amount' => '49999.99']);
        $this->assertDatabaseCount('budget_changes', 2);
    }

    public function test_foreign_keys(): void
    {
        $this->assertRefused(1452, fn () => $this->writeBudget(['department_id' => 999999]));
        $this->assertRefused(1452, fn () => $this->insertChange(['budget_id' => 999999]));
        $this->assertRefused(1452, fn () => $this->insertChange(['actor_id' => 999999]));

        $this->insertChange();
        $this->assertRefused(1451, fn () => DB::table('departments')->where('id', $this->budget->department_id)->delete(), 'department in use');
        $this->assertRefused(1451, fn () => DB::table('budgets')->where('id', $this->budget->id)->delete(), 'budget with changes');
        $this->assertRefused(1451, fn () => DB::table('users')->where('id', $this->finance->id)->delete(), 'actor');
    }

    private function writeRequest(PurchaseRequest $request, array $columns): void
    {
        DB::table('purchase_requests')->where('id', $request->id)->update($columns);
    }

    public function test_a_forwarded_request_uses_a_budget_of_its_own_department_and_currency_or_none(): void
    {
        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);
            $own = $this->budgetFor($request);
            $dollars = Budget::factory()->create(['department_id' => $request->department_id, 'currency' => 'USD']);

            $this->assertRefused(1452, fn () => $this->writeRequest($request, ['budget_id' => $this->budget->id]), "$status->value: another department");
            $this->assertRefused(1452, fn () => $this->writeRequest($request, ['budget_id' => $dollars->id]), "$status->value: another currency");
            $this->assertRefused(1452, fn () => $this->writeRequest($request, ['budget_id' => 999999]), "$status->value: unknown");

            $this->writeRequest($request, ['budget_id' => $own->id]);
            // Nor can either move away from the other, or NULL switch the foreign key off. (The request's currency
            // cannot change anyway: its quotations refer to it.)
            $this->assertRefused(1452, fn () => $this->writeRequest($request, ['department_id' => $this->budget->department_id]), "$status->value: request department");
            $this->assertRefused(3819, fn () => $this->writeRequest($request, ['department_id' => null]), "$status->value: no department");
            $this->assertRefused(3819, fn () => $this->writeRequest($request, ['currency' => null]), "$status->value: no currency");
            $this->assertRefused(1451, fn () => DB::table('budgets')->where('id', $own->id)->update(['currency' => 'GBP']), "$status->value: budget currency");
            $this->assertRefused(1451, fn () => DB::table('budgets')->where('id', $own->id)->delete(), "$status->value: budget in use");

            // Forwarded before budgets were used.
            $this->writeRequest($request, ['budget_id' => null]);
        }
    }

    public function test_a_draft_or_submitted_request_has_no_budget(): void
    {
        $submitted = $this->requestIn(RequestStatus::Submitted);
        $this->assertRefused(3819, fn () => $this->writeRequest($submitted, ['budget_id' => $this->budgetFor($submitted)->id]), 'SUBMITTED');

        $draft = $this->requestIn(RequestStatus::Draft);
        $this->assertRefused(3819, fn () => $this->writeRequest($draft, ['budget_id' => $this->budget->id]), 'DRAFT');
        $this->assertRefused(3819, fn () => $this->writeRequest($draft, ['budget_id' => $this->budget->id, 'department_id' => $this->budget->department_id]), 'DRAFT with a department');
    }

    public function test_finance_cannot_be_the_actor_of_a_request_audit_entry(): void
    {
        $request = $this->requestIn(RequestStatus::Submitted);

        $this->assertRefused(1265, fn () => DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => 'CREATED', 'to_status' => 'DRAFT',
            'actor_id' => $this->finance->id, 'actor_role' => 'FINANCE', 'occurred_at' => now(),
        ]));
    }
}
