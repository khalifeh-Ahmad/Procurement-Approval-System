<?php

namespace Tests\Feature\Assignment;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The assignment constraints on their own. Rows are written with the query builder, bypassing the
 * API and the actions' row lock and checks, so only the database can refuse them.
 *
 * audit_entries_assignment_shape, audit_entries_restricted_details_shape, audit_entries_step_shape,
 * UNIQUE(purchase_request_id, first_assignment), and purchase_requests_assignment_state. The
 * existing step guarantees (one CREATED/SUBMITTED/FORWARDED, one decision) still hold.
 */
class AssignmentBackstopTest extends TestCase
{
    use RefreshDatabase;

    private User $procurement;

    private User $managerA;

    private User $managerB;

    private PurchaseRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->procurement = $this->procurement();
        $this->managerA = $this->manager();
        $this->managerB = $this->manager();
        $this->request = $this->requestIn(RequestStatus::PendingApproval, null, $this->managerA);
    }

    private function entry(string $event, array $overrides = []): callable
    {
        $assignment = in_array($event, ['MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'], true);

        return fn () => DB::table('audit_entries')->insert(array_merge([
            'purchase_request_id' => $this->request->id,
            'event' => $event,
            'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'PENDING_APPROVAL',
            'actor_id' => $this->procurement->id,
            'actor_role' => 'PROCUREMENT',
            'occurred_at' => now(),
            'note' => null,
            'restricted_details' => $assignment ? json_encode(['reason' => 'On leave']) : null,
            'previous_manager_id' => $event === 'MANAGER_REASSIGNED' ? $this->managerA->id : null,
            'assigned_manager_id' => $assignment ? $this->managerB->id : null,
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

    private function entryCount(): int
    {
        return DB::table('audit_entries')->where('purchase_request_id', $this->request->id)->count();
    }

    public function test_database_accepts_the_valid_assignment_shapes_and_repeated_reassignments(): void
    {
        $this->entry('MANAGER_ASSIGNED', ['assigned_manager_id' => $this->managerA->id])();
        $this->entry('MANAGER_REASSIGNED')();
        $this->entry('MANAGER_REASSIGNED', ['previous_manager_id' => $this->managerB->id, 'assigned_manager_id' => $this->managerA->id])();

        $this->assertSame([null, null, null], DB::table('audit_entries')->where('purchase_request_id', $this->request->id)->orderBy('id')->pluck('step')->all());
    }

    public function test_the_assignment_shape_check_refuses_malformed_entries(): void
    {
        $cases = [
            'ASSIGNED without a Manager' => ['MANAGER_ASSIGNED', ['assigned_manager_id' => null]],
            'ASSIGNED with a previous Manager' => ['MANAGER_ASSIGNED', ['previous_manager_id' => 0]],
            'REASSIGNED without a previous Manager' => ['MANAGER_REASSIGNED', ['previous_manager_id' => null]],
            'REASSIGNED without a new Manager' => ['MANAGER_REASSIGNED', ['assigned_manager_id' => null]],
            'REASSIGNED to the same Manager' => ['MANAGER_REASSIGNED', ['assigned_manager_id' => 0]],
            'by a Manager' => ['MANAGER_REASSIGNED', ['actor_role' => 'MANAGER']],
            'from SUBMITTED' => ['MANAGER_REASSIGNED', ['from_status' => 'SUBMITTED']],
            'from nothing' => ['MANAGER_REASSIGNED', ['from_status' => null]],
            'to APPROVED' => ['MANAGER_REASSIGNED', ['to_status' => 'APPROVED']],
            'with an Employee-visible note' => ['MANAGER_REASSIGNED', ['note' => 'Alpha is on leave']],
            'without a reason' => ['MANAGER_REASSIGNED', ['restricted_details' => json_encode(['other' => 'x'])]],
            'with a blank reason' => ['MANAGER_REASSIGNED', ['restricted_details' => json_encode(['reason' => " \n\t"])]],
            'with a null reason' => ['MANAGER_REASSIGNED', ['restricted_details' => json_encode(['reason' => null])]],
            'with a non-string reason' => ['MANAGER_REASSIGNED', ['restricted_details' => json_encode(['reason' => 42])]],
            'SUBMITTED event carrying a Manager' => ['SUBMITTED', ['from_status' => 'DRAFT', 'to_status' => 'SUBMITTED', 'assigned_manager_id' => 0]],
            'APPROVED event carrying a previous Manager' => ['APPROVED', ['to_status' => 'APPROVED', 'actor_role' => 'MANAGER', 'previous_manager_id' => 0]],
        ];

        foreach ($cases as $case => [$event, $overrides]) {
            // 0 stands for "managerA", resolved here so the case table stays readable.
            $overrides = array_map(fn ($value) => $value === 0 ? $this->managerA->id : $value, $overrides);

            // 3819: check constraint violated.
            $this->assertSame(3819, $this->refusal($this->entry($event, $overrides)), $case);
            $this->assertSame(0, $this->entryCount(), "$case: nothing stored");
        }
    }

    public function test_an_assignment_event_needs_its_restricted_details_and_forwarded_still_needs_its_snapshot(): void
    {
        $this->assertSame(3819, $this->refusal($this->entry('MANAGER_ASSIGNED', ['restricted_details' => null])));
        $this->assertSame(3819, $this->refusal($this->entry('FORWARDED', ['from_status' => 'SUBMITTED'])), 'FORWARDED without a snapshot');
        $this->assertSame(3819, $this->refusal($this->entry('CREATED', ['from_status' => null, 'to_status' => 'DRAFT', 'restricted_details' => json_encode(['reason' => 'x'])])));
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_request_has_at_most_one_first_assignment(): void
    {
        $this->entry('MANAGER_ASSIGNED')();

        // 1062: duplicate key on (purchase_request_id, first_assignment).
        $this->assertSame(1062, $this->refusal($this->entry('MANAGER_ASSIGNED', ['assigned_manager_id' => $this->managerA->id])));
        $this->assertSame(1, $this->entryCount());
    }

    public function test_raw_sql_allows_one_manager_assigned_per_request_and_repeated_reassignments(): void
    {
        $insert = fn (string $event, ?int $previous, int $assigned) => fn () => DB::insert(
            'INSERT INTO audit_entries (purchase_request_id, event, from_status, to_status, actor_id, actor_role, occurred_at, restricted_details, previous_manager_id, assigned_manager_id)
             VALUES (?, ?, \'PENDING_APPROVAL\', \'PENDING_APPROVAL\', ?, \'PROCUREMENT\', NOW(), \'{"reason":"On leave"}\', ?, ?)',
            [$this->request->id, $event, $this->procurement->id, $previous, $assigned]
        );
        $a = $this->managerA->id;
        $b = $this->managerB->id;

        $insert('MANAGER_ASSIGNED', null, $a)();
        $insert('MANAGER_REASSIGNED', $a, $b)();
        $insert('MANAGER_REASSIGNED', $b, $a)();
        $insert('MANAGER_REASSIGNED', $a, $b)();

        // A second first assignment, to either Manager, even after reassignments: 1062 duplicate key.
        $this->assertSame(1062, $this->refusal($insert('MANAGER_ASSIGNED', null, $a)));
        $this->assertSame(1062, $this->refusal($insert('MANAGER_ASSIGNED', null, $b)));

        // The generated column cannot be written to dodge the index: 3105.
        $this->assertSame(3105, $this->refusal(fn () => DB::insert(
            'INSERT INTO audit_entries (purchase_request_id, event, from_status, to_status, actor_id, actor_role, occurred_at, restricted_details, assigned_manager_id, first_assignment)
             VALUES (?, \'MANAGER_ASSIGNED\', \'PENDING_APPROVAL\', \'PENDING_APPROVAL\', ?, \'PROCUREMENT\', NOW(), \'{"reason":"x"}\', ?, NULL)',
            [$this->request->id, $this->procurement->id, $a]
        )));
        $this->assertSame(3105, $this->refusal(fn () => DB::update(
            'UPDATE audit_entries SET first_assignment = NULL WHERE purchase_request_id = ?', [$this->request->id]
        )));

        $rows = DB::select('SELECT event, step, first_assignment FROM audit_entries WHERE purchase_request_id = ? ORDER BY id', [$this->request->id]);
        $this->assertSame(
            [['MANAGER_ASSIGNED', null, 1], ['MANAGER_REASSIGNED', null, null], ['MANAGER_REASSIGNED', null, null], ['MANAGER_REASSIGNED', null, null]],
            array_map(fn ($row) => [$row->event, $row->step, $row->first_assignment], $rows)
        );

        // The rule is per request: another legacy request may get its own first assignment.
        $other = $this->requestIn(RequestStatus::PendingApproval);
        DB::insert(
            'INSERT INTO audit_entries (purchase_request_id, event, from_status, to_status, actor_id, actor_role, occurred_at, restricted_details, assigned_manager_id)
             VALUES (?, \'MANAGER_ASSIGNED\', \'PENDING_APPROVAL\', \'PENDING_APPROVAL\', ?, \'PROCUREMENT\', NOW(), \'{"reason":"x"}\', ?)',
            [$other->id, $this->procurement->id, $a]
        );
        $this->assertSame(1, DB::table('audit_entries')->where('purchase_request_id', $other->id)->count());
    }

    public function test_the_workflow_steps_stay_unique_alongside_assignment_entries(): void
    {
        $this->entry('MANAGER_REASSIGNED')();
        $this->entry('APPROVED', ['to_status' => 'APPROVED', 'actor_role' => 'MANAGER', 'actor_id' => $this->managerB->id])();

        $this->assertSame(1062, $this->refusal($this->entry('REJECTED', ['to_status' => 'REJECTED', 'actor_role' => 'MANAGER', 'note' => 'No'])), 'A second decision');
        $this->assertSame(2, $this->entryCount());
    }

    public function test_a_request_before_forwarding_cannot_have_a_manager(): void
    {
        foreach ([RequestStatus::Draft, RequestStatus::Submitted] as $status) {
            $request = $this->requestIn($status);

            $this->assertSame(3819, $this->refusal(
                fn () => DB::table('purchase_requests')->where('id', $request->id)->update(['assigned_manager_id' => $this->managerA->id])
            ), $status->value);
            $this->assertNull(DB::table('purchase_requests')->where('id', $request->id)->value('assigned_manager_id'));
        }

        // A Manager cannot be deleted while assigned (FK restrict). 1451: row is referenced.
        $this->assertSame(1451, $this->refusal(fn () => DB::table('users')->where('id', $this->managerA->id)->delete()));
    }
}
