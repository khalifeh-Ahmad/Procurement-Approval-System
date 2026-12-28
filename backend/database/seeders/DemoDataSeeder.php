<?php

namespace Database\Seeders;

use App\Actions\CreateBudget;
use App\Actions\CreateDraft;
use App\Actions\CreateQuotation;
use App\Actions\DecideRequest;
use App\Actions\ForwardRequest;
use App\Actions\SubmitRequest;
use App\Enums\RequestStatus;
use App\Models\Budget;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ApprovalPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * About a year of fictional requests, so the Overview can be tried with full charts:
 *   php artisan db:seed --class=DemoDataSeeder
 * Adds to the database and changes nothing already in it, except that its requests use up an existing budget
 * of the dev Employee's department. Every step runs the real action with the clock set to a past date, so
 * statuses, history and figures agree. A second run adds nothing.
 * Missing budgets are created. An existing one keeps its amount: if it is too small, forwarding is refused as
 * usual and the whole run is rolled back.
 * Needs the accounts from DevUserSeeder. Refuses to run outside local/testing.
 */
class DemoDataSeeder extends Seeder
{
    private const SUPPLIERS = [
        'Nordic Office Supplies', 'Brightline Electronics', 'Hartmann Furniture', 'Cityprint Services',
        'Evergreen Facilities', 'Summit Safety Equipment',
    ];

    /** How a demo supplier is recognised on a second run. */
    private const CONTACT = 'Fictional demo supplier';

    /** Of each budget created here: far more than the demo requests of one currency add up to. */
    private const BUDGET = '1000000.00';

    /** Months ago => requests submitted in that month and decided since. */
    private const DECIDED = [11 => 9, 10 => 13, 9 => 8, 8 => 15, 7 => 11, 6 => 6, 5 => 12, 4 => 17, 3 => 10, 2 => 14, 1 => 19];

    /** Days from submission to decision, used in turn. */
    private const DECISION_DAYS = [5, 12, 26, 8, 19, 4, 15];

    /** Waiting for Procurement: submitted this many days ago. */
    private const SUBMITTED = [14, 11, 8, 6, 4, 2, 1, 0];

    /** Waiting for a Manager: forwarded this many days ago. */
    private const PENDING = [
        'manager@procurement.test' => [13, 10, 7, 5, 3, 1],
        'manager2@procurement.test' => [9, 2],
    ];

    /** Title, item, quantity, lowest offer in cents. */
    private const REQUESTS = [
        ['Laptops for new hires', 'Laptop, 32 GB memory', 4, 589600],
        ['Ergonomic chairs', 'Office chair', 12, 418800],
        ['Meeting room display', '75-inch display', 1, 189900],
        ['Printer toner', 'Toner cartridge', 20, 137000],
        ['Standing desks for the design team', 'Height-adjustable desk', 6, 329400],
        ['Safety shoes for the warehouse', 'Safety shoes, pair', 25, 212500],
        ['Conference headsets', 'Noise-cancelling headset', 15, 268500],
        ['Kitchen refurbishment', 'Refurbishment, fixed price', 1, 1245000],
        ['Trade fair stand', 'Stand rental and setup', 1, 874000],
        ['Network switches', '48-port switch', 3, 426300],
        ['First aid kits', 'First aid kit', 10, 48900],
        ['Whiteboards', 'Magnetic whiteboard', 5, 73500],
        ['Docking stations', 'USB-C docking station', 18, 322200],
        ['Company bicycle racks', 'Bicycle rack', 4, 156000],
        ['Forklift service contract', 'Annual service', 1, 298000],
        ['Printed product catalogues', 'Catalogue, 48 pages', 2000, 364000],
        ['External monitors', '27-inch monitor', 10, 279000],
        ['Air purifiers for the open office', 'Air purifier', 6, 197400],
        ['Barcode scanners', 'Handheld scanner', 8, 246400],
        ['Acoustic panels', 'Wall panel', 24, 184800],
        ['Server room cooling unit', 'Cooling unit', 1, 739500],
        ['Training tablets', 'Tablet, 11-inch', 9, 404100],
        ['Reception furniture', 'Sofa and table set', 1, 265000],
        ['Packing tables', 'Packing table', 4, 172000],
        ['Emergency lighting', 'Emergency light', 30, 231000],
        ['Coffee machines', 'Coffee machine', 2, 318000],
    ];

    public function run(
        CreateDraft $createDraft,
        SubmitRequest $submit,
        CreateQuotation $quote,
        ForwardRequest $forward,
        DecideRequest $decide,
        CreateBudget $createBudget,
    ): void {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoDataSeeder only runs in the local or testing environment.');
        }

        if (Supplier::query()->where('contact_details', self::CONTACT)->exists()) {
            $this->command?->info('Demo data is already there; nothing added.');

            return;
        }

        $users = User::query()->get()->keyBy('email');
        foreach (['employee@procurement.test', 'procurement@procurement.test', 'finance@procurement.test', ...array_keys(self::PENDING)] as $email) {
            if (! $users->has($email)) {
                throw new RuntimeException("$email is missing: run DevUserSeeder first.");
            }
        }
        $employee = $users['employee@procurement.test'];
        $procurement = $users['procurement@procurement.test'];
        $finance = $users['finance@procurement.test'];

        $clock = Carbon::getTestNow();

        try {
            DB::transaction(function () use ($createDraft, $submit, $quote, $forward, $decide, $createBudget, $users, $employee, $procurement, $finance) {
                $timeline = $this->timeline(CarbonImmutable::now());

                Carbon::setTestNow($timeline[0]['submitted']->subDays(2));
                $suppliers = array_map(
                    fn (string $name) => Supplier::query()->create(['name' => $name, 'contact_details' => self::CONTACT]),
                    self::SUPPLIERS,
                );

                $years = array_unique(array_map(fn (array $step) => $step['forwarded']->year, array_filter($timeline, fn (array $step) => $step['forwarded'] !== null)));
                foreach ($years as $year) {
                    foreach (['EUR', 'USD', 'GBP'] as $currency) {
                        if (! Budget::query()->of($employee->department_id, $year, $currency)->exists()) {
                            $createBudget->handle($finance, [
                                'department_id' => $employee->department_id, 'year' => $year, 'currency' => $currency,
                                'amount' => self::BUDGET, 'reason' => 'Fictional demo budget.',
                            ]);
                        }
                    }
                }

                foreach ($timeline as $i => $step) {
                    [$title, $item, $quantity, $cents] = self::REQUESTS[$i % count(self::REQUESTS)];
                    $currency = ['EUR', 'EUR', 'USD', 'EUR', 'GBP'][$i % 5];

                    Carbon::setTestNow($step['submitted']->subHours(20));
                    $request = $createDraft->handle($employee, [
                        'title' => $title,
                        'justification' => 'Fictional demo request.',
                        'currency' => $currency,
                        'items' => [['description' => $item, 'quantity' => $quantity]],
                    ]);

                    Carbon::setTestNow($step['submitted']);
                    $request = $submit->handle($request, $employee);

                    if ($step['forwarded'] === null) {
                        continue;
                    }

                    // Three offers; the first is the cheapest, and the one recommended.
                    Carbon::setTestNow($step['forwarded']->subHour());
                    foreach ([100, 107, 118] as $offer => $percent) {
                        $request = $quote->handle($request, [
                            'supplier_id' => $suppliers[($i + $offer) % count($suppliers)]->id,
                            'total_amount' => $this->money(intdiv($cents * $percent, 100)),
                            'currency' => $currency,
                        ]);
                    }

                    Carbon::setTestNow($step['forwarded']);
                    $manager = $users[$step['manager']];
                    // At or above the demo threshold, the other Manager gives the second approval.
                    $second = ApprovalPolicy::levelsFor($this->money($cents), $currency) === 2
                        ? $users[array_values(array_diff(array_keys(self::PENDING), [$step['manager']]))[0]]
                        : null;
                    $request = $forward->handle($request, $procurement, [
                        'selected_quotation_id' => $request->quotations()->orderBy('id')->firstOrFail()->id,
                        'recommendation_reason' => 'Lowest offer that meets the request.',
                        'expected_quotation_revision' => $request->quotation_revision,
                        'assigned_manager_id' => $manager->id,
                        'second_manager_id' => $second?->id,
                    ]);

                    if ($step['decided'] === null) {
                        continue;
                    }

                    if ($i % 6 === 4) {
                        Carbon::setTestNow($step['decided']);
                        $decide->handle($request, $manager, RequestStatus::Rejected, 'Not in this year’s budget.', 1);

                        continue;
                    }

                    if ($second !== null) {
                        Carbon::setTestNow($step['decided']->subDay());
                        $request = $decide->handle($request, $manager, RequestStatus::Approved, null, 1);
                    }

                    Carbon::setTestNow($step['decided']);
                    $decide->handle($request, $second ?? $manager, RequestStatus::Approved, null, $request->current_approval_level);
                }
            });
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    /**
     * When each request was submitted, forwarded and decided (null = not yet), oldest first.
     *
     * @return list<array{submitted: CarbonImmutable, forwarded: ?CarbonImmutable, decided: ?CarbonImmutable, manager: ?string}>
     */
    private function timeline(CarbonImmutable $now): array
    {
        $managers = array_keys(self::PENDING);
        $timeline = [];

        foreach (self::DECIDED as $monthsAgo => $count) {
            for ($n = 0; $n < $count; $n++) {
                $submitted = $now->startOfMonth()->subMonths($monthsAgo)
                    ->addDays(2 + intdiv(24 * $n, $count))->setTime(8 + $n % 9, 15);
                $decided = $submitted->addDays(self::DECISION_DAYS[count($timeline) % count(self::DECISION_DAYS)]);

                // Early in a month, last month's slower decisions would lie in the future: leave those out.
                if ($decided->lt($now)) {
                    $timeline[] = [
                        'submitted' => $submitted,
                        'forwarded' => $submitted->addDays(2),
                        'decided' => $decided,
                        'manager' => $managers[$n % 3 === 2 ? 1 : 0],
                    ];
                }
            }
        }

        foreach (self::PENDING as $manager => $daysAgo) {
            foreach ($daysAgo as $days) {
                $forwarded = $now->subDays($days)->subHours(2);
                $timeline[] = ['submitted' => $forwarded->subDays(3), 'forwarded' => $forwarded, 'decided' => null, 'manager' => $manager];
            }
        }

        foreach (self::SUBMITTED as $days) {
            $timeline[] = ['submitted' => $now->subDays($days)->subHour(), 'forwarded' => null, 'decided' => null, 'manager' => null];
        }

        usort($timeline, fn (array $a, array $b) => $a['submitted'] <=> $b['submitted']);

        return $timeline;
    }

    /** 589600 -> "5896.00", without a float. */
    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
