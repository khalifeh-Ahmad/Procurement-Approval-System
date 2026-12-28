<?php

namespace Tests\Feature\Decisions;

use App\Actions\DecideRequest;
use App\Enums\RequestStatus;
use App\Exceptions\RequestStateConflict;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two real MySQL sessions, as in ForwardLockTest: the data is committed, a second connection holds
 * or changes the request row, and the decision runs on the default connection.
 *
 * What this proves: a decision waits for the request row lock before it reads the state or writes,
 * a decision that could not get the lock stores nothing, and a decision committed by another session
 * is seen under the lock (409 ALREADY_DECIDED). It does not run two decisions truly in parallel
 * (PHPUnit is single-threaded).
 */
class DecisionLockTest extends TestCase
{
    use DatabaseTruncation;

    private ConnectionInterface $holder;

    private PurchaseRequest $request;

    private User $manager;

    private int $lockWaitTimeout;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $this->holder = DB::connection('lock_holder');
        $this->lockWaitTimeout = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');

        $this->manager = $this->manager();
        $this->request = $this->requestIn(RequestStatus::PendingApproval, null, $this->manager);
    }

    protected function tearDown(): void
    {
        if ($this->holder->transactionLevel() > 0) {
            $this->holder->rollBack();
        }
        DB::purge('lock_holder');
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.$this->lockWaitTimeout);

        // Leave committed rows behind for no one: later RefreshDatabase tests assume empty tables.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private function decisionCount(ConnectionInterface $connection): int
    {
        return $connection->table('audit_entries')->where('purchase_request_id', $this->request->id)
            ->whereIn('event', ['APPROVED', 'REJECTED'])->count();
    }

    public function test_a_decision_waits_for_the_request_lock_and_stores_nothing_if_it_cannot_get_it(): void
    {
        // Another transaction (e.g. the other Manager's decision in progress) holds the row lock.
        $this->holder->beginTransaction();
        $this->holder->select('select id from purchase_requests where id = ? for update', [$this->request->id]);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            app(DecideRequest::class)->handle($this->request, $this->manager, RequestStatus::Approved, 'OK', 1);
            $this->fail('The decision did not wait for the row lock.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1], 'Lock wait timeout on the request row');
            $this->assertStringContainsString('for update', $e->getSql());
            $this->assertStringContainsString('purchase_requests', $e->getSql());
        }

        $this->holder->rollBack();

        foreach ([DB::connection(), $this->holder] as $connection) {
            $this->assertSame('PENDING_APPROVAL', $connection->table('purchase_requests')->where('id', $this->request->id)->value('status'));
            $this->assertSame(0, $this->decisionCount($connection));
        }

        // Once the lock is free, the same decision succeeds.
        app(DecideRequest::class)->handle($this->request, $this->manager, RequestStatus::Approved, 'OK', 1);
        $this->assertSame('APPROVED', $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('status'));
    }

    public function test_a_decision_committed_by_another_session_is_seen_under_the_lock(): void
    {
        // Session B (another Manager) approves and commits first.
        $other = $this->manager();
        $this->holder->transaction(function (ConnectionInterface $b) use ($other) {
            $b->select('select id from purchase_requests where id = ? for update', [$this->request->id]);
            $b->table('purchase_requests')->where('id', $this->request->id)->update(['status' => 'APPROVED']);
            $b->table('audit_entries')->insert([
                'purchase_request_id' => $this->request->id, 'event' => 'APPROVED', 'from_status' => 'PENDING_APPROVAL',
                'to_status' => 'APPROVED', 'actor_id' => $other->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'note' => 'First',
            ]);
        });

        // Session A still holds the stale PENDING_APPROVAL model (as route binding would have loaded it).
        $this->assertSame(RequestStatus::PendingApproval, $this->request->status);

        try {
            app(DecideRequest::class)->handle($this->request, $this->manager, RequestStatus::Rejected, 'Second', 1);
            $this->fail('The competing decision was accepted.');
        } catch (RequestStateConflict $e) {
            $this->assertSame('ALREADY_DECIDED', $e->errorCode);
            $this->assertSame(['current_status' => 'APPROVED'], $e->details);
        }

        $this->assertSame('APPROVED', $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('status'));
        $this->assertSame(1, $this->decisionCount($this->holder));
        $this->assertSame('First', $this->holder->table('audit_entries')->where('purchase_request_id', $this->request->id)->value('note'));
    }
}
