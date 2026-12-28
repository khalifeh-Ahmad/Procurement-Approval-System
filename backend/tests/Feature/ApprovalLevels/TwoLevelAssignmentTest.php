<?php

namespace Tests\Feature\ApprovalLevels;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reassigning either level at either stage, the frozen first level, and legacy one-level requests. */
class TwoLevelAssignmentTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    private const PENDING = ['current_status' => 'PENDING_APPROVAL'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    /** The last history entry as staff see it: [event, level, from, to, reason]. */
    private function lastAssignment(array $detail): array
    {
        $entry = end($detail['history']);

        return [$entry['event'], $entry['approval_level'], $entry['assignment']['previous_manager'], $entry['assignment']['assigned_manager'], $entry['assignment']['reason']];
    }

    public function test_level_1_is_reassigned_while_it_awaits_its_decision(): void
    {
        $request = $this->atLevel1();

        $data = $this->assign($request, 1, $this->gamma, $this->alpha, 'Alpha is away')->assertOk()->json('data');

        $this->assertSame($this->ref($this->gamma), $data['assigned_manager']);
        $this->assertSame([2, 1, $this->ref($this->beta)], [$data['approval']['levels'], $data['approval']['current_level'], $data['approval']['second_manager']]);
        $this->assertSame(['MANAGER_REASSIGNED', 1, $this->ref($this->alpha), $this->ref($this->gamma), 'Alpha is away'], $this->lastAssignment($data));

        $this->assertNotYours($request, fn () => $this->approve($this->alpha, $request, 1));
        $this->approve($this->gamma, $request, 1)->assertOk();
        $this->approve($this->beta, $request, 2)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }

    public function test_level_2_is_reassigned_before_and_after_the_first_approval(): void
    {
        $request = $this->atLevel1();

        // Before: the first level is not affected.
        $data = $this->assign($request, 2, $this->gamma, $this->beta, 'Beta is away')->assertOk()->json('data');
        $this->assertSame([$this->ref($this->alpha), $this->ref($this->gamma), 1], [$data['assigned_manager'], $data['approval']['second_manager'], $data['approval']['current_level']]);
        $this->assertSame(['MANAGER_REASSIGNED', 2, $this->ref($this->beta), $this->ref($this->gamma), 'Beta is away'], $this->lastAssignment($data));
        $this->approve($this->alpha, $request, 1)->assertOk();

        // After: only the second level, back to Beta.
        $data = $this->assign($request, 2, $this->beta, $this->gamma, 'Beta is back')->assertOk()->json('data');
        $this->assertSame([$this->ref($this->alpha), $this->ref($this->beta), 2], [$data['assigned_manager'], $data['approval']['second_manager'], $data['approval']['current_level']]);
        $this->assertSame(['assign_second_manager'], $data['allowed_actions']);
        $this->assertSame(['MANAGER_REASSIGNED', 2, $this->ref($this->gamma), $this->ref($this->beta), 'Beta is back'], $this->lastAssignment($data));

        $this->assertNotYours($request, fn () => $this->approve($this->gamma, $request, 2));
        $this->approve($this->beta, $request, 2)->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame(['FORWARDED', 'MANAGER_REASSIGNED', 'LEVEL_1_APPROVED', 'MANAGER_REASSIGNED', 'APPROVED'], array_column($this->trail($request), 0));
        $this->assertSame([null, 2, 1, 2, 2], array_column($this->trail($request), 1));
    }

    public function test_level_1_is_frozen_once_it_has_approved(): void
    {
        $request = $this->atLevel2();
        $frozen = [...self::PENDING, 'current_approval_level' => 2];

        // Even with everything else wrong too: a stale expected Manager, the other level's Manager, no Manager at all.
        foreach ([[$this->gamma, $this->alpha], [$this->gamma, $this->beta], [$this->beta, $this->alpha], [$this->alpha, $this->alpha], [$this->owner, null]] as [$to, $expected]) {
            $this->assertConflict($request, fn () => $this->assign($request, 1, $to, $expected), 'APPROVAL_LEVEL_CHANGED', $frozen);
        }
        $this->assertSame($this->ref($this->alpha), $this->detail($this->procurement, $request)['assigned_manager']);
    }

    public function test_the_two_managers_stay_distinct(): void
    {
        $level1 = $this->atLevel1();
        $level2 = $this->atLevel2();
        $other = ['assigned_manager_id' => ['This Manager already has the other approval level.']];

        $this->assertInvalid($level1, fn () => $this->assign($level1, 1, $this->beta, $this->alpha), $other);
        $this->assertInvalid($level1, fn () => $this->assign($level1, 2, $this->alpha, $this->beta), $other);
        // The Manager who gave the first approval cannot give the second one.
        $this->assertInvalid($level2, fn () => $this->assign($level2, 2, $this->alpha, $this->beta), $other);

        $already = ['assigned_manager_id' => ['This Manager is already assigned.']];
        $this->assertInvalid($level1, fn () => $this->assign($level1, 1, $this->alpha, $this->alpha), $already);
        $this->assertInvalid($level1, fn () => $this->assign($level1, 2, $this->beta, $this->beta), $already);

        foreach ([1, 2] as $level) {
            $this->assertInvalid($level1, fn () => $this->assign($level1, $level, $this->owner, $level === 1 ? $this->alpha : $this->beta), [
                'assigned_manager_id' => ['The selected user is not a Manager.'],
            ]);
        }
    }

    public function test_the_expected_manager_is_the_one_of_the_named_level(): void
    {
        $request = $this->atLevel1();

        // Each is a current Manager, of the other level.
        $this->assertConflict($request, fn () => $this->assign($request, 1, $this->gamma, $this->beta), 'ASSIGNMENT_CHANGED', self::PENDING);
        $this->assertConflict($request, fn () => $this->assign($request, 2, $this->gamma, $this->alpha), 'ASSIGNMENT_CHANGED', self::PENDING);
        $this->assertConflict($request, fn () => $this->assign($request, 2, $this->gamma, null), 'ASSIGNMENT_CHANGED', self::PENDING);

        // Before the checks on the new Manager.
        $this->assign($request, 2, $this->gamma, $this->beta)->assertOk();
        $this->assertConflict($request, fn () => $this->assign($request, 2, $this->gamma, $this->beta), 'ASSIGNMENT_CHANGED', self::PENDING);
    }

    public function test_a_one_level_request_has_no_level_2_to_assign(): void
    {
        $request = $this->oneLevel();

        $this->assertInvalid($request, fn () => $this->assign($request, 2, $this->beta, null), ['level' => ['This request has one approval level.']]);
        // Naming a Manager who is not there is the stale-assignment conflict, checked first.
        $this->assertConflict($request, fn () => $this->assign($request, 2, $this->beta, $this->alpha), 'ASSIGNMENT_CHANGED', self::PENDING);

        $this->assign($request, 1, $this->beta, $this->alpha)->assertOk()->assertJsonPath('data.approval.levels', 1);
    }

    public function test_nothing_is_assigned_before_forwarding_or_after_the_decision(): void
    {
        $submitted = $this->quoted('10000.00');
        $approved = $this->atLevel2();
        $this->approve($this->beta, $approved, 2)->assertOk();
        $rejected = $this->atLevel1();
        $this->reject($this->alpha, $rejected, 1)->assertOk();

        foreach ([1, 2] as $level) {
            $this->assertConflict($submitted, fn () => $this->assign($submitted, $level, $this->gamma, null), 'NOT_PENDING_APPROVAL', ['current_status' => 'SUBMITTED']);
            $this->assertConflict($approved, fn () => $this->assign($approved, $level, $this->gamma, $level === 1 ? $this->alpha : $this->beta), 'REQUEST_FINAL', ['current_status' => 'APPROVED']);
            $this->assertConflict($rejected, fn () => $this->assign($rejected, $level, $this->gamma, $level === 1 ? $this->alpha : $this->beta), 'REQUEST_FINAL', ['current_status' => 'REJECTED']);
        }
    }

    public function test_the_level_is_required_and_1_or_2(): void
    {
        $request = $this->atLevel1();
        $before = $this->stored($request);
        $body = ['assigned_manager_id' => $this->gamma->id, 'expected_assigned_manager_id' => $this->alpha->id, 'reason' => 'R'];

        foreach ([$body, ...array_map(fn ($bad) => [...$body, 'level' => $bad], [null, 0, 3, 'x', 1.5])] as $sent) {
            $response = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/assignment", $sent);
            $this->assertApiError($response, 422, 'VALIDATION_FAILED');
            $this->assertSame(['level'], array_keys($response->json('errors')), json_encode($sent));
        }
        $this->assertSame($before, $this->stored($request), 'Nothing stored');
    }

    // --- Legacy requests (forwarded before v2.2) -----------------------------------------------------

    public function test_a_legacy_request_stays_one_level_whatever_its_amount(): void
    {
        $request = $this->legacy($this->alpha, '250000.00');

        $detail = $this->detail($this->procurement, $request);
        $this->assertSame(['levels' => 1, 'current_level' => 1, 'threshold' => null, 'second_manager' => null], $detail['approval']);
        $this->assertNull($detail['approval_policy']);
        $this->assertSame(['assign_manager'], $detail['allowed_actions']);
        $snapshot = $detail['history'][0]['forwarding_snapshot'];
        $this->assertSame([null, null, null], [$snapshot['approval_levels'], $snapshot['approval_threshold'], $snapshot['second_manager']]);

        // Reassigning does not re-apply the policy, and one approval is final.
        $this->assign($request, 1, $this->beta, $this->alpha)->assertOk()->assertJsonPath('data.approval.levels', 1);
        $this->assertInvalid($request, fn () => $this->assign($request, 2, $this->gamma, null), ['level' => ['This request has one approval level.']]);
        $this->approve($this->beta, $request, 1)->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertNull($this->approvalRow($request)['approval_threshold'], 'Still grandfathered');
    }

    public function test_a_legacy_request_without_a_manager_gets_its_first_one_at_level_1(): void
    {
        $request = $this->legacy(null);
        $this->assertNotYours($request, fn () => $this->approve($this->alpha, $request, 1));

        $data = $this->assign($request, 1, $this->alpha, null, 'First Manager')->assertOk()->json('data');

        $this->assertSame(['MANAGER_ASSIGNED', 1, null, $this->ref($this->alpha), 'First Manager'], $this->lastAssignment($data));
        $this->approve($this->alpha, $request, 1)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }

    public function test_an_old_decision_without_a_stored_level_is_returned_as_level_1(): void
    {
        $request = $this->legacy($this->alpha);
        DB::table('purchase_requests')->where('id', $request->id)->update(['status' => 'APPROVED']);
        DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => 'APPROVED', 'from_status' => 'PENDING_APPROVAL', 'to_status' => 'APPROVED',
            'actor_id' => $this->alpha->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'approval_level' => null,
        ]);

        $detail = $this->detail($this->procurement, $request);

        $this->assertSame(1, $detail['decision']['approval_level']);
        $this->assertSame([null, 1], array_column($detail['history'], 'approval_level'));
    }

    public function test_the_second_manager_cannot_be_deleted_while_on_record(): void
    {
        $this->atLevel1();

        try {
            DB::table('users')->where('id', $this->beta->id)->delete();
            $this->fail('The second Manager was deleted.');
        } catch (QueryException $e) {
            $this->assertSame(1451, $e->errorInfo[1]); // referenced by a foreign key (restrict)
        }
    }
}
