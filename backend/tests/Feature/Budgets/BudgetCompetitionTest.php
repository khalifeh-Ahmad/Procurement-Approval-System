<?php

namespace Tests\Feature\Budgets;

use App\Models\Budget;
use App\Models\Department;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Feature\ApprovalLevels\SeparateSessions;
use Tests\Feature\Orders\BuildsOrders;
use Tests\TestCase;

/**
 * Different requests, and Finance, competing for one budget, with the data committed and the other party
 * in a PHP process and MySQL session of its own. EUR 37500.00 of 50000.00 is reserved, 12500.00 available.
 *
 * Interleaved tests: this session has read everything else and is about to lock the budget when the other
 * party's whole request commits. In parallel: a third session holds the budget until both wait for it;
 * MySQL decides who goes first, so these assert what must hold whoever wins, over several rounds.
 *
 * Every result is asserted, so a 500 (a deadlock or a lock timeout, which nothing retries) fails the test.
 */
class BudgetCompetitionTest extends TestCase
{
    use BuildsOrders, DatabaseTruncation, SeparateSessions;

    private const ROUNDS = 4;

    private User $finance;

    private Budget $budget;

    /** EUR 30000.00, approved by Alpha and awaiting Beta. */
    private PurchaseRequest $large;

    /** EUR 7500.00, awaiting Alpha at its only level. */
    private PurchaseRequest $small;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
        $this->finance = $this->finance();
        $this->newBudget('Operations');
    }

    protected function tearDown(): void
    {
        // Leave committed rows behind for no one: later RefreshDatabase tests assume empty tables.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** A new department, whose Employee owns the requests made from here on, and its budget. */
    private function newBudget(string $department): void
    {
        $this->owner = User::factory()->employee()->create(['department_id' => Department::factory()->create(['name' => $department])->id]);
        $this->budget = Budget::factory()->create(['department_id' => $this->owner->department_id])->refresh();
        $this->large = $this->atLevel2('30000.00');
        $this->small = $this->oneLevel('7500.00');
        $this->assertFigures('37500.00', '0.00', '12500.00');
    }

    /** Runs $round against a new budget each time; $order gives the two sessions in alternating order of starting. */
    private function rounds(callable $round): void
    {
        for ($i = 1; $i <= self::ROUNDS; $i++) {
            $this->newBudget("Operations $i");
            $round(fn (Process $a, Process $b) => $i % 2 === 1
                ? $this->inParallel($this->budget, $a, $b)
                : array_reverse($this->inParallel($this->budget, $b, $a)), "Operations $i");
        }
    }

    private function forwarding(PurchaseRequest $request, ?User $second = null): Process
    {
        return $this->process($this->procurement, $request, 'forward', [
            'selected_quotation_id' => $request->quotations()->value('id'),
            'recommendation_reason' => 'From the other session',
            'expected_quotation_revision' => 1,
            'assigned_manager_id' => $this->alpha->id,
            'second_manager_id' => $second?->id,
        ]);
    }

    private function approving(User $as, PurchaseRequest $request, int $level): Process
    {
        return $this->process($as, $request, 'approve', ['comment' => null, 'expected_approval_level' => $level]);
    }

    private function rejecting(User $as, PurchaseRequest $request, int $level): Process
    {
        return $this->process($as, $request, 'reject', ['reason' => 'From the other session', 'expected_approval_level' => $level]);
    }

    /** EUR $amount, approved by Alpha and ordered; its cancellation waits for Alpha. Returns the request and the id of that entry. */
    private function cancelling(string $amount): array
    {
        $request = $this->oneLevel($amount);
        $this->approve($this->alpha, $request, 1)->assertOk();

        return [$request, $this->ask('cancellation', $request, $this->recorded($request))];
    }

    /** @param  array{PurchaseRequest, int}  $cancelling */
    private function confirming(array $cancelling): Process
    {
        return $this->process($this->alpha, $cancelling[0], 'order/cancellation/confirm', ['cancellation_request_id' => $cancelling[1]]);
    }

    /** @param  array{PurchaseRequest, int}  $cancelling */
    private function confirm(array $cancelling): TestResponse
    {
        return $this->about($this->alpha, $cancelling[0], 'cancellation/confirm', ['cancellation_request_id' => $cancelling[1]]);
    }

    private const CUT = ['amount' => '40000.00', 'expected_amount' => '50000.00', 'reason' => 'Cut'];

    private function cutting(): Process
    {
        return $this->separateSession($this->finance, "/api/budgets/{$this->budget->id}", self::CUT, 'PATCH');
    }

    private function cut(): TestResponse
    {
        return $this->actingAs($this->finance)->patchJson("/api/budgets/{$this->budget->id}", self::CUT);
    }

    /**
     * Runs $action, whose transaction has read all it needs but the budget when $other runs to its end. That
     * its snapshot is then an old one, so that only a locking read sees what $other committed, is asserted.
     *
     * @return array{TestResponse, array} the response of $action and the result of $other
     */
    private function overtaken(Process $other, callable $action): array
    {
        $figures = fn () => (array) DB::table('budgets')->find($this->budget->id, ['amount', 'reserved_amount', 'approved_amount']);
        $before = $figures();
        $snapshot = null;
        // Any read, not only a locking one: without the lock these tests must fail on what is stored.
        $this->justBefore(['from `budgets`'], function () use ($other, $figures, &$snapshot) {
            $other->run();
            $snapshot = $figures();
        });

        $response = $action();
        $this->assertSame($before, $snapshot, 'The transaction still reads the figures from before the other one');

        return [$response, $this->resultOf($other)];
    }

    private function assertFigures(string $reserved, string $approved, string $available): void
    {
        $budget = $this->budget->refresh();
        $this->assertSame([$reserved, $approved, $available], [$budget->reserved_amount, $budget->approved_amount, $budget->availableAmount()]);
        $this->assertBudgetsMatchTheirRequests();
    }

    private function exceeded(string $amount, string $available, string $department = 'Operations'): array
    {
        return ['selected_quotation_id' => ["EUR $amount is more than the EUR $available available to $department in {$this->budget->budget_year}."]];
    }

    /** @param  array{status: int, code: ?string, errors: ?array}  $result */
    private function assertResult(int $status, ?string $code, ?array $errors, array $result): void
    {
        $this->assertSame([$status, $code, $errors], [$result['status'], $result['code'], $result['errors']], json_encode($result));
    }

    private function assertOkResults(array ...$results): void
    {
        foreach ($results as $result) {
            $this->assertResult(200, null, null, $result);
        }
    }

    private function assertStatusOf(string $status, PurchaseRequest $request): void
    {
        $this->assertSame($status, $request->refresh()->status->value);
    }

    // --- Two forwards, room for one -------------------------------------------------------------------

    public static function bothOrders(): array
    {
        return ['A first' => ['8400.00', '9800.00', '4100.00', '45900.00'], 'B first' => ['9800.00', '8400.00', '2700.00', '47300.00']];
    }

    #[DataProvider('bothOrders')]
    public function test_a_forward_overtaken_by_another_is_refused_with_the_balance_that_one_left(string $winning, string $losing, string $left, string $reserved): void
    {
        [$winner, $loser] = [$this->quoted($winning), $this->quoted($losing)];
        $before = $this->stored($loser);

        [$response, $other] = $this->overtaken($this->forwarding($winner), fn () => $this->forward($loser, null));

        $this->assertOkResults($other);
        $this->assertApiError($response, 422, 'BUDGET_EXCEEDED');
        $this->assertSame($this->exceeded($losing, $left), $response->json('errors'));
        $this->assertSame($before, $this->stored($loser), 'Nothing stored for the loser, which stays SUBMITTED');
        $this->assertStatusOf('PENDING_APPROVAL', $winner);
        $this->assertFigures($reserved, '0.00', $left);
    }

    public function test_in_parallel_only_one_of_two_forwards_gets_the_last_of_the_budget(): void
    {
        $this->rounds(function (callable $inParallel, string $department) {
            [$a, $b] = [$this->quoted('8400.00'), $this->quoted('9800.00')];
            $before = [$this->stored($a), $this->stored($b)];

            $results = $inParallel($this->forwarding($a), $this->forwarding($b));

            $aWon = $results[0]['status'] === 200;
            [$winner, $loser] = $aWon ? [0, 1] : [1, 0];
            [$losing, $left, $reserved] = $aWon ? ['9800.00', '4100.00', '45900.00'] : ['8400.00', '2700.00', '47300.00'];
            $this->assertOkResults($results[$winner]);
            $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded($losing, $left, $department), $results[$loser]);
            $this->assertSame($before[$loser], $this->stored([$a, $b][$loser]), 'Nothing stored for the loser');
            $this->assertStatusOf('PENDING_APPROVAL', [$a, $b][$winner]);
            $this->assertFigures($reserved, '0.00', $left);
        });
    }

    // --- Two forwards, room for both ------------------------------------------------------------------

    public function test_a_forward_overtaken_by_another_adds_to_what_that_one_reserved(): void
    {
        [$a, $b] = [$this->quoted('8400.00'), $this->quoted('4100.00')];

        [$response, $other] = $this->overtaken($this->forwarding($a), fn () => $this->forward($b, null));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('50000.00', '0.00', '0.00');
    }

    public function test_in_parallel_two_forwards_that_fit_exactly_are_both_reserved(): void
    {
        $this->rounds(function (callable $inParallel) {
            $this->assertOkResults(...$inParallel($this->forwarding($this->quoted('8400.00')), $this->forwarding($this->quoted('4100.00'))));
            $this->assertFigures('50000.00', '0.00', '0.00');
        });
    }

    // --- A rejection and a forward that needs what it releases ----------------------------------------

    public function test_a_forward_overtaken_by_a_rejection_can_use_what_it_released(): void
    {
        $request = $this->quoted('15000.00');

        [$response, $other] = $this->overtaken($this->rejecting($this->alpha, $this->small, 1), fn () => $this->forward($request, $this->beta));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('45000.00', '0.00', '5000.00');
    }

    public function test_a_rejection_overtaken_by_a_forward_comes_too_late_for_it(): void
    {
        $request = $this->quoted('15000.00');

        [$response, $other] = $this->overtaken($this->forwarding($request, $this->beta), fn () => $this->reject($this->alpha, $this->small, 1));

        $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded('15000.00', '12500.00'), $other);
        $response->assertOk();
        $this->assertStatusOf('SUBMITTED', $request);
        $this->assertFigures('30000.00', '0.00', '20000.00');

        // Procurement can simply forward again.
        $this->forward($request, $this->beta)->assertOk();
        $this->assertFigures('45000.00', '0.00', '5000.00');
    }

    public function test_in_parallel_a_forward_gets_the_released_amount_or_is_refused(): void
    {
        $this->rounds(function (callable $inParallel, string $department) {
            $request = $this->quoted('15000.00');

            [$rejection, $forward] = $inParallel($this->rejecting($this->alpha, $this->small, 1), $this->forwarding($request, $this->beta));

            $this->assertOkResults($rejection);
            if ($forward['status'] === 200) {
                $this->assertFigures('45000.00', '0.00', '5000.00');
            } else {
                $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded('15000.00', '12500.00', $department), $forward);
                $this->assertStatusOf('SUBMITTED', $request);
                $this->assertFigures('30000.00', '0.00', '20000.00');
            }
        });
    }

    // --- Final decisions ------------------------------------------------------------------------------

    public function test_a_forward_overtaken_by_a_final_approval_keeps_the_approved_amount(): void
    {
        $request = $this->quoted('8400.00');
        [$response, $other] = $this->overtaken($this->approving($this->alpha, $this->small, 1), fn () => $this->forward($request, null));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('38400.00', '7500.00', '4100.00');
    }

    public function test_a_final_approval_overtaken_by_a_forward_keeps_its_reservation(): void
    {
        $request = $this->quoted('8400.00');
        [$response, $other] = $this->overtaken($this->forwarding($request), fn () => $this->approve($this->alpha, $this->small, 1));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('38400.00', '7500.00', '4100.00');
    }

    public function test_in_parallel_a_final_approval_and_a_forward_both_count(): void
    {
        $this->rounds(function (callable $inParallel) {
            $this->assertOkResults(...$inParallel($this->approving($this->alpha, $this->small, 1), $this->forwarding($this->quoted('8400.00'))));
            $this->assertFigures('38400.00', '7500.00', '4100.00');
        });
    }

    public function test_a_final_approval_overtaken_by_a_rejection_of_another_request_keeps_the_release(): void
    {
        [$response, $other] = $this->overtaken($this->rejecting($this->alpha, $this->small, 1), fn () => $this->approve($this->beta, $this->large, 2));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('0.00', '30000.00', '20000.00');
    }

    public function test_a_rejection_overtaken_by_the_final_approval_of_another_request_keeps_the_approved_amount(): void
    {
        [$response, $other] = $this->overtaken($this->approving($this->beta, $this->large, 2), fn () => $this->reject($this->alpha, $this->small, 1));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('0.00', '30000.00', '20000.00');
    }

    public function test_in_parallel_an_approval_and_a_rejection_of_two_requests_both_count(): void
    {
        $this->rounds(function (callable $inParallel) {
            $this->assertOkResults(...$inParallel($this->approving($this->beta, $this->large, 2), $this->rejecting($this->alpha, $this->small, 1)));
            $this->assertFigures('0.00', '30000.00', '20000.00');
        });
    }

    // --- Finance cuts the amount ----------------------------------------------------------------------

    private const TOO_LOW = ['amount' => ['The amount cannot be below EUR 45900.00, which is already reserved or approved.']];

    private function assertBudgetIs(string $amount, int $changes): void
    {
        $this->assertSame([$amount, $changes], [$this->budget->refresh()->amount, $this->budget->budgetChanges()->count()]);
    }

    public function test_a_forward_overtaken_by_a_cut_is_refused(): void
    {
        $request = $this->quoted('8400.00');
        $before = $this->stored($request);

        [$response, $other] = $this->overtaken($this->cutting(), fn () => $this->forward($request, null));

        $this->assertOkResults($other);
        $this->assertApiError($response, 422, 'BUDGET_EXCEEDED');
        $this->assertSame($this->exceeded('8400.00', '2500.00'), $response->json('errors'));
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
        $this->assertBudgetIs('40000.00', 1);
        $this->assertFigures('37500.00', '0.00', '2500.00');
    }

    public function test_a_cut_overtaken_by_a_forward_is_refused(): void
    {
        $forward = $this->forwarding($this->quoted('8400.00'));
        // Not overtaken(): locking the budget is the first thing a cut's transaction does, so it has no snapshot yet.
        $this->justBeforeTheLock(fn () => $forward->run(), 'budgets');

        $response = $this->assertApiError($this->cut(), 422, 'VALIDATION_FAILED');

        $this->assertSame(self::TOO_LOW, $response->json('errors'));
        $this->assertOkResults($this->resultOf($forward));
        $this->assertBudgetIs('50000.00', 0);
        $this->assertFigures('45900.00', '0.00', '4100.00');
    }

    public function test_in_parallel_a_cut_and_a_forward_have_one_winner(): void
    {
        $this->rounds(function (callable $inParallel, string $department) {
            $request = $this->quoted('8400.00');

            [$cut, $forward] = $inParallel($this->cutting(), $this->forwarding($request));

            if ($cut['status'] === 200) {
                $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded('8400.00', '2500.00', $department), $forward);
                $this->assertStatusOf('SUBMITTED', $request);
                $this->assertBudgetIs('40000.00', 1);
                $this->assertFigures('37500.00', '0.00', '2500.00');
            } else {
                $this->assertResult(422, 'VALIDATION_FAILED', self::TOO_LOW, $cut);
                $this->assertOkResults($forward);
                $this->assertBudgetIs('50000.00', 0);
                $this->assertFigures('45900.00', '0.00', '4100.00');
            }
        });
    }

    // --- A confirmed cancellation releases an approved amount ------------------------------------------

    public function test_a_forward_overtaken_by_a_confirmed_cancellation_can_use_what_it_released(): void
    {
        $cancelling = $this->cancelling('8400.00');
        $this->assertFigures('37500.00', '8400.00', '4100.00');
        $request = $this->quoted('9800.00');

        [$response, $other] = $this->overtaken($this->confirming($cancelling), fn () => $this->forward($request, null));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('47300.00', '0.00', '2700.00');
    }

    public function test_a_confirmed_cancellation_overtaken_by_a_forward_comes_too_late_for_it_but_keeps_what_another_one_reserved(): void
    {
        $cancelling = $this->cancelling('8400.00');
        $request = $this->quoted('9800.00');
        [$response, $other] = $this->overtaken($this->forwarding($request), fn () => $this->confirm($cancelling));

        $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded('9800.00', '4100.00'), $other);
        $response->assertOk();
        $this->assertFigures('37500.00', '0.00', '12500.00');
        $this->forward($request, null)->assertOk();

        $this->newBudget('Research');
        $cancelling = $this->cancelling('8400.00');
        [$response, $other] = $this->overtaken($this->forwarding($this->quoted('4100.00')), fn () => $this->confirm($cancelling));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('41600.00', '0.00', '8400.00');
    }

    public function test_in_parallel_a_forward_gets_what_a_cancellation_releases_or_is_refused(): void
    {
        $this->rounds(function (callable $inParallel, string $department) {
            $cancelling = $this->cancelling('8400.00');
            $request = $this->quoted('9800.00');

            [$confirmation, $forward] = $inParallel($this->confirming($cancelling), $this->forwarding($request));

            $this->assertOkResults($confirmation);
            if ($forward['status'] === 200) {
                $this->assertFigures('47300.00', '0.00', '2700.00');
            } else {
                $this->assertResult(422, 'BUDGET_EXCEEDED', $this->exceeded('9800.00', '4100.00', $department), $forward);
                $this->assertStatusOf('SUBMITTED', $request);
                $this->assertFigures('37500.00', '0.00', '12500.00');
            }
        });
    }

    public function test_a_confirmed_cancellation_overtaken_by_another_releases_its_own_amount_too(): void
    {
        [$a, $b] = [$this->cancelling('8400.00'), $this->cancelling('4100.00')];
        $this->assertFigures('37500.00', '12500.00', '0.00');

        [$response, $other] = $this->overtaken($this->confirming($a), fn () => $this->confirm($b));

        $this->assertOkResults($other);
        $response->assertOk();
        $this->assertFigures('37500.00', '0.00', '12500.00');
    }

    public function test_in_parallel_two_confirmed_cancellations_both_release_their_amount(): void
    {
        $this->rounds(function (callable $inParallel) {
            $this->assertOkResults(...$inParallel($this->confirming($this->cancelling('8400.00')), $this->confirming($this->cancelling('4100.00'))));
            $this->assertFigures('37500.00', '0.00', '12500.00');
        });
    }

    public function test_a_cut_and_a_confirmed_cancellation_take_turns(): void
    {
        // The cancellation first: what it released may be cut. Not overtaken(), as in the test of a cut and a forward.
        $confirmation = $this->confirming($this->cancelling('8400.00'));
        $this->justBeforeTheLock(fn () => $confirmation->run(), 'budgets');
        $this->cut()->assertOk();
        $this->assertOkResults($this->resultOf($confirmation));
        $this->assertBudgetIs('40000.00', 1);
        $this->assertFigures('37500.00', '0.00', '2500.00');

        // The cut first: it is refused, because the amount is still held.
        $this->newBudget('Research');
        $cancelling = $this->cancelling('8400.00');
        [$response, $other] = $this->overtaken($this->cutting(), fn () => $this->confirm($cancelling));
        $this->assertResult(422, 'VALIDATION_FAILED', self::TOO_LOW, $other);
        $response->assertOk();
        $this->assertBudgetIs('50000.00', 0);
        $this->assertFigures('37500.00', '0.00', '12500.00');
    }

    public function test_in_parallel_a_cut_succeeds_only_after_the_confirmed_cancellation(): void
    {
        $this->rounds(function (callable $inParallel) {
            [$cut, $confirmation] = $inParallel($this->cutting(), $this->confirming($this->cancelling('8400.00')));

            $this->assertOkResults($confirmation);
            if ($cut['status'] === 200) {
                $this->assertBudgetIs('40000.00', 1);
                $this->assertFigures('37500.00', '0.00', '2500.00');
            } else {
                $this->assertResult(422, 'VALIDATION_FAILED', self::TOO_LOW, $cut);
                $this->assertBudgetIs('50000.00', 0);
                $this->assertFigures('37500.00', '0.00', '12500.00');
            }
        });
    }

    // --- Other budgets, and none ----------------------------------------------------------------------

    public function test_a_forward_does_not_wait_for_another_budget(): void
    {
        $held = $this->budget;
        $waiting = $this->forwarding($this->quoted('8400.00'));
        $dollars = $this->quoted('8400.00', 'USD'); // the same department and year
        $this->newBudget('Research');
        $elsewhere = $this->quoted('8400.00');

        [$result] = $this->whileHeld(
            fn ($holder) => $holder->select('select id from budgets where id = ? for update', [$held->id]),
            'budgets', [$waiting],
            function () use ($waiting, $dollars, $elsewhere) {
                // Complete requests in sessions of their own, while the first one goes on waiting.
                foreach ([$dollars, $elsewhere] as $request) {
                    $forward = $this->forwarding($request);
                    $forward->run();
                    $this->assertOkResults($this->resultOf($forward));
                }
                $this->assertTrue($waiting->isRunning());
                $this->assertStringNotContainsString('RESULT', $waiting->getOutput());
            },
        );

        $this->assertOkResults($result);
        $this->assertBudgetsMatchTheirRequests();
    }

    /** Two quoted requests of a department that has no budget. */
    private function withoutBudget(string $department): array
    {
        $this->owner = User::factory()->employee()->create(['department_id' => Department::factory()->create(['name' => $department])->id]);
        $requests = [$this->quoted('8400.00'), $this->quoted('4100.00')];
        DB::table('budgets')->where('department_id', $this->owner->department_id)->delete();

        return $requests;
    }

    private function newBudgetBody(): array
    {
        return ['department_id' => $this->owner->department_id, 'year' => now()->utc()->year, 'currency' => 'EUR', 'amount' => '12500.00', 'reason' => 'Plan'];
    }

    public function test_forwards_waiting_for_a_budget_being_created_use_it(): void
    {
        [$a, $b] = $this->withoutBudget('Research');
        $forwards = [$this->forwarding($a), $this->forwarding($b)];
        // The budget is inserted but not committed: its budget_changes entry comes next.
        $this->justBefore(['insert into `budget_changes`'], fn () => $this->startAndAwaitLock('budgets', $forwards));

        $response = $this->actingAs($this->finance)->postJson('/api/budgets', $this->newBudgetBody());
        array_walk($forwards, fn (Process $forward) => $forward->wait());

        $response->assertCreated();
        $this->assertOkResults(...array_map($this->resultOf(...), $forwards));
        $this->budget = Budget::query()->findOrFail($response->json('data.id'));
        $this->assertFigures('12500.00', '0.00', '0.00');
    }

    public function test_in_parallel_forwards_without_a_budget_and_its_creation_do_not_deadlock(): void
    {
        for ($i = 1; $i <= self::ROUNDS; $i++) {
            [$a, $b] = $this->withoutBudget("Research $i");
            $sessions = [$this->forwarding($a), $this->separateSession($this->finance, '/api/budgets', $this->newBudgetBody()), $this->forwarding($b)];

            // All three wait for the same budget, which the third session inserted and then takes back.
            [$first, $creation, $second] = $this->whileHeld(
                fn ($holder) => $holder->table('budgets')->insert([
                    'department_id' => $this->owner->department_id, 'budget_year' => now()->utc()->year, 'currency' => 'EUR', 'amount' => '1.00',
                ]),
                'budgets', $sessions,
            );

            $this->assertResult(201, null, null, $creation);
            $reserved = 0;
            foreach ([[$first, $a, 8400], [$second, $b, 4100]] as [$result, $request, $amount]) {
                if ($result['status'] === 200) {
                    $this->assertStatusOf('PENDING_APPROVAL', $request);
                    $reserved += $amount;
                } else {
                    $this->assertResult(422, 'NO_BUDGET', ['selected_quotation_id' => ["Research $i has no EUR budget for ".now()->utc()->year.'.']], $result);
                    $this->assertStatusOf('SUBMITTED', $request);
                }
            }
            $this->budget = Budget::query()->of($this->owner->department_id, now()->utc()->year, 'EUR')->firstOrFail();
            $this->assertFigures("$reserved.00", '0.00', (12500 - $reserved).'.00');
        }
    }
}
