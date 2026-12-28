<?php

namespace Tests\Feature\Forwarding;

use App\Actions\ForwardRequest;
use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Exceptions\RequestStateConflict;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two real MySQL sessions. RefreshDatabase cannot show lock contention: it keeps every test inside
 * one uncommitted transaction on one connection, which a second session cannot see. Here the data
 * is committed, a second connection holds the request row lock, and the forward runs on the default
 * connection with a 1-second lock wait.
 *
 * What this proves: the forward waits for the request row lock before it reads state or writes,
 * and a forward that could not get the lock stores nothing. It does not run two forwards truly in
 * parallel (PHPUnit is single-threaded, so the holder cannot commit while the forward waits); the
 * "second forward sees the first one's result" half is the sequential ALREADY_FORWARDED test.
 */
class ForwardLockTest extends TestCase
{
    use DatabaseTruncation;

    private ConnectionInterface $holder;

    private PurchaseRequest $request;

    private Quotation $quotation;

    private User $procurement;

    private User $manager;

    private int $lockWaitTimeout;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $this->holder = DB::connection('lock_holder');
        $this->lockWaitTimeout = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');

        $owner = $this->employee();
        $this->procurement = $this->procurement();
        $this->manager = $this->manager();
        $this->request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($this->request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);
        $this->quotation = $this->quotationOn($this->request, $this->supplier());
        $this->budgetFor($this->request);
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

    public function test_a_forward_waits_for_the_request_lock_and_stores_nothing_if_it_cannot_get_it(): void
    {
        // Another transaction (e.g. a forward or a quotation edit in progress) holds the row lock.
        $this->holder->beginTransaction();
        $this->holder->select('select id from purchase_requests where id = ? for update', [$this->request->id]);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            app(ForwardRequest::class)->handle($this->request, $this->procurement, [
                'selected_quotation_id' => $this->quotation->id,
                'recommendation_reason' => 'Only one',
                'expected_quotation_revision' => 0,
                'assigned_manager_id' => $this->manager->id,
                'second_manager_id' => null,
            ]);
            $this->fail('The forward did not wait for the row lock.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1], 'Lock wait timeout on the request row');
            $this->assertStringContainsString('for update', $e->getSql());
            $this->assertStringContainsString('purchase_requests', $e->getSql());
        }

        $this->holder->rollBack();

        // Read on the other session too: nothing was committed by the forward.
        foreach ([DB::connection(), $this->holder] as $connection) {
            $row = $connection->table('purchase_requests')->find($this->request->id);
            $this->assertSame('SUBMITTED', $row->status);
            $this->assertNull($row->selected_quotation_id);
            $this->assertNull($row->recommendation_reason);
            $this->assertNull($row->assigned_manager_id);
            $this->assertSame(0, $connection->table('audit_entries')->where('event', 'FORWARDED')->count());
        }

        // Once the lock is free, the same forward succeeds.
        app(ForwardRequest::class)->handle($this->request, $this->procurement, [
            'selected_quotation_id' => $this->quotation->id,
            'recommendation_reason' => 'Only one',
            'expected_quotation_revision' => 0,
            'assigned_manager_id' => $this->manager->id,
            'second_manager_id' => null,
        ]);
        $this->assertSame('PENDING_APPROVAL', $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('status'));
        $this->assertSame($this->manager->id, $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('assigned_manager_id'));
    }

    public function test_a_forward_committed_by_another_session_is_seen_under_the_lock(): void
    {
        // Session B forwards and commits first.
        $this->holder->transaction(function (ConnectionInterface $b) {
            $b->select('select id from purchase_requests where id = ? for update', [$this->request->id]);
            $b->table('purchase_requests')->where('id', $this->request->id)->update([
                'status' => 'PENDING_APPROVAL', 'selected_quotation_id' => $this->quotation->id, 'recommendation_reason' => 'First',
                'approval_levels' => 1, 'current_approval_level' => 1,
            ]);
            $b->table('audit_entries')->insert([
                'purchase_request_id' => $this->request->id, 'event' => 'FORWARDED', 'from_status' => 'SUBMITTED',
                'to_status' => 'PENDING_APPROVAL', 'actor_id' => $this->procurement->id, 'actor_role' => 'PROCUREMENT',
                'occurred_at' => now(), 'restricted_details' => json_encode(['supplier_name' => 'Supplier A']),
            ]);
        });

        // Session A still holds the stale SUBMITTED model (as route binding would have loaded it).
        $this->assertSame(RequestStatus::Submitted, $this->request->status);

        try {
            app(ForwardRequest::class)->handle($this->request, $this->procurement, [
                'selected_quotation_id' => $this->quotation->id,
                'recommendation_reason' => 'Second',
                'expected_quotation_revision' => 0,
                'assigned_manager_id' => $this->manager->id,
                'second_manager_id' => null,
            ]);
            $this->fail('The second forward was accepted.');
        } catch (RequestStateConflict $e) {
            $this->assertSame('ALREADY_FORWARDED', $e->errorCode);
        }

        $this->assertSame('First', $this->holder->table('purchase_requests')->where('id', $this->request->id)->value('recommendation_reason'));
        $this->assertSame(1, $this->holder->table('audit_entries')->where('event', 'FORWARDED')->count());
    }
}
