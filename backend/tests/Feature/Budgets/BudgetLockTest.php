<?php

namespace Tests\Feature\Budgets;

use App\Actions\ChangeBudgetAmount;
use App\Actions\CreateBudget;
use App\Exceptions\BudgetConflict;
use App\Models\Budget;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two real MySQL sessions, as in DecisionLockTest: the data is committed, a second connection holds or
 * writes the budget, and the action runs on the default connection. Not truly in parallel (PHPUnit is
 * single-threaded): the other session commits, or keeps its lock, at the moment that matters.
 */
class BudgetLockTest extends TestCase
{
    use DatabaseTruncation;

    private ConnectionInterface $other;

    private int $lockWaitTimeout;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.other_session' => config('database.connections.'.config('database.default'))]);
        $this->other = DB::connection('other_session');
        $this->lockWaitTimeout = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');

        $this->finance = $this->finance();
    }

    protected function tearDown(): void
    {
        if ($this->other->transactionLevel() > 0) {
            $this->other->rollBack();
        }
        DB::purge('other_session');
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.$this->lockWaitTimeout);

        // Leave committed rows behind for no one: later RefreshDatabase tests assume empty tables.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private function change(Budget $budget): Budget
    {
        return app(ChangeBudgetAmount::class)->handle($budget, $this->finance, ['amount' => '40000.00', 'expected_amount' => '50000.00', 'reason' => 'Cut']);
    }

    private function create(Department $department): Budget
    {
        return app(CreateBudget::class)->handle($this->finance, [
            'department_id' => $department->id, 'year' => 2027, 'currency' => 'EUR', 'amount' => '50000.00', 'reason' => 'Plan',
        ]);
    }

    private function insertFromTheOtherSession(Department $department): int
    {
        return $this->other->table('budgets')->insertGetId([
            'department_id' => $department->id, 'budget_year' => 2027, 'currency' => 'EUR', 'amount' => '1.00',
        ]);
    }

    /** Runs $write when this session is about to execute the first statement containing every given part. */
    private function justBefore(array $parts, callable $write): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$done, $parts, $write) {
            if (! $done && array_filter($parts, fn (string $part) => ! str_contains($sql, $part)) === []) {
                $done = true;
                $write();
            }
        });
        $this->beforeApplicationDestroyed(function () use (&$done) {
            $this->assertTrue($done, 'The statement was never executed.');
        });
    }

    private function assertWaits(callable $action, string $statement): void
    {
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $action();
            $this->fail('The action did not wait for the other session.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1], 'Lock wait timeout');
            $this->assertStringContainsString($statement, $e->getSql());
            $this->assertStringContainsString('budgets', $e->getSql());
        }

        $this->assertSame(0, DB::table('budget_changes')->count(), 'Nothing written');
    }

    public function test_a_change_waits_for_the_budget_lock_and_stores_nothing_if_it_cannot_get_it(): void
    {
        $budget = Budget::factory()->create();
        $this->other->beginTransaction();
        $this->other->select('select id from budgets where id = ? for update', [$budget->id]);

        $this->assertWaits(fn () => $this->change($budget), 'for update');
        $this->assertSame('50000.00', $this->other->table('budgets')->where('id', $budget->id)->value('amount'));

        // Once the lock is free, the same change succeeds.
        $this->other->rollBack();
        $this->change($budget);
        $this->assertSame('40000.00', $this->other->table('budgets')->where('id', $budget->id)->value('amount'));
    }

    public function test_the_amount_is_compared_as_it_is_under_the_lock(): void
    {
        $budget = Budget::factory()->create();
        $this->justBefore(['budgets', 'for update'], fn () => $this->other->table('budgets')->where('id', $budget->id)->update(['amount' => '45000.00']));

        try {
            $this->change($budget); // the model still says 50000.00
            $this->fail('The stale change was accepted.');
        } catch (BudgetConflict $e) {
            $this->assertSame(['BUDGET_CHANGED', ['current_amount' => '45000.00']], [$e->errorCode, $e->details]);
        }

        $this->assertSame('45000.00', DB::table('budgets')->where('id', $budget->id)->value('amount'));
        $this->assertSame(0, DB::table('budget_changes')->count());
    }

    public function test_the_amount_in_use_is_read_under_the_lock(): void
    {
        $budget = Budget::factory()->create();
        $this->justBefore(['budgets', 'for update'], fn () => $this->other->table('budgets')->where('id', $budget->id)->update(['reserved_amount' => '40000.01']));

        $this->assertApiError($this->actingAs($this->finance)->patchJson("/api/budgets/{$budget->id}", [
            'amount' => '40000.00', 'expected_amount' => '50000.00', 'reason' => 'Cut',
        ]), 422, 'VALIDATION_FAILED')->assertJsonPath('errors.amount.0', 'The amount cannot be below EUR 40000.01, which is already reserved or approved.');

        $this->assertSame('50000.00', DB::table('budgets')->where('id', $budget->id)->value('amount'));
    }

    public function test_a_create_that_loses_the_race_is_a_conflict_decided_by_the_unique_key(): void
    {
        $this->travelTo('2027-06-01');
        $department = Department::factory()->create();
        $winner = null;
        // Every check before the insert has passed when the other session commits the same budget.
        $this->justBefore(['insert into `budgets`'], function () use ($department, &$winner) {
            $winner = $this->insertFromTheOtherSession($department);
        });

        $response = $this->assertApiError($this->actingAs($this->finance)->postJson('/api/budgets', [
            'department_id' => $department->id, 'year' => 2027, 'currency' => 'EUR', 'amount' => '50000.00', 'reason' => 'Plan',
        ]), 409, 'BUDGET_EXISTS');

        $this->assertNotNull($winner);
        $this->assertSame(['budget_id' => $winner], $response->json('details'));
        $this->assertSame(['1.00'], DB::table('budgets')->pluck('amount')->all());
        $this->assertSame(0, DB::table('budget_changes')->count());
    }

    public function test_a_create_waits_for_an_uncommitted_one_and_succeeds_if_that_is_rolled_back(): void
    {
        $department = Department::factory()->create();
        $this->other->beginTransaction();
        $this->insertFromTheOtherSession($department);

        $this->assertWaits(fn () => $this->create($department), 'insert into');

        $this->other->rollBack();
        $this->create($department);
        $this->assertSame(['50000.00'], $this->other->table('budgets')->pluck('amount')->all());
    }
}
