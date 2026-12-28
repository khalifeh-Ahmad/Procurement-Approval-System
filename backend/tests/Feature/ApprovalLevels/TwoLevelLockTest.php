<?php

namespace Tests\Feature\ApprovalLevels;

use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\TestCase;

/**
 * Competing first approvals, final decisions and reassignments, with the data committed and the
 * other party in a PHP process and MySQL session of its own (separate-session.php).
 *
 * Interleaved tests: the losing request has already loaded the row (route binding) and is about to
 * lock it when the other party's whole request commits. So it acts on a stale screen AND a stale
 * model, and only the check under the lock can refuse it.
 *
 * Parallel tests: a third session holds the row until both processes are waiting for it, then lets
 * go. MySQL decides who goes first, so these assert what must hold whoever wins.
 */
class TwoLevelLockTest extends TestCase
{
    use BuildsApprovals, DatabaseTruncation, SeparateSessions;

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

    private function approval(int $level): array
    {
        return ['comment' => 'From the other session', 'expected_approval_level' => $level];
    }

    private function rejection(int $level): array
    {
        return ['reason' => 'From the other session', 'expected_approval_level' => $level];
    }

    private function reassignment(int $level, User $to, User $expected): array
    {
        return ['level' => $level, 'assigned_manager_id' => $to->id, 'expected_assigned_manager_id' => $expected->id, 'reason' => 'From the other session'];
    }

    private function events(PurchaseRequest $request): array
    {
        return array_column($this->trail($request), 0);
    }

    // --- First approval -----------------------------------------------------------------------------

    public function test_a_first_approval_committed_first_freezes_level_1_for_a_waiting_reassignment(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->alpha, $request, 'approve', $this->approval(1)));

        $response = $this->assertApiError($this->assign($request, 1, $this->gamma, $this->alpha), 409, 'APPROVAL_LEVEL_CHANGED');

        $this->assertSame(['current_status' => 'PENDING_APPROVAL', 'current_approval_level' => 2], $response->json('details'));
        $this->assertSame($this->alpha->id, $this->approvalRow($request)['assigned_manager_id']);
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED'], $this->events($request));
    }

    public function test_a_level_1_reassignment_committed_first_refuses_the_replaced_managers_approval(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->procurement, $request, 'assignment', $this->reassignment(1, $this->gamma, $this->alpha)));

        $this->assertApiError($this->approve($this->alpha, $request, 1), 403, 'NOT_ASSIGNED_MANAGER');

        $this->assertSame([$this->gamma->id, 1], [$this->approvalRow($request)['assigned_manager_id'], $this->approvalRow($request)['current_approval_level']]);
        $this->assertSame(['FORWARDED', 'MANAGER_REASSIGNED'], $this->events($request));
    }

    public function test_a_double_first_approval_is_recorded_once(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->alpha, $request, 'approve', $this->approval(1)));

        $this->assertApiError($this->approve($this->alpha, $request, 1), 409, 'APPROVAL_LEVEL_CHANGED');

        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED'], $this->events($request));
        $this->assertSame(['PENDING_APPROVAL', 2], [$this->approvalRow($request)['status'], $this->approvalRow($request)['current_approval_level']]);
    }

    public function test_a_first_approval_and_a_level_2_reassignment_both_take_effect(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->procurement, $request, 'assignment', $this->reassignment(2, $this->gamma, $this->beta)));

        // Neither forbids the other; the approval must not write the stale second Manager back.
        $this->approve($this->alpha, $request, 1)->assertOk()->assertJsonPath('data.approval.second_manager', $this->ref($this->gamma));

        $this->assertSame([$this->gamma->id, 2], [$this->approvalRow($request)['second_manager_id'], $this->approvalRow($request)['current_approval_level']]);
        $this->assertSame(['FORWARDED', 'MANAGER_REASSIGNED', 'LEVEL_1_APPROVED'], $this->events($request));
    }

    // --- Level 2 ------------------------------------------------------------------------------------

    public function test_a_level_2_decision_committed_first_makes_a_waiting_reassignment_final(): void
    {
        $request = $this->atLevel2();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->beta, $request, 'approve', $this->approval(2)));

        $this->assertApiError($this->assign($request, 2, $this->gamma, $this->beta), 409, 'REQUEST_FINAL');

        $this->assertSame(['APPROVED', $this->beta->id], [$this->approvalRow($request)['status'], $this->approvalRow($request)['second_manager_id']]);
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED', 'APPROVED'], $this->events($request));
    }

    public function test_a_level_2_reassignment_committed_first_refuses_the_replaced_managers_decision(): void
    {
        $request = $this->atLevel2();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->procurement, $request, 'assignment', $this->reassignment(2, $this->gamma, $this->beta)));

        $this->assertApiError($this->approve($this->beta, $request, 2), 403, 'NOT_ASSIGNED_MANAGER');

        $this->assertSame(['PENDING_APPROVAL', $this->gamma->id], [$this->approvalRow($request)['status'], $this->approvalRow($request)['second_manager_id']]);
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED', 'MANAGER_REASSIGNED'], $this->events($request));
    }

    // --- Rejection ----------------------------------------------------------------------------------

    public function test_a_rejection_committed_first_refuses_a_waiting_reassignment_of_level_1(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->alpha, $request, 'reject', $this->rejection(1)));

        $this->assertApiError($this->assign($request, 1, $this->gamma, $this->alpha), 409, 'REQUEST_FINAL');
        $this->assertSame(['FORWARDED', 'REJECTED'], $this->events($request));
    }

    public function test_a_rejection_committed_first_refuses_a_waiting_reassignment_of_level_2(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->alpha, $request, 'reject', $this->rejection(1)));

        $this->assertApiError($this->assign($request, 2, $this->gamma, $this->beta), 409, 'REQUEST_FINAL');
        $this->assertSame(['FORWARDED', 'REJECTED'], $this->events($request));
    }

    public function test_a_reassignment_committed_first_refuses_the_replaced_managers_rejection(): void
    {
        $request = $this->atLevel1();
        $this->justBeforeTheLock(fn () => $this->otherSession($this->procurement, $request, 'assignment', $this->reassignment(1, $this->gamma, $this->alpha)));

        $this->assertApiError($this->reject($this->alpha, $request, 1), 403, 'NOT_ASSIGNED_MANAGER');
        $this->assertSame(['FORWARDED', 'MANAGER_REASSIGNED'], $this->events($request));
    }

    // --- Truly parallel -----------------------------------------------------------------------------

    public function test_in_parallel_two_first_approvals_leave_one(): void
    {
        $request = $this->atLevel1();

        $results = $this->inParallel($request,
            $this->process($this->alpha, $request, 'approve', $this->approval(1)),
            $this->process($this->alpha, $request, 'approve', $this->approval(1)),
        );

        $this->assertEqualsCanonicalizing([[200, null], [409, 'APPROVAL_LEVEL_CHANGED']], array_map(fn (array $r) => [$r['status'], $r['code']], $results));
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED'], $this->events($request));
        $this->assertSame(['PENDING_APPROVAL', 2], [$this->approvalRow($request)['status'], $this->approvalRow($request)['current_approval_level']]);
    }

    public function test_in_parallel_a_first_approval_and_a_level_1_reassignment_have_one_winner(): void
    {
        $request = $this->atLevel1();

        [$approval, $reassignment] = $this->inParallel($request,
            $this->process($this->alpha, $request, 'approve', $this->approval(1)),
            $this->process($this->procurement, $request, 'assignment', $this->reassignment(1, $this->gamma, $this->alpha)),
        );
        $row = $this->approvalRow($request);

        if ($approval['status'] === 200) {
            $this->assertSame([409, 'APPROVAL_LEVEL_CHANGED'], [$reassignment['status'], $reassignment['code']]);
            $this->assertSame([$this->alpha->id, 2], [$row['assigned_manager_id'], $row['current_approval_level']]);
            $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED'], $this->events($request));
        } else {
            $this->assertSame([403, 'NOT_ASSIGNED_MANAGER', 200], [$approval['status'], $approval['code'], $reassignment['status']]);
            $this->assertSame([$this->gamma->id, 1], [$row['assigned_manager_id'], $row['current_approval_level']]);
            $this->assertSame(['FORWARDED', 'MANAGER_REASSIGNED'], $this->events($request));
        }
    }

    public function test_in_parallel_an_approval_and_a_rejection_at_level_2_leave_one_decision(): void
    {
        $request = $this->atLevel2();

        $results = $this->inParallel($request,
            $this->process($this->beta, $request, 'approve', $this->approval(2)),
            $this->process($this->beta, $request, 'reject', $this->rejection(2)),
        );

        $winner = $results[0]['status'] === 200 ? 'APPROVED' : 'REJECTED';
        $this->assertEqualsCanonicalizing([[200, null], [409, 'ALREADY_DECIDED']], array_map(fn (array $r) => [$r['status'], $r['code']], $results));
        $this->assertSame($winner, $this->approvalRow($request)['status']);
        $this->assertSame(['FORWARDED', 'LEVEL_1_APPROVED', $winner], $this->events($request));
    }
}
