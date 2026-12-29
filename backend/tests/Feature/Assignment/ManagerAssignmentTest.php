<?php

namespace Tests\Feature\Assignment;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * v2: one responsible Manager per forwarded request, here with one approval level throughout.
 *   - Procurement chooses the Manager when forwarding (any MANAGER user).
 *   - Every Manager sees every non-draft request; only the assigned one may decide (403
 *     NOT_ASSIGNED_MANAGER, after the state checks).
 *   - Only Procurement changes the Manager of a PENDING_APPROVAL request, with a reason:
 *     MANAGER_ASSIGNED for a legacy request without one, MANAGER_REASSIGNED otherwise.
 */
class ManagerAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $procurement;

    private User $managerA;

    private User $managerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->employee();
        $this->procurement = $this->procurement();
        $this->managerA = User::factory()->manager()->create(['name' => 'Manager Alpha']);
        $this->managerB = User::factory()->manager()->create(['name' => 'Manager Beta']);
    }

    /** A SUBMITTED request with history and one quotation (revision 1), through the API. */
    private function submittedWithQuotation(): array
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $this->budgetFor($request);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $this->owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $this->owner);

        $quotationId = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $this->supplier()->id, 'total_amount' => '100.00', 'currency' => 'EUR',
        ])->assertCreated()->json('data.quotations.0.id');

        return [$request, $quotationId];
    }

    private function forwardTo(?int $managerId, ?PurchaseRequest &$request = null): TestResponse
    {
        [$request, $quotationId] = $this->submittedWithQuotation();

        return $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/forward", array_filter([
            'selected_quotation_id' => $quotationId,
            'recommendation_reason' => 'Only offer',
            'expected_quotation_revision' => 1,
            'assigned_manager_id' => $managerId,
        ], fn ($value) => $value !== null) + ['second_manager_id' => null]);
    }

    private function pendingFor(User $manager): PurchaseRequest
    {
        $this->forwardTo($manager->id, $request)->assertOk();

        return $request->fresh();
    }

    /** At level 1, the only level of these requests. */
    private function assign(PurchaseRequest $request, array $body, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->procurement)->postJson("/api/requests/{$request->id}/assignment", $body + ['level' => 1]);
    }

    private function decide(PurchaseRequest $request, User $manager, string $decision = 'approve'): TestResponse
    {
        return $this->actingAs($manager)->postJson(
            "/api/requests/{$request->id}/$decision",
            ($decision === 'approve' ? ['comment' => 'OK'] : ['reason' => 'No budget']) + ['expected_approval_level' => 1],
        );
    }

    private function stored(PurchaseRequest $request): array
    {
        return [
            'request' => (array) DB::table('purchase_requests')->find($request->id),
            'audit' => DB::table('audit_entries')->where('purchase_request_id', $request->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    // --- Forwarding chooses the Manager -----------------------------------------------------------

    public function test_forwarding_requires_an_existing_manager_and_stores_nothing_otherwise(): void
    {
        $cases = [
            'missing' => [null, 'The assigned manager id field is required.'],
            'not an integer' => ['abc', 'The assigned manager id field must be an integer.'],
            'unknown user' => [999999, 'The selected user is not a Manager.'],
            'an Employee' => [$this->owner->id, 'The selected user is not a Manager.'],
            'Procurement' => [$this->procurement->id, 'The selected user is not a Manager.'],
        ];

        foreach ($cases as $case => [$value, $message]) {
            $response = $this->forwardTo(null, $request);
            $before = $this->stored($request);
            $body = ['selected_quotation_id' => $request->quotations()->value('id'), 'recommendation_reason' => 'Only offer', 'expected_quotation_revision' => 1, 'second_manager_id' => null];
            if ($value !== null) {
                $body['assigned_manager_id'] = $value;
            }

            $response = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/forward", $body);

            $this->assertApiError($response, 422, 'VALIDATION_FAILED');
            $this->assertSame([$message], $response->json('errors.assigned_manager_id'), $case);
            $this->assertSame($before, $this->stored($request), "$case: nothing stored");
            $this->assertSame('SUBMITTED', $before['request']['status']);
        }
    }

    public function test_the_forwarded_snapshot_keeps_the_manager_chosen_then_while_the_request_holds_the_current_one(): void
    {
        $request = $this->pendingFor($this->managerA);

        $this->assign($request, ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => 'Alpha on leave'])->assertOk();

        $data = $this->actingAs($this->procurement)->getJson("/api/requests/{$request->id}")->assertOk()->json('data');
        $this->assertSame(['id' => $this->managerB->id, 'name' => 'Manager Beta'], $data['assigned_manager']);
        $this->assertSame(['id' => $this->managerA->id, 'name' => 'Manager Alpha'], $data['history'][2]['forwarding_snapshot']['assigned_manager']);
        $this->assertSame(
            ['assigned_manager_id' => $this->managerA->id, 'assigned_manager_name' => 'Manager Alpha'],
            array_intersect_key(AuditEntry::query()->where('purchase_request_id', $request->id)->where('event', 'FORWARDED')->sole()->restricted_details, array_flip(['assigned_manager_id', 'assigned_manager_name'])),
        );
    }

    public function test_procurement_lists_the_managers_and_no_one_else_may(): void
    {
        $this->actingAs($this->procurement)->getJson('/api/managers')->assertOk()->assertExactJson(['data' => [
            ['id' => $this->managerA->id, 'name' => 'Manager Alpha'],
            ['id' => $this->managerB->id, 'name' => 'Manager Beta'],
        ]]);

        foreach ([$this->owner, $this->managerA] as $user) {
            $this->assertApiError($this->actingAs($user)->getJson('/api/managers'), 403, 'FORBIDDEN_ROLE');
        }
    }

    // --- Visibility is not permission -------------------------------------------------------------

    public function test_every_manager_sees_the_request_but_only_the_assigned_one_may_decide(): void
    {
        $request = $this->pendingFor($this->managerA);

        $other = $this->actingAs($this->managerB)->getJson("/api/requests/{$request->id}")->assertOk();
        $other->assertJsonPath('data.assigned_manager.name', 'Manager Alpha')->assertJsonPath('data.allowed_actions', []);
        $this->actingAs($this->managerA)->getJson("/api/requests/{$request->id}")->assertJsonPath('data.allowed_actions', ['approve', 'reject']);

        $before = $this->stored($request);
        foreach (['approve', 'reject'] as $decision) {
            $response = $this->decide($request, $this->managerB, $decision);
            $this->assertApiError($response, 403, 'NOT_ASSIGNED_MANAGER')->assertJsonMissingPath('details');
            $this->assertSame($before, $this->stored($request), "$decision by another Manager: nothing stored");
        }

        $this->decide($request, $this->managerA, 'reject')->assertOk()->assertJsonPath('data.status', 'REJECTED');
    }

    public function test_the_state_conflict_comes_before_the_assignment_check(): void
    {
        $decided = $this->pendingFor($this->managerA);
        $this->decide($decided, $this->managerA)->assertOk();
        [$submitted] = $this->submittedWithQuotation();

        // Another Manager sees the same 409 as the assigned one would: the request moved on.
        $this->assertApiError($this->decide($decided, $this->managerB), 409, 'ALREADY_DECIDED')->assertJsonPath('details.current_status', 'APPROVED');
        $this->assertApiError($this->decide($submitted, $this->managerB), 409, 'NOT_PENDING_APPROVAL');
        // The role is still decided first, without loading the request.
        $this->assertApiError($this->decide($decided, $this->procurement), 403, 'FORBIDDEN_ROLE');
    }

    public function test_the_manager_inbox_lists_requests_assigned_to_the_caller(): void
    {
        $mine = $this->pendingFor($this->managerA);
        $theirs = $this->pendingFor($this->managerB);
        $legacy = $this->requestIn(RequestStatus::PendingApproval, $this->owner);

        $ids = fn (User $user, string $query) => array_column($this->actingAs($user)->getJson("/api/requests?$query")->assertOk()->json('data'), 'id');

        $this->assertSame([$mine->id], $ids($this->managerA, 'status=PENDING_APPROVAL&assigned_to=me'));
        $this->assertSame([$theirs->id], $ids($this->managerB, 'status=PENDING_APPROVAL&assigned_to=me'));
        // Without the filter, every Manager still sees every pending request.
        $this->assertSame([$legacy->id, $theirs->id, $mine->id], $ids($this->managerA, 'status=PENDING_APPROVAL'));
        $this->assertSame([$legacy->id], $ids($this->procurement, 'status=PENDING_APPROVAL&assigned_to=none'));

        $row = collect($this->actingAs($this->managerA)->getJson('/api/requests')->json('data'))->firstWhere('id', $theirs->id);
        $this->assertSame(['id' => $this->managerB->id, 'name' => 'Manager Beta'], $row['assigned_manager']);

        $this->assertApiError($this->actingAs($this->procurement)->getJson('/api/requests?assigned_to=me'), 422, 'VALIDATION_FAILED');
        $this->assertApiError($this->actingAs($this->owner)->getJson('/api/requests?assigned_to=none'), 422, 'VALIDATION_FAILED');
        $this->assertApiError($this->actingAs($this->managerA)->getJson('/api/requests?assigned_to=someone'), 422, 'VALIDATION_FAILED');
    }

    // --- Legacy requests (M2): blocked until Procurement assigns explicitly -----------------------

    public function test_a_legacy_request_cannot_be_decided_until_procurement_assigns_a_manager(): void
    {
        $legacy = $this->requestIn(RequestStatus::PendingApproval, $this->owner);

        $data = $this->actingAs($this->managerA)->getJson("/api/requests/{$legacy->id}")->assertOk()->json('data');
        $this->assertNull($data['assigned_manager']);
        $this->assertSame([], $data['allowed_actions']);
        $this->assertApiError($this->decide($legacy, $this->managerA), 403, 'NOT_ASSIGNED_MANAGER');
        $this->assertNull($legacy->fresh()->assigned_manager_id, 'Never assigned silently');

        $this->travelTo(now()->startOfSecond());
        $response = $this->assign($legacy, ['assigned_manager_id' => $this->managerA->id, 'expected_assigned_manager_id' => null, 'reason' => 'Legacy request: Alpha owns this budget'])->assertOk();

        $response->assertJsonPath('data.status', 'PENDING_APPROVAL')
            ->assertJsonPath('data.assigned_manager', ['id' => $this->managerA->id, 'name' => 'Manager Alpha'])
            ->assertJsonPath('data.allowed_actions', ['assign_manager']);
        $this->assertSame([
            'event' => 'MANAGER_ASSIGNED',
            'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'PENDING_APPROVAL',
            'actor' => ['id' => $this->procurement->id, 'name' => $this->procurement->name, 'role' => 'PROCUREMENT'],
            'occurred_at' => now()->utc()->toIso8601ZuluString(),
            'note' => null,
            'forwarding_snapshot' => null,
            'assignment' => [
                'previous_manager' => null,
                'assigned_manager' => ['id' => $this->managerA->id, 'name' => 'Manager Alpha'],
                'reason' => 'Legacy request: Alpha owns this budget',
            ],
            'approval_level' => 1,
            'order' => null,
        ], $response->json('data.history.0'));

        $this->decide($legacy, $this->managerA)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }

    // --- Reassignment -----------------------------------------------------------------------------

    public function test_procurement_reassigns_with_a_reason_and_the_previous_manager_loses_the_decision(): void
    {
        $request = $this->pendingFor($this->managerA);

        $response = $this->assign($request, ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => '  Alpha on leave until 3 Dec  '])->assertOk();

        $this->assertSame(['CREATED', 'SUBMITTED', 'FORWARDED', 'MANAGER_REASSIGNED'], array_column($response->json('data.history'), 'event'));
        $this->assertSame([
            'previous_manager' => ['id' => $this->managerA->id, 'name' => 'Manager Alpha'],
            'assigned_manager' => ['id' => $this->managerB->id, 'name' => 'Manager Beta'],
            'reason' => 'Alpha on leave until 3 Dec',
        ], $response->json('data.history.3.assignment'));

        $this->assertApiError($this->decide($request, $this->managerA), 403, 'NOT_ASSIGNED_MANAGER');
        $this->actingAs($this->managerA)->getJson("/api/requests/{$request->id}")->assertOk()->assertJsonPath('data.allowed_actions', []);
        $this->decide($request, $this->managerB, 'reject')->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $this->assertSame(['CREATED', 'SUBMITTED', 'FORWARDED', 'MANAGER_REASSIGNED', 'REJECTED'], AuditEntry::query()->where('purchase_request_id', $request->id)->orderBy('id')->pluck('event')->map->value->all());
    }

    public function test_a_request_may_be_reassigned_repeatedly_each_change_audited(): void
    {
        $request = $this->pendingFor($this->managerA);

        $this->assign($request, ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => 'Leave'])->assertOk();
        $this->assign($request, ['assigned_manager_id' => $this->managerA->id, 'expected_assigned_manager_id' => $this->managerB->id, 'reason' => 'Back'])->assertOk();

        $entries = DB::table('audit_entries')->where('purchase_request_id', $request->id)->where('event', 'MANAGER_REASSIGNED')->orderBy('id')->get();
        $this->assertSame([[$this->managerA->id, $this->managerB->id], [$this->managerB->id, $this->managerA->id]], $entries->map(fn ($e) => [$e->previous_manager_id, $e->assigned_manager_id])->all());
        $this->assertSame([null, null], $entries->pluck('step')->all());
        $this->assertSame($this->managerA->id, $request->fresh()->assigned_manager_id);
    }

    public function test_a_stale_expected_manager_is_assignment_changed_and_nothing_is_stored(): void
    {
        $assigned = $this->pendingFor($this->managerA);
        $legacy = $this->requestIn(RequestStatus::PendingApproval, $this->owner);

        $cases = [
            'expects someone else' => [$assigned, $this->managerB->id],
            'expects no Manager, but one is assigned' => [$assigned, null],
            'expects a Manager on a legacy request' => [$legacy, $this->managerA->id],
        ];

        foreach ($cases as $case => [$request, $expected]) {
            $before = $this->stored($request);
            $response = $this->assign($request, ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $expected, 'reason' => 'Leave']);

            $this->assertApiError($response, 409, 'ASSIGNMENT_CHANGED')->assertJsonPath('details', ['current_status' => 'PENDING_APPROVAL']);
            $this->assertSame($before, $this->stored($request), "$case: nothing stored");
        }
    }

    public function test_invalid_assignment_input_is_refused_and_nothing_is_stored(): void
    {
        $request = $this->pendingFor($this->managerA);
        $valid = ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => 'Leave'];

        $cases = [
            'no reason' => [array_diff_key($valid, ['reason' => 0]), 'reason'],
            'blank reason' => [['reason' => "  \n "] + $valid, 'reason'],
            'too long a reason' => [['reason' => str_repeat('a', 2001)] + $valid, 'reason'],
            'expected Manager not sent' => [array_diff_key($valid, ['expected_assigned_manager_id' => 0]), 'expected_assigned_manager_id'],
            'no Manager' => [array_diff_key($valid, ['assigned_manager_id' => 0]), 'assigned_manager_id'],
            'an Employee' => [['assigned_manager_id' => $this->owner->id] + $valid, 'assigned_manager_id'],
            'an unknown user' => [['assigned_manager_id' => 999999] + $valid, 'assigned_manager_id'],
            'the same Manager' => [['assigned_manager_id' => $this->managerA->id] + $valid, 'assigned_manager_id'],
        ];

        $before = $this->stored($request);
        foreach ($cases as $case => [$body, $field]) {
            $response = $this->assign($request, $body);
            $this->assertApiError($response, 422, 'VALIDATION_FAILED');
            $this->assertSame([$field], array_keys($response->json('errors')), $case);
            $this->assertSame($before, $this->stored($request), "$case: nothing stored");
        }
    }

    public function test_only_procurement_may_assign_and_only_while_pending_approval(): void
    {
        $request = $this->pendingFor($this->managerA);
        $body = ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => 'Leave'];

        // The assigned Manager cannot hand the request on, nor can anyone but Procurement.
        foreach ([$this->managerA, $this->managerB, $this->owner] as $user) {
            $this->assertApiError($this->assign($request, $body, $user), 403, 'FORBIDDEN_ROLE');
        }
        $this->assertApiError($this->assign($this->draftFor($this->owner), $body), 404, 'NOT_FOUND');

        [$submitted] = $this->submittedWithQuotation();
        $this->assertApiError($this->assign($submitted, $body), 409, 'NOT_PENDING_APPROVAL')->assertJsonPath('details', ['current_status' => 'SUBMITTED']);

        $this->decide($request, $this->managerA)->assertOk();
        $this->assertApiError($this->assign($request, $body), 409, 'REQUEST_FINAL')->assertJsonPath('details', ['current_status' => 'APPROVED']);

        $this->assertSame(0, DB::table('audit_entries')->whereIn('event', ['MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'])->count());
    }

    public function test_a_failing_audit_write_rolls_back_the_reassignment(): void
    {
        $request = $this->pendingFor($this->managerA);
        $before = $this->stored($request);

        AuditEntry::creating(fn () => throw new \RuntimeException('Audit store unavailable'));

        $this->withoutExceptionHandling();
        try {
            $this->assign($request, ['assigned_manager_id' => $this->managerB->id, 'expected_assigned_manager_id' => $this->managerA->id, 'reason' => 'Leave']);
            $this->fail('The reassignment did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Audit store unavailable', $e->getMessage());
        }

        $this->assertSame($before, $this->stored($request));
    }
}
