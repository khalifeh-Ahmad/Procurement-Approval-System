<?php

namespace Tests\Feature\Orders;

use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Feature\ApprovalLevels\SeparateSessions;
use Tests\TestCase;

/**
 * Recording at the same time as another recording or the final approval, with the data committed and the other
 * party in a PHP process and MySQL session of its own (separate-session.php). Every result is asserted, so a 500
 * (a deadlock, a lock timeout, or the unique key catching what the lock should have) fails the test.
 */
class OrderLockTest extends TestCase
{
    use BuildsOrders, DatabaseTruncation, SeparateSessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    protected function tearDown(): void
    {
        // Leave committed rows behind for no one: later RefreshDatabase tests assume empty tables.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private function body(): array
    {
        return ['placed_on' => now()->utc()->toDateString(), 'previous_order_id' => null];
    }

    private function recording(PurchaseRequest $request, ?User $as = null): Process
    {
        return $this->process($as ?? $this->procurement, $request, 'order', $this->body());
    }

    /** @return array{int, int, int} orders, lines and ORDER_ISSUED entries */
    private function counts(): array
    {
        return [DB::table('purchase_orders')->count(), DB::table('purchase_order_items')->count(), DB::table('audit_entries')->where('event', 'ORDER_ISSUED')->count()];
    }

    private const EXISTS = [409, 'ORDER_EXISTS', ['current_status' => 'APPROVED', 'order_status' => 'ISSUED']];

    public function test_in_parallel_two_recordings_of_one_order_leave_one(): void
    {
        $request = $this->approved();

        $results = $this->inParallel($request, $this->recording($request), $this->recording($request, $this->procurement()));

        $this->assertEqualsCanonicalizing([[201, null, null], self::EXISTS], array_map(fn (array $r) => [$r['status'], $r['code'], $r['details']], $results));
        $this->assertSame([1, 2, 1], $this->counts());
    }

    public function test_an_order_committed_just_before_the_lock_is_seen(): void
    {
        $request = $this->approved();
        $colleague = $this->procurement();
        $this->justBeforeTheLock(fn () => $this->otherSession($colleague, $request, 'order', $this->body(), 201));

        $response = $this->assertApiError($this->record($request), 409, 'ORDER_EXISTS');

        $this->assertSame(self::EXISTS[2], $response->json('details'));
        $this->assertSame([1, 2, 1], $this->counts());
    }

    /**
     * The final Manager's approval has written the status and holds the row, uncommitted. A recording that has
     * read the request as PENDING_APPROVAL waits for it; then the approval commits, or is rolled back.
     */
    private function recordDuringTheApproval(PurchaseRequest $request, bool $commit): array
    {
        $recording = $this->recording($request);
        DB::beginTransaction();

        try {
            $this->approve($this->beta, $request, 2)->assertOk();
            $this->startAndAwaitLock('purchase_requests', [$recording]);
        } finally {
            $commit ? DB::commit() : DB::rollBack();
            if ($recording->isStarted()) {
                $recording->wait();
            }
        }

        return $this->resultOf($recording);
    }

    public function test_a_recording_waits_for_the_final_approval_and_then_succeeds(): void
    {
        $request = $this->atLevel2();

        $this->assertSame(201, $this->recordDuringTheApproval($request, commit: true)['status']);

        $this->assertSame([1, 1, 1], $this->counts());
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED', 'APPROVED', 'ORDER_ISSUED'], array_column($this->trail($request), 0));
    }

    public function test_a_recording_is_refused_while_the_request_is_still_pending(): void
    {
        $request = $this->atLevel2();

        $result = $this->recordDuringTheApproval($request, commit: false);

        $this->assertSame([409, 'REQUEST_NOT_APPROVED', ['current_status' => 'PENDING_APPROVAL']], [$result['status'], $result['code'], $result['details']]);
        $this->assertSame([0, 0, 0], $this->counts());

        // Refusing it held nothing up: the approval can still be given, and then the order recorded.
        $this->approve($this->beta, $request, 2)->assertOk();
        $this->record($request)->assertCreated();
    }

    /**
     * Two sessions that have both found no order, and only then both insert one. If that check were a locking read,
     * both would hold the gap where the other must insert: a deadlock, and a 500 for one of them.
     */
    public function test_two_different_requests_are_recorded_at_the_same_time_without_a_deadlock(): void
    {
        $recording = fn (PurchaseRequest $request) => $this->separateSession(
            $this->procurement, "/api/requests/{$request->id}/order", $this->body(), pauseBefore: 'insert into `purchase_orders`',
        );

        $results = $this->pausedTogether($recording($this->approved()), $recording($this->approved()));

        $this->assertSame([[201, null], [201, null]], array_map(fn (array $r) => [$r['status'], $r['code']], $results));
        $this->assertSame([2, 4, 2], $this->counts());
    }
}
