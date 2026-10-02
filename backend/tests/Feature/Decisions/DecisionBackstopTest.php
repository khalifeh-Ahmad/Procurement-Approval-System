<?php

namespace Tests\Feature\Decisions;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The final-decision constraints on their own. Rows are written with the query builder, bypassing
 * the API and DecideRequest's row lock + state check, so only the database can refuse them.
 *
 * UNIQUE(purchase_request_id, step): at most one decision per request (APPROVED and REJECTED share
 * step 3). audit_entries_decision_shape: a decision goes PENDING_APPROVAL -> its own status, by a
 * MANAGER, and a REJECTED entry carries a non-blank reason.
 */
class DecisionBackstopTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->manager();
    }

    private function decision(PurchaseRequest $request, string $event, array $overrides = []): callable
    {
        return fn () => DB::table('audit_entries')->insert(array_merge([
            'purchase_request_id' => $request->id,
            'event' => $event,
            'from_status' => 'PENDING_APPROVAL',
            'to_status' => $event,
            'actor_id' => $this->manager->id,
            'actor_role' => 'MANAGER',
            'occurred_at' => now(),
            'note' => $event === 'REJECTED' ? 'Over budget' : null,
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

    private function assertCheckRefuses(string $event, array $overrides, string $case): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);

        // 3819: check constraint violated.
        $this->assertSame(3819, $this->refusal($this->decision($request, $event, $overrides)), $case);
        $this->assertSame(0, DB::table('audit_entries')->where('purchase_request_id', $request->id)->count(), "$case: nothing stored");
    }

    public function test_database_accepts_the_valid_decision_shapes(): void
    {
        $this->decision($this->requestIn(RequestStatus::Approved), 'APPROVED')();
        $this->decision($this->requestIn(RequestStatus::Approved), 'APPROVED', ['note' => 'OK for Q4'])();
        $this->decision($this->requestIn(RequestStatus::Rejected), 'REJECTED', ['note' => "Over budget\n"])();

        $this->assertSame(3, DB::table('audit_entries')->whereIn('event', ['APPROVED', 'REJECTED'])->count());
    }

    public function test_database_refuses_a_second_decision_either_way(): void
    {
        foreach ([['APPROVED', 'APPROVED'], ['APPROVED', 'REJECTED'], ['REJECTED', 'REJECTED'], ['REJECTED', 'APPROVED']] as [$first, $second]) {
            $request = $this->requestIn(RequestStatus::PendingApproval);
            $this->decision($request, $first)();

            // 1062: duplicate (purchase_request_id, step = 3).
            $this->assertSame(1062, $this->refusal($this->decision($request, $second)), "$first then $second");
            $this->assertSame([$first], DB::table('audit_entries')->where('purchase_request_id', $request->id)->pluck('event')->all());
        }
    }

    public function test_database_refuses_a_rejection_without_a_reason(): void
    {
        foreach ([[null, 'null'], ['', 'empty'], ['   ', 'spaces'], ["\t\n \r", 'tabs and newlines']] as [$note, $case]) {
            $this->assertCheckRefuses('REJECTED', ['note' => $note], "reason: $case");
        }
    }

    public function test_database_refuses_a_decision_that_does_not_come_from_pending_approval(): void
    {
        foreach (['APPROVED', 'REJECTED'] as $event) {
            foreach ([null, 'DRAFT', 'SUBMITTED', 'APPROVED', 'REJECTED'] as $from) {
                if ($from === $event) {
                    continue;
                }
                $this->assertCheckRefuses($event, ['from_status' => $from], "$event from ".($from ?? 'null'));
            }
        }
    }

    public function test_database_refuses_a_decision_whose_status_does_not_match_its_event(): void
    {
        foreach (['DRAFT', 'SUBMITTED', 'PENDING_APPROVAL', 'REJECTED'] as $to) {
            $this->assertCheckRefuses('APPROVED', ['to_status' => $to], "APPROVED to $to");
        }
        foreach (['DRAFT', 'SUBMITTED', 'PENDING_APPROVAL', 'APPROVED'] as $to) {
            $this->assertCheckRefuses('REJECTED', ['to_status' => $to], "REJECTED to $to");
        }
    }

    public function test_database_refuses_a_decision_by_another_role(): void
    {
        foreach (['APPROVED', 'REJECTED'] as $event) {
            foreach (['EMPLOYEE', 'PROCUREMENT'] as $role) {
                $this->assertCheckRefuses($event, ['actor_role' => $role], "$event by $role");
            }
        }
    }

    public function test_the_decision_shape_leaves_other_events_alone(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);

        // CREATED has a null from_status and SUBMITTED is by an EMPLOYEE: neither is a decision.
        foreach ([['CREATED', null, 'DRAFT'], ['SUBMITTED', 'DRAFT', 'SUBMITTED']] as [$event, $from, $to]) {
            DB::table('audit_entries')->insert([
                'purchase_request_id' => $request->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $owner->id, 'actor_role' => 'EMPLOYEE', 'occurred_at' => now(),
            ]);
        }

        $this->assertSame(2, DB::table('audit_entries')->where('purchase_request_id', $request->id)->count());
    }

    public function test_a_decided_request_keeps_its_selection_and_reason(): void
    {
        // purchase_requests_forwarding_state still applies after the decision.
        foreach ([RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);

            $this->assertSame(3819, $this->refusal(
                fn () => DB::table('purchase_requests')->where('id', $request->id)->update(['selected_quotation_id' => null, 'recommendation_reason' => null])
            ), $status->value);
        }
    }
}
