<?php

namespace Tests\Feature\Budgets;

use App\Enums\RequestStatus;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The migration that gives requests a budget, rolled back and migrated up again. DDL commits implicitly in
 * MySQL, so the data is committed (DatabaseTruncation, not RefreshDatabase) and tearDown restores the full
 * schema and empties the tables for the tests after this one.
 */
class RequestBudgetMigrationTest extends TestCase
{
    use DatabaseTruncation;

    private const MIGRATION = '2026_12_28_120000_add_budget_to_purchase_requests_table';

    /** Created the CHECK that this migration replaces. */
    private const DEPARTMENTS = '2026_12_28_100200_add_department_to_purchase_requests_table';

    protected function tearDown(): void
    {
        // Whatever the test did, leave every migration applied and no committed rows behind.
        Artisan::call('migrate', ['--force' => true]);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** Every newer migration, then $migration. */
    private function rollBack(string $migration): void
    {
        $newer = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration')->search($migration);
        $this->assertIsInt($newer, "$migration is not applied.");

        Artisan::call('migrate:rollback', ['--step' => $newer + 1, '--force' => true]);
    }

    private function rule(): string
    {
        return DB::scalar("select check_clause from information_schema.check_constraints where constraint_schema = database() and constraint_name = 'purchase_requests_department_state'");
    }

    /** @return list<string> both tables as MySQL describes them, without the row counter */
    private function schema(): array
    {
        return array_map(
            fn (string $table) => preg_replace('/ AUTO_INCREMENT=\d+/', '', ((array) DB::selectOne("show create table $table"))['Create Table']),
            ['purchase_requests', 'budgets'],
        );
    }

    /** Every request row, without budget_id, and approved_before_orders of a newer migration (OrderMigrationTest). */
    private function requests(): array
    {
        return DB::table('purchase_requests')->orderBy('id')->get()->map(fn ($row) => array_diff_key((array) $row, ['budget_id' => 0, 'approved_before_orders' => 0]))->all();
    }

    public function test_down_and_up_again_restore_both_schemas_and_change_no_request(): void
    {
        foreach (RequestStatus::cases() as $status) {
            $this->requestIn($status);
        }
        $this->budgetFor($this->requestIn(RequestStatus::PendingApproval));
        $rows = $this->requests();
        $schema = $this->schema();
        $this->travel(5)->minutes();

        $this->rollBack(self::MIGRATION);
        $this->assertFalse(Schema::hasColumn('purchase_requests', 'budget_id'));
        [$requests, $budgets] = $this->schema();
        $this->assertStringNotContainsString('budget', $requests, 'No column, index or key is left behind');
        $this->assertStringNotContainsString('budgets_id_department_currency_unique', $budgets);
        $this->assertSame($rows, $this->requests());

        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame($schema, $this->schema());
        $this->assertSame($rows, $this->requests(), 'updated_at included');
        $this->assertSame(0, DB::table('purchase_requests')->whereNotNull('budget_id')->count(), 'No backfill');
    }

    public function test_down_restores_the_previous_check_exactly(): void
    {
        $this->rollBack(self::MIGRATION);
        $restored = $this->rule();

        $this->rollBack(self::DEPARTMENTS);
        Artisan::call('migrate', ['--path' => 'database/migrations/'.self::DEPARTMENTS.'.php', '--force' => true]);

        $this->assertSame($this->rule(), $restored);
    }

    public function test_down_refuses_while_a_request_has_a_budget(): void
    {
        $request = $this->requestIn(RequestStatus::Rejected);
        $budget = $this->budgetFor($request);
        DB::table('purchase_requests')->where('id', $request->id)->update(['budget_id' => $budget->id]);
        $schema = $this->schema();

        try {
            $this->rollBack(self::MIGRATION);
            $this->fail('The rollback ran.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot roll back: requests with a budget exist.', $e->getMessage());
        }

        Artisan::call('migrate', ['--force' => true]); // the newer migrations, which did roll back
        $this->assertSame($schema, $this->schema());
        $this->assertSame($budget->id, DB::table('purchase_requests')->where('id', $request->id)->value('budget_id'));
    }
}
