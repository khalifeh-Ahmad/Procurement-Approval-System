<?php

namespace Tests\Feature\Seeders;

use App\Models\Budget;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\E2eBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class E2eBudgetSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-01 10:00:00');
        $this->seed(DatabaseSeeder::class);
    }

    private function assertRefuses(string $message): void
    {
        try {
            $this->app->call([new E2eBudgetSeeder, 'run']);
            $this->fail('The seeder ran.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return list<array<string, mixed>> [department, year, currency, amount], by year */
    private function budgets(): array
    {
        return Budget::query()->with('department')->orderBy('budget_year')->get()
            ->map(fn (Budget $budget) => [$budget->department->name, $budget->budget_year, $budget->currency, $budget->amount])->all();
    }

    public function test_the_default_seeder_creates_no_budget(): void
    {
        $this->assertDatabaseCount('budgets', 0);
    }

    public function test_it_creates_this_and_next_years_budget_once(): void
    {
        $this->seed(E2eBudgetSeeder::class);
        $this->travel(1)->minutes();
        $this->seed(E2eBudgetSeeder::class);

        $this->assertSame([['Operations', 2027, 'EUR', '1000000.00'], ['Operations', 2028, 'EUR', '1000000.00']], $this->budgets());
        $finance = User::query()->where('email', 'finance@procurement.test')->value('id');
        $this->assertSame([[null, '1000000.00', $finance], [null, '1000000.00', $finance]],
            DB::table('budget_changes')->orderBy('id')->get()->map(fn ($row) => [$row->previous_amount, $row->new_amount, $row->actor_id])->all());
    }

    public function test_it_raises_a_budget_by_what_is_missing_and_records_the_change(): void
    {
        $this->seed(E2eBudgetSeeder::class);
        // What earlier runs left behind.
        DB::table('budgets')->where('budget_year', 2027)->update(['reserved_amount' => '100.50', 'approved_amount' => '18400.55']);

        $this->seed(E2eBudgetSeeder::class);
        $this->seed(E2eBudgetSeeder::class);

        $this->assertSame([['Operations', 2027, 'EUR', '1018501.05'], ['Operations', 2028, 'EUR', '1000000.00']], $this->budgets());
        $this->assertSame('1000000.00', Budget::query()->where('budget_year', 2027)->sole()->availableAmount());
        $this->assertSame([['1000000.00', '1018501.05']],
            DB::table('budget_changes')->whereNotNull('previous_amount')->get()->map(fn ($row) => [$row->previous_amount, $row->new_amount])->all());
    }

    public function test_it_refuses_every_environment_but_testing(): void
    {
        foreach (['local', 'production', 'staging'] as $environment) {
            $this->app['env'] = $environment;
            $this->assertRefuses('only runs in the testing environment');
        }

        $this->assertDatabaseCount('budgets', 0);
    }

    public function test_it_refuses_another_database_even_in_testing(): void
    {
        $default = config('database.default');
        config(['database.connections.dev_like' => [...config("database.connections.$default"), 'database' => 'procurement', 'username' => 'procurement']]);

        try {
            config(['database.default' => 'dev_like']);
            $this->assertRefuses('Refusing to use database connection [dev_like]');
            $this->assertArrayNotHasKey('dev_like', DB::getConnections(), 'Refused before connecting');
        } finally {
            config(['database.default' => $default]); // RefreshDatabase rolls back on the default connection
        }

        $this->assertDatabaseCount('budgets', 0);
    }
}
