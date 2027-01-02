<?php

namespace Database\Seeders;

use App\Actions\ChangeBudgetAmount;
use App\Actions\CreateBudget;
use App\Models\Budget;
use App\Models\User;
use App\Support\Money;
use App\Support\TestDatabaseGuard;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Budgets for the browser journeys only: the dev Employee's department has at least AVAILABLE in EUR, this UTC
 * year and the next (a run may cross New Year). That database survives between runs and an approved amount is
 * released only with a cancelled order, so a budget with less left is raised. Run by `artisan e2e:serve`
 * (routes/console.php) after the dev accounts, never by DatabaseSeeder. Refuses any environment but testing and
 * any database but the isolated test one. Idempotent.
 */
class E2eBudgetSeeder extends Seeder
{
    private const AVAILABLE = '1000000.00';

    private const REASON = 'Browser tests';

    public function run(CreateBudget $create, ChangeBudgetAmount $change): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('E2eBudgetSeeder only runs in the testing environment.');
        }

        TestDatabaseGuard::assertSafe();

        $finance = User::query()->where('email', 'finance@procurement.test')->firstOrFail();
        $department = User::query()->where('email', 'employee@procurement.test')->firstOrFail()->department_id;

        foreach ([now()->utc()->year, now()->utc()->year + 1] as $year) {
            $budget = Budget::query()->of($department, $year, 'EUR')->first();

            if ($budget === null) {
                $create->handle($finance, [
                    'department_id' => $department, 'year' => $year, 'currency' => 'EUR', 'amount' => self::AVAILABLE, 'reason' => self::REASON,
                ]);
            } elseif (! $budget->fits(self::AVAILABLE)) {
                $change->handle($budget, $finance, [
                    'amount' => Money::fromCents($budget->centsInUse() + Money::cents(self::AVAILABLE)),
                    'expected_amount' => $budget->amount,
                    'reason' => self::REASON,
                ]);
            }
        }
    }
}
