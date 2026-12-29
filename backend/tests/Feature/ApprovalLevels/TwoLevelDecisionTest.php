<?php

namespace Tests\Feature\ApprovalLevels;

use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/** Approving and rejecting at each level: who may, in what order the refusals come, and what is recorded. */
class TwoLevelDecisionTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    public function test_both_levels_approve_in_turn(): void
    {
        $request = $this->atLevel1();
        $this->assertSame(['approve', 'reject'], $this->detail($this->alpha, $request)['allowed_actions']);
        $this->assertSame([], $this->detail($this->beta, $request)['allowed_actions']);

        $first = $this->approve($this->alpha, $request, 1, 'Fine for the team')->assertOk()->json('data');

        // Recorded, but nothing is decided yet.
        $this->assertSame('PENDING_APPROVAL', $first['status']);
        $this->assertNull($first['decision']);
        $this->assertSame(2, $first['approval']['current_level']);
        $this->assertSame($this->ref($this->alpha), $first['assigned_manager'], 'The level-1 Manager stays on record');
        $this->assertSame([], $first['allowed_actions']);
        $entry = end($first['history']);
        $this->assertSame(['LEVEL_1_APPROVED', 'PENDING_APPROVAL', 'PENDING_APPROVAL', 'Fine for the team', 1, 'Manager Alpha'], [
            $entry['event'], $entry['from_status'], $entry['to_status'], $entry['note'], $entry['approval_level'], $entry['actor']['name'],
        ]);
        $this->assertSame(['approve', 'reject'], $this->detail($this->beta, $request)['allowed_actions']);
        $this->assertSame(['assign_second_manager'], $this->detail($this->procurement, $request)['allowed_actions']);

        $second = $this->approve($this->beta, $request, 2, 'Go')->assertOk()->json('data');

        $this->assertSame('APPROVED', $second['status']);
        $this->assertSame(['outcome', 'note', 'decided_by', 'decided_at', 'approval_level'], $this->sortedLike(array_keys($second['decision'])));
        $this->assertSame(['APPROVED', 'Go', 'Manager Beta', 2], [$second['decision']['outcome'], $second['decision']['note'], $second['decision']['decided_by']['name'], $second['decision']['approval_level']]);
        $this->assertSame([null, null, null, 1, 2], array_column($second['history'], 'approval_level'));
        $this->assertSame([], $second['allowed_actions']);
        $this->assertSame(['issue_order'], $this->detail($this->procurement, $request)['allowed_actions']);

        $this->assertSame([
            'status' => 'APPROVED', 'assigned_manager_id' => $this->alpha->id, 'second_manager_id' => $this->beta->id,
            'approval_levels' => 2, 'current_approval_level' => 2, 'approval_threshold' => '10000.00',
        ], $this->approvalRow($request));
        $this->assertSame([
            ['FORWARDED', null, $this->procurement->id, null],
            ['LEVEL_1_APPROVED', 1, $this->alpha->id, 'Fine for the team'],
            ['APPROVED', 2, $this->beta->id, 'Go'],
        ], $this->trail($request));
    }

    /** The decision's keys, in the documented order whatever position approval_level has. */
    private function sortedLike(array $keys): array
    {
        return [...array_diff($keys, ['approval_level']), ...array_intersect($keys, ['approval_level'])];
    }

    public function test_a_first_approval_without_a_comment_stores_null(): void
    {
        $request = $this->atLevel1();
        $this->approve($this->alpha, $request, 1, "  \n ")->assertOk();

        $this->assertSame(['LEVEL_1_APPROVED', 1, $this->alpha->id, null], $this->trail($request)[1]);
    }

    public function test_a_rejection_at_level_1_is_final(): void
    {
        $request = $this->atLevel1();

        $data = $this->reject($this->alpha, $request, 1, 'Not this year')->assertOk()->json('data');

        $this->assertSame('REJECTED', $data['status']);
        $this->assertSame(['REJECTED', 'Not this year', 1], [$data['decision']['outcome'], $data['decision']['note'], $data['decision']['approval_level']]);
        $this->assertSame(1, $data['approval']['current_level']);
        $this->assertSame([['FORWARDED', null, $this->procurement->id, null], ['REJECTED', 1, $this->alpha->id, 'Not this year']], $this->trail($request));

        // The second Manager never gets a turn.
        $final = ['current_status' => 'REJECTED'];
        $this->assertSame([], $this->detail($this->beta, $request)['allowed_actions']);
        $this->assertConflict($request, fn () => $this->approve($this->beta, $request, 2), 'ALREADY_DECIDED', $final);
        $this->assertConflict($request, fn () => $this->approve($this->beta, $request, 1), 'ALREADY_DECIDED', $final);
    }

    public function test_a_rejection_at_level_2_is_final_and_keeps_the_first_approval(): void
    {
        $request = $this->atLevel2();

        $data = $this->reject($this->beta, $request, 2, 'Too expensive')->assertOk()->json('data');

        $this->assertSame('REJECTED', $data['status']);
        $this->assertSame(['REJECTED', 2, 'Manager Beta'], [$data['decision']['outcome'], $data['decision']['approval_level'], $data['decision']['decided_by']['name']]);
        $this->assertSame([
            ['FORWARDED', null, $this->procurement->id, null],
            ['LEVEL_1_APPROVED', 1, $this->alpha->id, 'Fine for the team'],
            ['REJECTED', 2, $this->beta->id, 'Too expensive'],
        ], $this->trail($request));
        $this->assertConflict($request, fn () => $this->reject($this->beta, $request, 2), 'ALREADY_DECIDED', ['current_status' => 'REJECTED']);
    }

    public function test_a_one_level_approval_is_final_and_level_1(): void
    {
        $request = $this->oneLevel();

        $data = $this->approve($this->alpha, $request, 1)->assertOk()->json('data');

        $this->assertSame(['APPROVED', 1], [$data['status'], $data['decision']['approval_level']]);
        $this->assertSame([['FORWARDED', null, $this->procurement->id, null], ['APPROVED', 1, $this->alpha->id, null]], $this->trail($request));
    }

    public function test_only_the_manager_of_the_current_level_may_decide(): void
    {
        $level1 = $this->atLevel1();
        $level2 = $this->atLevel2();

        // Each names the right level, so only the person is wrong.
        foreach ([[$level1, 1, $this->beta], [$level1, 1, $this->gamma], [$level2, 2, $this->alpha], [$level2, 2, $this->gamma]] as [$request, $level, $manager]) {
            $this->assertNotYours($request, fn () => $this->approve($manager, $request, $level));
            $this->assertNotYours($request, fn () => $this->reject($manager, $request, $level));
        }
    }

    public function test_a_stale_or_repeated_level_is_a_conflict_with_the_current_level(): void
    {
        $request = $this->atLevel2();
        $before = $this->stored($request);

        // Alpha's double click, or Alpha rejecting from the screen they approved on.
        foreach ([fn () => $this->approve($this->alpha, $request, 1), fn () => $this->reject($this->alpha, $request, 1), fn () => $this->approve($this->beta, $request, 1)] as $call) {
            $this->assertSame([
                'code' => 'APPROVAL_LEVEL_CHANGED',
                'message' => 'This request has moved to another approval level; review it before continuing.',
                'details' => ['current_status' => 'PENDING_APPROVAL', 'current_approval_level' => 2],
            ], $call()->assertStatus(409)->json());
        }
        $this->assertSame($before, $this->stored($request), 'Nothing stored');

        // A level that has not been reached (or does not exist on a one-level request) is refused the same way.
        $ahead = ['current_status' => 'PENDING_APPROVAL', 'current_approval_level' => 1];
        foreach ([$this->atLevel1(), $this->oneLevel()] as $other) {
            $this->assertConflict($other, fn () => $this->approve($this->alpha, $other, 2), 'APPROVAL_LEVEL_CHANGED', $ahead);
        }
    }

    public function test_status_is_checked_before_the_level_and_the_level_before_the_manager(): void
    {
        // Wrong on all three counts: a decided request, another level, an unrelated Manager.
        $decided = $this->atLevel2();
        $this->approve($this->beta, $decided, 2)->assertOk();
        $this->assertConflict($decided, fn () => $this->approve($this->gamma, $decided, 1), 'ALREADY_DECIDED', ['current_status' => 'APPROVED']);

        $submitted = $this->quoted('10000.00');
        $this->assertConflict($submitted, fn () => $this->approve($this->gamma, $submitted, 2), 'NOT_PENDING_APPROVAL', ['current_status' => 'SUBMITTED']);

        // Wrong on two: another level and an unrelated Manager.
        $level2 = $this->atLevel2();
        $this->assertConflict($level2, fn () => $this->reject($this->gamma, $level2, 1), 'APPROVAL_LEVEL_CHANGED', ['current_status' => 'PENDING_APPROVAL', 'current_approval_level' => 2]);
    }

    public function test_the_expected_level_is_required_and_1_or_2(): void
    {
        $request = $this->atLevel1();
        $before = $this->stored($request);

        foreach (['approve' => [], 'reject' => ['reason' => 'No budget']] as $action => $body) {
            $url = "/api/requests/{$request->id}/$action";
            foreach ([$body, ...array_map(fn ($bad) => [...$body, 'expected_approval_level' => $bad], [null, 0, 3, 'x', 1.5])] as $sent) {
                $response = $this->assertApiError($this->actingAs($this->alpha)->postJson($url, $sent), 422, 'VALIDATION_FAILED');
                $this->assertSame(['expected_approval_level'], array_keys($response->json('errors')), $action.json_encode($sent));
            }
        }
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
    }

    public function test_a_failing_audit_write_rolls_back_the_first_approval_and_the_level(): void
    {
        $request = $this->atLevel1();
        $before = $this->stored($request);
        Exceptions::fake();
        AuditEntry::creating(fn () => throw new \RuntimeException('simulated audit failure'));

        $this->approve($this->alpha, $request, 1, 'OK')->assertStatus(500);

        $this->assertSame($before, $this->stored($request), 'Neither the level nor an entry is stored');
        $this->assertSame(1, $this->approvalRow($request)['current_approval_level']);
    }

    public function test_the_database_refuses_a_second_first_approval_if_the_level_is_ever_put_back(): void
    {
        $request = $this->atLevel2();
        // No CHECK can see the old value, so the schema allows this; no action does it.
        DB::table('purchase_requests')->where('id', $request->id)->update(['current_approval_level' => 1]);
        $before = $this->stored($request);
        Exceptions::fake();

        // UNIQUE(purchase_request_id, decision_level) stops the action, which rolls back.
        $this->approve($this->alpha, $request, 1)->assertStatus(500);

        $this->assertSame($before, $this->stored($request));
        $this->assertSame(RequestStatus::PendingApproval, $request->fresh()->status);
    }
}
