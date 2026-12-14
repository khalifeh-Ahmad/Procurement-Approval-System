<?php

namespace Tests\Feature\ApprovalLevels;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The approval-level constraints on their own. Rows are written with the query builder, bypassing
 * the actions, so only the database can refuse them. The two-level workflow does not exist yet: these
 * shapes are what it will be allowed to write.
 *
 * purchase_requests_approval_state, audit_entries_approval_level_shape, the widened
 * audit_entries_decision_shape and audit_entries_step_shape, and UNIQUE(purchase_request_id,
 * decision_level) next to the unchanged UNIQUE(purchase_request_id, step).
 */
class ApprovalLevelsBackstopTest extends TestCase
{
    use RefreshDatabase;

    private User $managerA;

    private User $managerB;

    private PurchaseRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->managerA = $this->manager();
        $this->managerB = $this->manager();
        $this->request = $this->requestIn(RequestStatus::PendingApproval, null, $this->managerA);
    }

    private function write(PurchaseRequest $request, array $columns): void
    {
        DB::table('purchase_requests')->where('id', $request->id)->update($columns);
    }

    /** The columns of a two-level request awaiting level 1. */
    private function twoLevels(array $overrides = []): array
    {
        return array_merge([
            'approval_levels' => 2,
            'current_approval_level' => 1,
            'approval_threshold' => '10000.00',
            'second_manager_id' => $this->managerB->id,
        ], $overrides);
    }

    /** A decision-shaped audit entry on the request, by managerA. */
    private function entry(string $event, array $overrides = []): callable
    {
        return fn () => DB::table('audit_entries')->insert(array_merge([
            'purchase_request_id' => $this->request->id,
            'event' => $event,
            'from_status' => 'PENDING_APPROVAL',
            'to_status' => $event === 'LEVEL_1_APPROVED' ? 'PENDING_APPROVAL' : $event,
            'actor_id' => $this->managerA->id,
            'actor_role' => 'MANAGER',
            'occurred_at' => now(),
            'note' => $event === 'REJECTED' ? 'No budget' : null,
            'approval_level' => $event === 'LEVEL_1_APPROVED' ? 1 : null,
        ], $overrides));
    }

    /** MySQL error number of the refused statement. */
    private function refusal(callable $write): int
    {
        try {
            $write();
        } catch (QueryException $e) {
            return $e->errorInfo[1];
        }

        $this->fail('The database accepted the row.');
    }

    private function entries(): array
    {
        return DB::table('audit_entries')->where('purchase_request_id', $this->request->id)->orderBy('id')
            ->get(['event', 'approval_level', 'step', 'decision_level'])->map(fn ($row) => (array) $row)->all();
    }

    // --- purchase_requests_approval_state ---------------------------------------------------------

    public function test_database_accepts_the_one_and_two_level_request_shapes(): void
    {
        $columns = fn () => (array) DB::table('purchase_requests')->where('id', $this->request->id)
            ->first(['status', 'approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id']);

        // Grandfathered: one level, no threshold (what every forward writes today).
        $this->assertSame(['status' => 'PENDING_APPROVAL', 'approval_levels' => 1, 'current_approval_level' => 1, 'approval_threshold' => null, 'second_manager_id' => null], $columns());

        // One level under a threshold (below it).
        $this->write($this->request, ['approval_threshold' => '10000.00']);

        // Two levels: awaiting level 1, then level 2, then decided.
        $this->write($this->request, $this->twoLevels());
        $this->write($this->request, ['current_approval_level' => 2]);
        $this->write($this->request, ['status' => 'APPROVED']);
        $this->assertSame(['status' => 'APPROVED', 'approval_levels' => 2, 'current_approval_level' => 2, 'approval_threshold' => '10000.00', 'second_manager_id' => $this->managerB->id], $columns());

        // Rejected at level 1 of two.
        $rejected = $this->requestIn(RequestStatus::PendingApproval, null, $this->managerA);
        $this->write($rejected, $this->twoLevels());
        $this->write($rejected, ['status' => 'REJECTED']);

        // A legacy request with no Manager stays valid as one level.
        $this->requestIn(RequestStatus::PendingApproval);
    }

    public function test_the_request_check_refuses_inconsistent_levels(): void
    {
        $cases = [
            'no levels' => ['approval_levels' => null],
            'no current level' => ['current_approval_level' => null],
            'zero levels' => ['approval_levels' => 0, 'current_approval_level' => 0],
            'three levels' => $this->twoLevels(['approval_levels' => 3]),
            'one level at level 2' => ['current_approval_level' => 2],
            'one level with a second Manager' => ['second_manager_id' => $this->managerB->id],
            'two levels without a threshold' => $this->twoLevels(['approval_threshold' => null]),
            'two levels without a second Manager' => $this->twoLevels(['second_manager_id' => null]),
            'two levels with the same Manager twice' => $this->twoLevels(['second_manager_id' => $this->managerA->id]),
            'two levels without a level-1 Manager' => $this->twoLevels(['assigned_manager_id' => null]),
            'two levels at level 0' => $this->twoLevels(['current_approval_level' => 0]),
            'two levels at level 3' => $this->twoLevels(['current_approval_level' => 3]),
            'zero threshold' => ['approval_threshold' => '0.00'],
            'negative threshold' => ['approval_threshold' => '-1.00'],
            'APPROVED at level 1 of two' => $this->twoLevels(['status' => 'APPROVED']),
        ];

        $before = (array) DB::table('purchase_requests')->find($this->request->id);

        foreach ($cases as $case => $columns) {
            // 3819: check constraint violated.
            $this->assertSame(3819, $this->refusal(fn () => $this->write($this->request, $columns)), $case);
            $this->assertSame($before, (array) DB::table('purchase_requests')->find($this->request->id), "$case: row unchanged");
        }
    }

    public function test_a_request_that_was_not_forwarded_has_no_approval_levels(): void
    {
        foreach ([RequestStatus::Draft, RequestStatus::Submitted] as $status) {
            $request = $this->requestIn($status);

            foreach ([
                'levels' => ['approval_levels' => 1],
                'current level' => ['current_approval_level' => 1],
                'threshold' => ['approval_threshold' => '10000.00'],
                'second Manager' => ['second_manager_id' => $this->managerB->id],
            ] as $case => $columns) {
                $this->assertSame(3819, $this->refusal(fn () => $this->write($request, $columns)), "{$status->value} with a $case");
            }
        }

        // Nor can a forwarded request go back to SUBMITTED keeping its levels.
        $this->assertSame(3819, $this->refusal(fn () => $this->write($this->request, [
            'status' => 'SUBMITTED', 'selected_quotation_id' => null, 'recommendation_reason' => null, 'assigned_manager_id' => null,
        ])));
    }

    public function test_the_second_manager_must_be_an_existing_user(): void
    {
        // 1452: foreign key constraint fails.
        $this->assertSame(1452, $this->refusal(fn () => $this->write($this->request, $this->twoLevels(['second_manager_id' => 999999]))));
    }

    // --- Audit entries ------------------------------------------------------------------------------

    public function test_database_accepts_a_first_approval_then_a_level_2_decision(): void
    {
        $this->entry('LEVEL_1_APPROVED', ['note' => 'Fine from the team side'])();
        $this->entry('APPROVED', ['actor_id' => $this->managerB->id, 'approval_level' => 2])();

        $this->assertSame([
            ['event' => 'LEVEL_1_APPROVED', 'approval_level' => 1, 'step' => null, 'decision_level' => 1],
            ['event' => 'APPROVED', 'approval_level' => 2, 'step' => 3, 'decision_level' => 2],
        ], $this->entries());
    }

    public function test_a_decision_without_a_level_counts_as_level_1(): void
    {
        // Entries written before approval levels existed have approval_level NULL.
        $this->entry('REJECTED')();

        $this->assertSame([['event' => 'REJECTED', 'approval_level' => null, 'step' => 3, 'decision_level' => 1]], $this->entries());

        // 1062: a first approval would be a second level-1 decision.
        $this->assertSame(1062, $this->refusal($this->entry('LEVEL_1_APPROVED')));
    }

    public function test_a_request_has_at_most_one_decision_per_level_and_one_final_decision(): void
    {
        $this->entry('LEVEL_1_APPROVED')();

        // 1062: duplicate key, on (purchase_request_id, decision_level) or (purchase_request_id, step).
        $cases = [
            'a second first approval' => $this->entry('LEVEL_1_APPROVED'),
            'a level-1 final approval after the first approval' => $this->entry('APPROVED', ['approval_level' => 1]),
            'a legacy-shaped (no level) rejection after the first approval' => $this->entry('REJECTED'),
        ];

        foreach ($cases as $case => $write) {
            $this->assertSame(1062, $this->refusal($write), $case);
        }

        $this->entry('REJECTED', ['actor_id' => $this->managerB->id, 'approval_level' => 2])();

        $this->assertSame(1062, $this->refusal($this->entry('APPROVED', ['approval_level' => 2])), 'a second level-2 decision');
        $this->assertCount(2, $this->entries());
    }

    public function test_the_audit_checks_refuse_malformed_level_entries(): void
    {
        $cases = [
            'first approval at level 2' => ['LEVEL_1_APPROVED', ['approval_level' => 2]],
            'first approval without a level' => ['LEVEL_1_APPROVED', ['approval_level' => null]],
            'first approval that ends the request' => ['LEVEL_1_APPROVED', ['to_status' => 'APPROVED']],
            'first approval from SUBMITTED' => ['LEVEL_1_APPROVED', ['from_status' => 'SUBMITTED']],
            'first approval from nothing' => ['LEVEL_1_APPROVED', ['from_status' => null]],
            'first approval by Procurement' => ['LEVEL_1_APPROVED', ['actor_role' => 'PROCUREMENT']],
            'first approval with restricted details' => ['LEVEL_1_APPROVED', ['restricted_details' => json_encode(['reason' => 'x'])]],
            'first approval carrying a Manager' => ['LEVEL_1_APPROVED', ['assigned_manager_id' => $this->managerB->id]],
            'decision at level 3' => ['APPROVED', ['approval_level' => 3]],
            'decision at level 0' => ['REJECTED', ['approval_level' => 0]],
            'level-2 rejection without a reason' => ['REJECTED', ['approval_level' => 2, 'note' => ' ']],
            'level on CREATED' => ['CREATED', ['from_status' => null, 'to_status' => 'DRAFT', 'actor_role' => 'EMPLOYEE', 'approval_level' => 1]],
            'level on SUBMITTED' => ['SUBMITTED', ['from_status' => 'DRAFT', 'to_status' => 'SUBMITTED', 'actor_role' => 'EMPLOYEE', 'approval_level' => 1]],
            'level on FORWARDED' => ['FORWARDED', ['from_status' => 'SUBMITTED', 'to_status' => 'PENDING_APPROVAL', 'actor_role' => 'PROCUREMENT', 'restricted_details' => json_encode(['supplier_name' => 'A']), 'approval_level' => 1]],
            'first assignment at level 2' => ['MANAGER_ASSIGNED', ['to_status' => 'PENDING_APPROVAL', 'actor_role' => 'PROCUREMENT', 'restricted_details' => json_encode(['reason' => 'x']), 'assigned_manager_id' => $this->managerB->id, 'approval_level' => 2]],
        ];

        foreach ($cases as $case => [$event, $overrides]) {
            // 3819: check constraint violated.
            $this->assertSame(3819, $this->refusal($this->entry($event, $overrides)), $case);
            $this->assertSame([], $this->entries(), "$case: nothing stored");
        }
    }

    public function test_assignment_entries_carry_their_level(): void
    {
        $assignment = fn (string $event, ?int $previous, int $level) => $this->entry($event, [
            'actor_role' => 'PROCUREMENT', 'to_status' => 'PENDING_APPROVAL', 'note' => null,
            'restricted_details' => json_encode(['reason' => 'On leave']),
            'previous_manager_id' => $previous, 'assigned_manager_id' => $this->managerB->id, 'approval_level' => $level,
        ])();

        $assignment('MANAGER_ASSIGNED', null, 1);
        $assignment('MANAGER_REASSIGNED', $this->managerA->id, 1);
        $assignment('MANAGER_REASSIGNED', $this->managerA->id, 2);

        $this->assertSame([
            ['event' => 'MANAGER_ASSIGNED', 'approval_level' => 1, 'step' => null, 'decision_level' => null],
            ['event' => 'MANAGER_REASSIGNED', 'approval_level' => 1, 'step' => null, 'decision_level' => null],
            ['event' => 'MANAGER_REASSIGNED', 'approval_level' => 2, 'step' => null, 'decision_level' => null],
        ], $this->entries());
    }
}
