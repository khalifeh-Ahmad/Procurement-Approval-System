<?php

namespace Tests\Feature\Budgets;

use App\Models\Budget;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The FINANCE role and budget migrations, rolled back and migrated up again. DDL commits implicitly in
 * MySQL, so the data is committed (DatabaseTruncation, not RefreshDatabase) and tearDown restores the
 * full schema and empties the tables for the tests after this one.
 */
class BudgetMigrationTest extends TestCase
{
    use DatabaseTruncation;

    /** Newest first. */
    private const MIGRATIONS = [
        '2026_12_28_110200_create_budget_changes_table',
        '2026_12_28_110100_create_budgets_table',
        '2026_12_28_110000_add_finance_role_to_users_table',
    ];

    protected function tearDown(): void
    {
        // Whatever the test did, leave every migration applied and no committed rows behind.
        Artisan::call('migrate', ['--force' => true]);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** Every newer migration, then exactly these three. */
    private function rollBack(): void
    {
        $applied = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration');
        $newer = $applied->search(self::MIGRATIONS[0]);
        $this->assertIsInt($newer, 'The budget migrations are not applied.');
        $this->assertSame(self::MIGRATIONS, $applied->slice($newer, 3)->values()->all());

        Artisan::call('migrate:rollback', ['--step' => $newer + 3, '--force' => true]);
    }

    private function roles(): string
    {
        return DB::scalar("select column_type from information_schema.columns where table_schema = database() and table_name = 'users' and column_name = 'role'");
    }

    private function assertRollbackRefused(string $message): void
    {
        try {
            $this->rollBack();
            $this->fail('The rollback ran.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_down_and_up_again_leave_the_users_as_they_were(): void
    {
        $this->employee();
        $this->procurement();
        $this->manager();
        $users = fn () => DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $users();

        $this->rollBack();
        $this->assertFalse(Schema::hasTable('budgets'));
        $this->assertFalse(Schema::hasTable('budget_changes'));
        $this->assertSame("enum('EMPLOYEE','PROCUREMENT','MANAGER')", $this->roles());
        $this->assertSame($before, $users());

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('budgets') && Schema::hasTable('budget_changes'));
        $this->assertSame("enum('EMPLOYEE','PROCUREMENT','MANAGER','FINANCE')", $this->roles());
        $this->assertSame($before, $users());
    }

    public function test_down_refuses_while_a_finance_user_exists(): void
    {
        $finance = $this->finance();

        $this->assertRollbackRefused('Cannot roll back: FINANCE users exist.');

        $this->assertSame('FINANCE', DB::table('users')->where('id', $finance->id)->value('role'));
    }

    public function test_down_refuses_while_a_budget_exists(): void
    {
        $budget = Budget::factory()->create();

        $this->assertRollbackRefused('Cannot roll back: budgets exist.');

        // The newest migration refused, so nothing of the history went either.
        $this->assertTrue(Schema::hasTable('budget_changes'));
        $this->assertSame('50000.00', DB::table('budgets')->where('id', $budget->id)->value('amount'));
    }
}
