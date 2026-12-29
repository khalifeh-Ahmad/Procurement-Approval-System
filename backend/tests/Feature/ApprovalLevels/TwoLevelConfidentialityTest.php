<?php

namespace Tests\Feature\ApprovalLevels;

use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What an Employee learns about a two-level request: that there was a first approval, when, and its
 * comment. Never who, how many levels, the threshold, the amount, the supplier, the budget or the recommendation.
 */
class TwoLevelConfidentialityTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    private const DETAIL_KEYS = ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'];

    private const ROW_KEYS = ['id', 'title', 'status', 'currency', 'created_at', 'updated_at'];

    private const HISTORY_KEYS = ['event', 'from_status', 'to_status', 'actor_role', 'occurred_at', 'note'];

    private const SECRETS = [
        'Confidential Supplier Ltd', '18400.55', '10000.00', 'Secret recommendation text', 'Secret leave reason',
        'Manager Alpha', 'Manager Beta', 'Manager Gamma', 'Procurement P', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED',
        'level"', 'levels', 'threshold', 'policy', 'second_manager', 'budget',
    ];

    /** Columns no Employee query may name, and tables it may not read. */
    private const STAFF_SQL = [
        'approval_level', 'current_approval_level', 'approval_threshold', 'second_manager_id', 'decision_level',
        'assigned_manager_id', 'previous_manager_id', 'restricted_details', 'selected_quotation_id', 'recommendation_reason',
        '`quotations`', '`suppliers`', 'budget', 'approved_before_orders', 'purchase_orders',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    /** Reads detail and list as the owner, checks them and the SQL behind them, and returns the detail. */
    private function employeeView(PurchaseRequest $request, string $stage): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $detail = $this->actingAs($this->owner)->getJson("/api/requests/{$request->id}")->assertOk();
        $list = $this->actingAs($this->owner)->getJson('/api/requests')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $data = $detail->json('data');
        $this->assertSame(self::DETAIL_KEYS, array_keys($data), $stage);
        $this->assertSame(self::ROW_KEYS, array_keys($list->json('data.0')), $stage);
        foreach ($data['history'] as $entry) {
            $this->assertSame(self::HISTORY_KEYS, array_keys($entry), "$stage: {$entry['event']}");
        }
        $this->assertSame([], $data['allowed_actions'], $stage);

        foreach ([$detail, $list] as $response) {
            foreach (self::SECRETS as $secret) {
                // LEVEL_1_APPROVED is the one permitted mention; the search is case-sensitive.
                $this->assertStringNotContainsString($secret, $response->getContent(), $stage);
            }
        }

        $this->assertStringContainsString('purchase_requests', $sql, 'The log was recorded');
        $this->assertDoesNotMatchRegularExpression('/select \* from `(purchase_requests|audit_entries)`/', $sql, $stage);
        foreach (self::STAFF_SQL as $name) {
            $this->assertStringNotContainsString($name, $sql, $stage);
        }

        return $data;
    }

    public function test_the_employee_sees_the_first_approval_and_nothing_about_levels_at_any_stage(): void
    {
        $request = $this->atLevel1();
        $this->assertNull($this->employeeView($request, 'forwarded')['decision']);

        $this->assign($request, 1, $this->gamma, $this->alpha)->assertOk();
        $this->employeeView($request, 'level 1 reassigned');

        $this->approve($this->gamma, $request, 1, 'Fine, please order soon.')->assertOk();
        $data = $this->employeeView($request, 'first approval');
        $this->assertSame('PENDING_APPROVAL', $data['status']);
        $this->assertNull($data['decision'], 'A first approval is not a decision');
        $entry = end($data['history']);
        $this->assertSame([
            'event' => 'LEVEL_1_APPROVED', 'from_status' => 'PENDING_APPROVAL', 'to_status' => 'PENDING_APPROVAL',
            'actor_role' => 'MANAGER', 'occurred_at' => $entry['occurred_at'], 'note' => 'Fine, please order soon.',
        ], $entry);

        $this->assign($request, 2, $this->alpha, $this->beta)->assertOk();
        $data = $this->employeeView($request, 'level 2 reassigned');
        // Both levels' reassignments are the same generic event.
        $changes = array_values(array_filter($data['history'], fn (array $entry) => $entry['event'] === 'MANAGER_ASSIGNMENT_CHANGED'));
        $this->assertCount(2, $changes);
        unset($changes[0]['occurred_at'], $changes[1]['occurred_at']);
        $this->assertSame($changes[0], $changes[1]);
        $this->assertNull($changes[0]['note']);

        $this->approve($this->alpha, $request, 2, 'Approved, thanks.')->assertOk();
        $data = $this->employeeView($request, 'approved');
        $this->assertSame(['outcome', 'note', 'decided_at'], array_keys($data['decision']));
        $this->assertSame(['APPROVED', 'Approved, thanks.'], [$data['decision']['outcome'], $data['decision']['note']]);
        $this->assertSame(
            ['CREATED', 'SUBMITTED', 'FORWARDED', 'MANAGER_ASSIGNMENT_CHANGED', 'LEVEL_1_APPROVED', 'MANAGER_ASSIGNMENT_CHANGED', 'APPROVED'],
            array_column($data['history'], 'event'),
        );
    }

    public function test_the_employee_sees_both_rejection_outcomes_without_a_level(): void
    {
        $first = $this->atLevel1();
        $this->reject($this->alpha, $first, 1, 'Not this year')->assertOk();
        $data = $this->employeeView($first, 'rejected at level 1');
        $this->assertSame(['REJECTED', 'Not this year'], [$data['decision']['outcome'], $data['decision']['note']]);

        $second = $this->atLevel2();
        $this->reject($this->beta, $second, 2, 'Not this quarter')->assertOk();
        $data = $this->employeeView($second, 'rejected at level 2');
        $this->assertSame(['REJECTED', 'Not this quarter'], [$data['decision']['outcome'], $data['decision']['note']]);
        $this->assertContains('LEVEL_1_APPROVED', array_column($data['history'], 'event'));
    }

    public function test_until_the_first_approval_a_two_level_request_looks_like_any_other(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $one = $this->oneLevel();
        $two = $this->atLevel1();

        // Otherwise the Employee could tell that the amount reached the threshold.
        $comparable = function (PurchaseRequest $request) {
            $data = $this->employeeView($request, 'pending');
            unset($data['id'], $data['items'][0]['id']);

            return $data;
        };
        $this->assertSame($comparable($one), $comparable($two));
    }

    public function test_an_employee_cannot_decide_forward_or_assign(): void
    {
        $request = $this->atLevel1();
        $before = $this->stored($request);

        foreach (['approve', 'reject', 'forward', 'assignment'] as $action) {
            $this->assertApiError($this->actingAs($this->owner)->postJson("/api/requests/{$request->id}/$action", []), 403, 'FORBIDDEN_ROLE');
        }
        $this->assertSame($before, $this->stored($request));
    }
}
