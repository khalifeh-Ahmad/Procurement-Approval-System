<?php

namespace Tests\Feature\Orders;

use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Feature\ApprovalLevels\SeparateSessions;
use Tests\TestCase;

/**
 * Two parties correct the same order at once, with the data committed and the other party in a PHP process and MySQL
 * session of its own (separate-session.php). Each pair runs in both orders, one party waiting for the other's
 * commit, and then freely. Every result is asserted, so a 500 (a deadlock or a lock timeout) fails the test.
 */
class CorrectionLockTest extends TestCase
{
    use BuildsOrders, DatabaseTruncation, SeparateSessions;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
        $this->colleague = $this->procurement();
    }

    protected function tearDown(): void
    {
        // Leave committed rows behind for no one: later RefreshDatabase tests assume empty tables.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private const OK = [200, null, null];

    private const NOT_ORDERED = [409, 'NOT_ORDERED', ['current_status' => 'APPROVED']];

    private const RECORD_CHANGED = [409, 'ORDER_CHANGED', ['current_status' => 'APPROVED']];

    /** The refusal of this order in this status. */
    private static function refused(string $code, string $orderStatus): array
    {
        return [409, $code, ['current_status' => 'APPROVED', 'order_status' => $orderStatus]];
    }

    /**
     * The state at the start, the two actions, and for each order in which they can happen: the result of the one
     * that was first and of the one that waited, the statuses of all orders, and the audit entries written.
     */
    public static function pairs(): array
    {
        $confirmed = ['RECORDED_IN_ERROR'];
        $error = ['ORDER_RECORDED_IN_ERROR'];
        $declined = [self::OK, self::refused('ORDER_CHANGED', 'CORRECTION_DECLINED'), ['CORRECTION_DECLINED'], ['ORDER_CORRECTION_DECLINED']];
        $withdrawn = [self::OK, self::refused('ORDER_CHANGED', 'ISSUED'), ['ISSUED'], ['ORDER_CORRECTION_WITHDRAWN']];
        $asked = [self::OK, self::refused('ORDER_UNSETTLED', 'CORRECTION_REQUESTED'), ['CORRECTION_REQUESTED'], ['ORDER_CORRECTION_REQUESTED']];
        $recorded = [[201, null, null], self::refused('ORDER_EXISTS', 'ISSUED'), ['RECORDED_IN_ERROR', 'ISSUED'], ['ORDER_ISSUED']];
        $confirmedFirst = [self::OK, self::NOT_ORDERED, $confirmed, $error];

        return [
            'confirm twice' => ['pending', 'confirm', 'confirm', $confirmedFirst, $confirmedFirst],
            'confirm and decline' => ['pending', 'confirm', 'decline', $confirmedFirst, $declined],
            'confirm and withdraw' => ['pending', 'confirm', 'withdraw', $confirmedFirst, $withdrawn],
            // A declined request can still be withdrawn, so after a decline both succeed.
            'decline and withdraw' => ['pending', 'decline', 'withdraw', [self::OK, self::OK, ['ISSUED'], ['ORDER_CORRECTION_DECLINED', 'ORDER_CORRECTION_WITHDRAWN']], $withdrawn],
            'two people asking' => ['issued', 'ask', 'ask as colleague', $asked, $asked],
            'two people asking again' => ['declined', 'ask', 'ask as colleague', $asked, $asked],
            'confirm and record the real order' => ['pending', 'confirm', 'record', [self::OK, self::RECORD_CHANGED, $confirmed, $error],
                [self::refused('ORDER_EXISTS', 'CORRECTION_REQUESTED'), self::OK, $confirmed, $error]],
            'two recordings after the confirmation' => ['confirmed', 'record', 'record as colleague', $recorded, $recorded],
        ];
    }

    /** @return array{PurchaseRequest, ?int, int} the request, the correction asked for last, and its order */
    private function requestWith(string $state): array
    {
        $request = $this->approved();
        $order = $this->record($request)->assertCreated()->json('data.order.id');
        $asked = $state === 'issued' ? null : $this->ask($request, $order);
        if (in_array($state, ['declined', 'confirmed'], true)) {
            $this->answer($this->alpha, $request, $state === 'declined' ? 'decline' : 'confirm', $asked);
        }

        return [$request, $asked, $order];
    }

    /** @return array{User, string, array} who sends what, as their screen showed the request in that state */
    private function sent(string $action, string $state, ?int $asked, int $order): array
    {
        return match ($action) {
            'confirm' => [$this->alpha, 'order/correction/confirm', ['correction_request_id' => $asked]],
            'decline' => [$this->alpha, 'order/correction/decline', ['correction_request_id' => $asked, 'reason' => 'It was placed']],
            'withdraw' => [$this->procurement, 'order/correction/withdraw', ['correction_request_id' => $asked, 'reason' => 'It was placed']],
            'ask', 'ask as colleague' => [
                $action === 'ask' ? $this->procurement : $this->colleague, 'order/correction',
                ['order_id' => $order, 'replaces_request_id' => $asked, 'reason' => 'Never placed'],
            ],
            'record', 'record as colleague' => [
                $action === 'record' ? $this->procurement : $this->colleague, 'order',
                ['placed_on' => now()->utc()->toDateString(), 'previous_order_id' => $state === 'confirmed' ? $order : null],
            ],
        };
    }

    /**
     * Runs $run, which returns both results, and adds what it left: the statuses of the orders and the events
     * written. Nobody changes the request row, the budget, or another column of the order that was there.
     */
    private function outcome(PurchaseRequest $request, callable $run): array
    {
        $entries = fn () => DB::table('audit_entries')->where('purchase_request_id', $request->id)->orderBy('id')->pluck('event')->all();
        $orders = fn () => DB::table('purchase_orders')->where('purchase_request_id', $request->id)->orderBy('id');
        $untouched = fn () => [
            (array) DB::table('purchase_requests')->find($request->id), (array) DB::table('budgets')->find($request->budget_id),
            (array) $orders()->first(['id', 'quotation_id', 'supplier_id', 'supplier_name', 'currency', 'total_amount', 'placed_on']),
        ];
        $before = [$entries(), $untouched()];

        [$first, $second] = $run();

        $this->assertSame($before[1], $untouched());
        $this->assertSame($before[0], array_slice($entries(), 0, count($before[0])));
        $this->assertSame(2 * $orders()->count(), DB::table('purchase_order_items')->whereIn('purchase_order_id', $orders()->pluck('id'))->count());

        return [$first, $second, $orders()->pluck('status')->all(), array_slice($entries(), count($before[0]))];
    }

    /** The result of a session of its own. */
    private function summaryOf(Process $process): array
    {
        $result = $this->resultOf($process);

        return [$result['status'], $result['code'], $result['details']];
    }

    /** $first has written and holds the request row, uncommitted, when $second asks for it; then $first commits. */
    private function oneWaitsForTheOther(PurchaseRequest $request, array $first, array $second): array
    {
        [$user, $path, $body] = $first;
        $waiting = $this->process($second[0], $request, $second[1], $second[2]);
        DB::beginTransaction();

        try {
            $response = $this->actingAs($user)->postJson("/api/requests/{$request->id}/$path", $body);
            $this->startAndAwaitLock('purchase_requests', [$waiting]);
        } finally {
            DB::commit();
            if ($waiting->isStarted()) {
                $waiting->wait();
            }
        }

        return [[$response->status(), $response->json('code'), $response->json('details')], $this->summaryOf($waiting)];
    }

    #[DataProvider('pairs')]
    public function test_the_first_wins_and_the_other_changes_nothing_it_had_not_seen(string $state, string $a, string $b, array $aFirst, array $bFirst): void
    {
        foreach ([[$a, $b, $aFirst], [$b, $a, $bFirst]] as [$first, $second, $expected]) {
            [$request, $asked, $order] = $this->requestWith($state);

            $outcome = $this->outcome($request, fn () => $this->oneWaitsForTheOther(
                $request, $this->sent($first, $state, $asked, $order), $this->sent($second, $state, $asked, $order),
            ));

            $this->assertSame($expected, $outcome, "$first before $second");
        }

        // Each in a session of its own, both waiting at the lock: MySQL decides who is first.
        [$request, $asked, $order] = $this->requestWith($state);
        $session = function (string $action) use ($request, $state, $asked, $order): Process {
            [$user, $path, $body] = $this->sent($action, $state, $asked, $order);

            return $this->process($user, $request, $path, $body);
        };

        $outcome = $this->outcome($request, fn () => array_map(
            fn (array $r) => [$r['status'], $r['code'], $r['details']], $this->inParallel($request, $session($a), $session($b)),
        ));

        // $bFirst lists the result of $b first; here $a always comes first.
        $this->assertContains($outcome, [$aFirst, [$bFirst[1], $bFirst[0], $bFirst[2], $bFirst[3]]], "$a and $b in parallel: ".json_encode($outcome));
    }

    /**
     * Two sessions that have both taken their locks, and only then both write their entry. If a
     * correction locked the budget the two requests share, the second one would not get that far.
     */
    #[DataProvider('actions')]
    public function test_two_different_requests_are_corrected_at_the_same_time_without_a_deadlock(string $state, string $action, string $status): void
    {
        $sessions = $requests = [];
        foreach ([0, 1] as $n) {
            [$requests[$n], $asked, $order] = $this->requestWith($state);
            [$user, $path, $body] = $this->sent($action, $state, $asked, $order);
            $sessions[$n] = $this->separateSession($user, "/api/requests/{$requests[$n]->id}/$path", $body, pauseBefore: 'insert into `audit_entries`');
        }
        $this->assertSame($requests[0]->budget_id, $requests[1]->budget_id, 'They share a budget');

        $results = $this->pausedTogether(...$sessions);

        $this->assertSame([[200, null], [200, null]], array_map(fn (array $r) => [$r['status'], $r['code']], $results));
        $this->assertSame([$status, $status], DB::table('purchase_orders')->orderBy('id')->pluck('status')->all());
    }

    public static function actions(): array
    {
        return [
            'ask' => ['issued', 'ask', 'CORRECTION_REQUESTED'],
            'withdraw' => ['pending', 'withdraw', 'ISSUED'],
            'decline' => ['pending', 'decline', 'CORRECTION_DECLINED'],
            'confirm' => ['pending', 'confirm', 'RECORDED_IN_ERROR'],
        ];
    }

    /** The real order is being recorded, after the confirmation, when the Manager's confirmation arrives a second time. */
    public function test_a_repeated_confirmation_waits_for_the_real_order_and_leaves_it_alone(): void
    {
        [$request, $asked, $wrong] = $this->requestWith('confirmed');

        $outcome = $this->outcome($request, fn () => $this->oneWaitsForTheOther(
            $request, $this->sent('record', 'confirmed', $asked, $wrong), $this->sent('confirm', 'pending', $asked, $wrong),
        ));

        $this->assertSame([[201, null, null], self::refused('ORDER_CHANGED', 'ISSUED'), ['RECORDED_IN_ERROR', 'ISSUED'], ['ORDER_ISSUED']], $outcome);
    }
}
