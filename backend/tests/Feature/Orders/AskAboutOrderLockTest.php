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
 * Two parties ask for a correction or cancellation of the same order, or answer one, at the same time. The data is
 * committed, and the other party runs in a PHP process and MySQL session of its own (separate-session.php). Each pair
 * runs in both orders, one party waiting for the other's commit, and then freely. Every result is asserted, so a 500
 * (a deadlock or a lock timeout) fails the test.
 */
class AskAboutOrderLockTest extends TestCase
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
        // One succeeds and the other, refused with this code, sees the status it left.
        $wins = fn (string $status, string $event, string $code = 'ORDER_CHANGED') => [self::OK, self::refused($code, $status), [$status], [$event]];
        // After a decline the other one succeeds too: a declined request can still be withdrawn or replaced.
        $both = fn (string $status, string ...$events) => [self::OK, self::OK, [$status], $events];
        $confirmedFirst = [self::OK, self::NOT_ORDERED, ['RECORDED_IN_ERROR'], ['ORDER_RECORDED_IN_ERROR']];
        $cancelled = $wins('CANCELLED', 'ORDER_CANCELLED', 'ORDER_FINAL');
        $recorded = [[201, null, null], self::refused('ORDER_EXISTS', 'ISSUED'), ['RECORDED_IN_ERROR', 'ISSUED'], ['ORDER_ISSUED']];

        $pairs = [
            'confirm twice' => ['correction', 'correction/confirm', 'correction/confirm', $confirmedFirst, $confirmedFirst],
            'confirm and decline' => ['correction', 'correction/confirm', 'correction/decline', $confirmedFirst, $wins('CORRECTION_DECLINED', 'ORDER_CORRECTION_DECLINED')],
            'confirm and withdraw' => ['correction', 'correction/confirm', 'correction/withdraw', $confirmedFirst, $wins('ISSUED', 'ORDER_CORRECTION_WITHDRAWN')],
            'confirm and replace by a cancellation' => ['correction', 'correction/confirm', 'cancellation', $confirmedFirst, $wins('CANCELLATION_REQUESTED', 'ORDER_CANCELLATION_REQUESTED')],
            'confirm and record the real order' => ['correction', 'correction/confirm', 'record', [self::OK, self::RECORD_CHANGED, ['RECORDED_IN_ERROR'], ['ORDER_RECORDED_IN_ERROR']],
                [self::refused('ORDER_EXISTS', 'CORRECTION_REQUESTED'), self::OK, ['RECORDED_IN_ERROR'], ['ORDER_RECORDED_IN_ERROR']]],
            'confirm a cancellation twice' => ['cancellation', 'cancellation/confirm', 'cancellation/confirm', $cancelled, $cancelled],
            'confirm and decline a cancellation' => ['cancellation', 'cancellation/confirm', 'cancellation/decline', $cancelled, $wins('CANCELLATION_DECLINED', 'ORDER_CANCELLATION_DECLINED')],
            'confirm and withdraw a cancellation' => ['cancellation', 'cancellation/confirm', 'cancellation/withdraw', $cancelled, $wins('ISSUED', 'ORDER_CANCELLATION_WITHDRAWN')],
            'confirm a cancellation and replace it by a correction' => ['cancellation', 'cancellation/confirm', 'correction', $cancelled, $wins('CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED')],
            'two people asking for different kinds' => ['issued', 'correction', 'cancellation as colleague',
                $wins('CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED'), $wins('CANCELLATION_REQUESTED', 'ORDER_CANCELLATION_REQUESTED')],
            'two recordings after the confirmation' => ['correction/confirm', 'record', 'record as colleague', $recorded, $recorded],
        ];

        foreach (['correction' => 'cancellation', 'cancellation' => 'correction'] as $kind => $other) {
            [$X, $Y] = [strtoupper($kind), strtoupper($other)];
            $asked = $wins("{$X}_REQUESTED", "ORDER_{$X}_REQUESTED", 'ORDER_UNSETTLED');
            $pairs += [
                "$kind: decline and withdraw" => [$kind, "$kind/decline", "$kind/withdraw",
                    $both('ISSUED', "ORDER_{$X}_DECLINED", "ORDER_{$X}_WITHDRAWN"), $wins('ISSUED', "ORDER_{$X}_WITHDRAWN")],
                "$kind: decline and replace by a $other" => [$kind, "$kind/decline", $other,
                    $both("{$Y}_REQUESTED", "ORDER_{$X}_DECLINED", "ORDER_{$Y}_REQUESTED"), $wins("{$Y}_REQUESTED", "ORDER_{$Y}_REQUESTED")],
                "$kind: two people asking" => ['issued', $kind, "$kind as colleague", $asked, $asked],
                "$kind: two people asking again" => ["$kind/decline", $kind, "$kind as colleague", $asked, $asked],
                "$kind: one asks again, a colleague for a $other" => ["$kind/decline", $kind, "$other as colleague",
                    $wins("{$X}_REQUESTED", "ORDER_{$X}_REQUESTED"), $wins("{$Y}_REQUESTED", "ORDER_{$Y}_REQUESTED")],
            ];
        }

        return $pairs;
    }

    /**
     * Recorded ('issued'), then asked for a kind, and then answered if $state is an answer.
     *
     * @return array{PurchaseRequest, ?int, int} the request, the correction or cancellation asked for, and its order
     */
    private function requestWith(string $state): array
    {
        $request = $this->approved();
        $order = $this->record($request)->assertCreated()->json('data.order.id');
        $asked = $state === 'issued' ? null : $this->ask(strtok($state, '/'), $request, $order);
        if (str_contains($state, '/')) {
            $this->answer($this->alpha, $request, $state, $asked);
        }

        return [$request, $asked, $order];
    }

    /** @return array{User, string, array} who sends what, as their screen showed the request in that state */
    private function sent(string $action, string $state, ?int $asked, int $order): array
    {
        $path = str_replace(' as colleague', '', $action);
        $user = match (true) {
            $path !== $action => $this->colleague,
            str_ends_with($path, '/decline'), str_ends_with($path, '/confirm') => $this->alpha,
            default => $this->procurement,
        };

        return $path === 'record'
            ? [$user, 'order', ['placed_on' => now()->utc()->toDateString(), 'previous_order_id' => $state === 'correction/confirm' ? $order : null]]
            : [$user, "order/$path", $this->bodyFor($path, $order, $asked)];
    }

    /**
     * Runs $run, which returns both results, and adds what it left: the statuses of the orders and the events
     * written. Nobody changes the request row or another column of the order that was there, and the budget loses the
     * amount exactly once if the order was cancelled, otherwise nothing.
     */
    private function outcome(PurchaseRequest $request, callable $run): array
    {
        $entries = fn () => DB::table('audit_entries')->where('purchase_request_id', $request->id)->orderBy('id')->pluck('event')->all();
        $orders = fn () => DB::table('purchase_orders')->where('purchase_request_id', $request->id)->orderBy('id');
        $untouched = fn () => [
            (array) DB::table('purchase_requests')->find($request->id), (array) DB::table('budgets')->find($request->budget_id, ['amount', 'reserved_amount']),
            (array) $orders()->first(['id', 'quotation_id', 'supplier_id', 'supplier_name', 'currency', 'total_amount', 'placed_on']),
        ];
        $approved = fn () => (float) DB::table('budgets')->where('id', $request->budget_id)->value('approved_amount');
        $before = [$entries(), $untouched(), $approved()];

        [$first, $second] = $run();

        $this->assertSame($before[1], $untouched());
        $this->assertSame($orders()->value('status') === 'CANCELLED' ? 2950.0 : 0.0, $before[2] - $approved());
        $this->assertBudgetsMatchTheirRequests();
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

            // Whoever was first: as long as the record is not confirmed as an error, no other order can be recorded.
            if (end($outcome[2]) !== 'RECORDED_IN_ERROR') {
                $this->assertApiError($this->record($request), 409, 'ORDER_EXISTS');
            }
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
     * Two sessions that have both taken their locks, and only then both write their entry. If one
     * locked the budget the two requests share, the second one would not get that far. Confirming a cancellation does
     * lock it: BudgetCompetitionTest.
     */
    #[DataProvider('actions')]
    public function test_two_different_requests_are_asked_about_or_answered_at_the_same_time_without_a_deadlock(string $state, string $action, string $status): void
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
            'ask for a correction' => ['issued', 'correction', 'CORRECTION_REQUESTED'],
            'withdraw a correction' => ['correction', 'correction/withdraw', 'ISSUED'],
            'decline a correction' => ['correction', 'correction/decline', 'CORRECTION_DECLINED'],
            'confirm a correction' => ['correction', 'correction/confirm', 'RECORDED_IN_ERROR'],
            'ask for a cancellation' => ['issued', 'cancellation', 'CANCELLATION_REQUESTED'],
            'withdraw a cancellation' => ['cancellation', 'cancellation/withdraw', 'ISSUED'],
            'decline a cancellation' => ['cancellation', 'cancellation/decline', 'CANCELLATION_DECLINED'],
            'replace a correction' => ['correction', 'cancellation', 'CANCELLATION_REQUESTED'],
            'replace a cancellation' => ['cancellation', 'correction', 'CORRECTION_REQUESTED'],
        ];
    }

    /** The real order is being recorded, after the confirmation, when the Manager's confirmation arrives a second time. */
    public function test_a_repeated_confirmation_waits_for_the_real_order_and_leaves_it_alone(): void
    {
        [$request, $asked, $wrong] = $this->requestWith('correction/confirm');

        $outcome = $this->outcome($request, fn () => $this->oneWaitsForTheOther(
            $request, $this->sent('record', 'correction/confirm', $asked, $wrong), $this->sent('correction/confirm', 'correction', $asked, $wrong),
        ));

        $this->assertSame([[201, null, null], self::refused('ORDER_CHANGED', 'ISSUED'), ['RECORDED_IN_ERROR', 'ISSUED'], ['ORDER_ISSUED']], $outcome);
    }
}
