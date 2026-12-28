<?php

namespace Tests\Feature\Seeders;

use App\Exceptions\CodedValidationException;
use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\BudgetChange;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DevUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function days(): array
    {
        return [
            'mid-month' => ['2026-12-17 12:00:00'],
            'first day of a month' => ['2027-03-01 00:30:00'],
            'the 31st' => ['2027-01-31 23:30:00'],
        ];
    }

    #[DataProvider('days')]
    public function test_it_fills_every_part_of_the_overview_without_future_entries(string $now): void
    {
        $this->travelTo($now);
        $this->seed([DevUserSeeder::class, DemoDataSeeder::class]);

        $this->assertSame($now, now()->toDateTimeString(), 'The clock is restored.');
        $this->assertSame(0, AuditEntry::query()->where('occurred_at', '>', now())->count());

        $overview = $this->overview('procurement@procurement.test');
        // The current month may have just begun; every full month has submissions.
        foreach (array_slice($overview['monthly'], 0, 11) as $month) {
            $this->assertGreaterThan(0, $month['submitted'], $month['month']);
        }
        foreach ($overview['status_counts'] as $status => $count) {
            $this->assertGreaterThan(0, $count, $status);
        }
        $this->assertSame(['EUR', 'GBP', 'USD'], array_column($overview['approved_value'], 'currency'));
        $this->assertSame(8, $overview['needs_action']['total']);
        $this->assertSame(6, $this->overview('manager@procurement.test')['needs_action']['total']);
        $this->assertSame(2, $this->overview('manager2@procurement.test')['needs_action']['total']);

        // Every forward went through a budget of its own year and currency, created for it.
        $this->assertSame(0, PurchaseRequest::query()->whereNotIn('status', ['DRAFT', 'SUBMITTED'])->whereNull('budget_id')->count());
        $this->assertSame(['EUR', 'GBP', 'USD'], Budget::query()->distinct()->orderBy('currency')->pluck('currency')->all());
        $this->assertSame(Budget::query()->count(), BudgetChange::query()->count());
        $this->assertBudgetsMatchTheirRequests();
    }

    public function test_an_existing_budget_that_is_too_small_rolls_the_whole_run_back(): void
    {
        $this->travelTo('2026-12-17 12:00:00');
        $this->seed(DevUserSeeder::class);
        $this->operationsBudget('20000.00');
        $budgets = DB::table('budgets')->get()->all();

        try {
            $this->seed(DemoDataSeeder::class);
            $this->fail('The seeder ran.');
        } catch (CodedValidationException $e) {
            $this->assertSame('BUDGET_EXCEEDED', $e->errorCode);
        }

        $this->assertEquals($budgets, DB::table('budgets')->get()->all());
        $this->assertSame([0, 0, 0], [PurchaseRequest::query()->count(), AuditEntry::query()->count(), Supplier::query()->count()]);
        $this->assertSame('2026-12-17 12:00:00', now()->toDateTimeString(), 'The clock is restored.');
    }

    private function operationsBudget(string $amount): Budget
    {
        return Budget::factory()->create([
            'department_id' => User::query()->where('email', 'employee@procurement.test')->value('department_id'), 'budget_year' => 2026, 'amount' => $amount,
        ]);
    }

    public function test_it_uses_an_existing_budget_as_it_is_and_a_second_run_adds_nothing(): void
    {
        $this->travelTo('2026-12-17 12:00:00');
        $this->seed(DevUserSeeder::class);
        $budget = $this->operationsBudget('900000.00');

        $this->seed(DemoDataSeeder::class);

        $this->assertSame('900000.00', $budget->refresh()->amount);
        $this->assertGreaterThan(0, $budget->centsInUse());
        $this->assertBudgetsMatchTheirRequests();
        $counts = fn () => [PurchaseRequest::query()->count(), AuditEntry::query()->count(), Budget::query()->count(), BudgetChange::query()->count()];
        $before = $counts();

        $this->seed(DemoDataSeeder::class);

        $this->assertSame($before, $counts());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->app->call([new DemoDataSeeder, 'run']);
    }

    /** @return array<string, mixed> */
    private function overview(string $email): array
    {
        return $this->actingAs(User::query()->where('email', $email)->firstOrFail())
            ->getJson('/api/overview')->assertOk()->json('data');
    }
}
