<?php

namespace Tests\Feature\Assignment;

use App\Actions\AssignManager;
use App\Actions\DecideRequest;
use App\Enums\RequestStatus;
use App\Exceptions\ApiException;
use App\Exceptions\RequestStateConflict;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Decision versus reassignment, with two real MySQL sessions (as DecisionLockTest): the data is
 * committed, a second connection holds or changes the request row, and the action under test runs
 * on the default connection with the stale model that route binding would have loaded.
 *
 * Both actions lock the purchase_requests row first and check under the lock, so they are
 * serialised whichever starts first:
 *   reassignment commits first -> the old Manager's decision is 403 NOT_ASSIGNED_MANAGER
 *   decision commits first     -> the reassignment is 409 REQUEST_FINAL
 *   another reassignment first -> this one is 409 ASSIGNMENT_CHANGED (expected Manager is stale)
 * and an action that cannot get the lock stores nothing.
 */
class AssignmentLockTest extends TestCase
{
    use DatabaseTruncation;

    private ConnectionInterface $holder;

    private PurchaseRequest $request;

    private User $procurement;

    private User $managerA;

    private User $managerB;

    private int $lockWaitTimeout;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $this->holder = DB::connection('lock_holder');
        $this->lockWaitTimeout = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');

        $this->procurement = $this->procurement();
        $this->managerA = $this->manager();
        $this->managerB = $this->manager();
        $this->request = $this->requestIn(RequestStatus::PendingApproval, null, $this->managerA);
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

    private function reassign(?int $expected, User $to): PurchaseRequest
    {
        return app(AssignManager::class)->handle($this->request, $this->procurement, [
            'level' => 1, 'assigned_manager_id' => $to->id, 'expected_assigned_manager_id' => $expected, 'reason' => 'On leave',
        ]);
    }

    /** Session B commits a reassignment A -> B, as AssignManager would write it. */
    private function otherSessionReassigns(): void
    {
        $this->holder->transaction(function (ConnectionInterface $b) {
            $b->select('select id from purchase_requests where id = ? for update', [$this->request->id]);
            $b->table('purchase_requests')->where('id', $this->request->id)->update(['assigned_manager_id' => $this->managerB->id]);
            $b->table('audit_entries')->insert([
                'purchase_request_id' => $this->request->id, 'event' => 'MANAGER_REASSIGNED', 'from_status' => 'PENDING_APPROVAL',
                'to_status' => 'PENDING_APPROVAL', 'actor_id' => $this->procurement->id, 'actor_role' => 'PROCUREMENT', 'occurred_at' => now(),
                'restricted_details' => json_encode(['reason' => 'First']), 'previous_manager_id' => $this->managerA->id, 'assigned_manager_id' => $this->managerB->id,
            ]);
        });
    }

    private function snapshot(): array
    {
        return [
            'request' => (array) $this->holder->table('purchase_requests')->find($this->request->id),
            'audit' => $this->holder->table('audit_entries')->where('purchase_request_id', $this->request->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    public function test_a_reassignment_waits_for_the_request_lock_and_stores_nothing_if_it_cannot_get_it(): void
    {
        // Another transaction (e.g. the Manager's decision in progress) holds the row lock.
        $this->holder->beginTransaction();
        $this->holder->select('select id from purchase_requests where id = ? for update', [$this->request->id]);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->reassign($this->managerA->id, $this->managerB);
            $this->fail('The reassignment did not wait for the row lock.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1], 'Lock wait timeout on the request row');
            $this->assertStringContainsString('for update', $e->getSql());
            $this->assertStringContainsString('purchase_requests', $e->getSql());
        }

        $this->holder->rollBack();
        $this->assertSame($this->managerA->id, $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('assigned_manager_id'));
        $this->assertSame(0, $this->holder->table('audit_entries')->count());
    }

    public function test_a_reassignment_committed_first_refuses_the_previous_managers_decision(): void
    {
        $this->otherSessionReassigns();
        $before = $this->snapshot();

        // Manager A's screen (and route binding) still show them as assigned.
        $this->assertSame($this->managerA->id, $this->request->assigned_manager_id);

        try {
            app(DecideRequest::class)->handle($this->request, $this->managerA, RequestStatus::Approved, 'OK', 1);
            $this->fail('The previous Manager decided.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('NOT_ASSIGNED_MANAGER', $e->errorCode);
        }

        $this->assertSame($before, $this->snapshot(), 'Nothing stored');

        // The new Manager may decide.
        app(DecideRequest::class)->handle($this->request, $this->managerB, RequestStatus::Approved, 'OK', 1);
        $this->assertSame('APPROVED', $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('status'));
    }

    public function test_a_decision_committed_first_makes_the_reassignment_request_final(): void
    {
        $this->holder->transaction(function (ConnectionInterface $b) {
            $b->select('select id from purchase_requests where id = ? for update', [$this->request->id]);
            $b->table('purchase_requests')->where('id', $this->request->id)->update(['status' => 'APPROVED']);
            $b->table('audit_entries')->insert([
                'purchase_request_id' => $this->request->id, 'event' => 'APPROVED', 'from_status' => 'PENDING_APPROVAL',
                'to_status' => 'APPROVED', 'actor_id' => $this->managerA->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'note' => 'OK',
            ]);
        });
        $before = $this->snapshot();

        try {
            $this->reassign($this->managerA->id, $this->managerB);
            $this->fail('A decided request was reassigned.');
        } catch (RequestStateConflict $e) {
            $this->assertSame('REQUEST_FINAL', $e->errorCode);
            $this->assertSame(['current_status' => 'APPROVED'], $e->details);
        }

        $this->assertSame($before, $this->snapshot(), 'Nothing stored');
    }

    public function test_a_reassignment_committed_first_makes_a_second_one_assignment_changed(): void
    {
        $this->otherSessionReassigns();
        $before = $this->snapshot();

        try {
            // Also A -> B, decided on the same stale screen.
            $this->reassign($this->managerA->id, $this->managerB);
            $this->fail('A stale reassignment was accepted.');
        } catch (RequestStateConflict $e) {
            $this->assertSame('ASSIGNMENT_CHANGED', $e->errorCode);
        }

        $this->assertSame($before, $this->snapshot(), 'Nothing stored');
        $this->assertSame(1, $this->holder->table('audit_entries')->where('event', 'MANAGER_REASSIGNED')->count());
    }
}
