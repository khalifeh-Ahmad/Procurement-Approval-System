<?php

namespace Tests\Feature\Orders;

use App\Enums\AuditEvent;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /api/requests/{id}/order/cancellation/confirm: the order is CANCELLED and the full approved amount leaves the
 * budget the request was forwarded against, once. Who may, the input and every refusal are in AskAboutOrderTest, and
 * parallel calls in AskAboutOrderLockTest and BudgetCompetitionTest.
 */
class ConfirmCancellationTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->createPeople();
    }

    private function approvedAmount(PurchaseRequest $request): string
    {
        return DB::table('budgets')->where('id', $request->budget_id)->value('approved_amount');
    }

    /** How the request was approved, the released amount, and what is then approved and available in its budget of 9999999999.99. */
    public static function approvals(): array
    {
        return [
            'one level' => ['one level', '2950.00', '18400.55', '9999974099.44'],
            'two levels' => ['two levels', '18400.55', '2950.00', '9999989549.99'],
            'forwarded before budgets were used' => ['no budget', null, null, null],
        ];
    }

    #[DataProvider('approvals')]
    public function test_it_releases_the_full_amount_where_it_was_approved_and_changes_nothing_else(string $approval, ?string $released, ?string $left, ?string $available): void
    {
        // 2026: two approved requests, and a reservation of another one, in the same budget.
        [$oneLevel, $twoLevels] = [$this->approved(), $this->approvedTwice()];
        $this->oneLevel('7500.00');
        $old = $this->legacy($this->alpha);
        $this->approve($this->alpha, $old, 1)->assertOk();
        [$request, $approver, $otherManager] = match ($approval) {
            'one level' => [$oneLevel, $this->alpha, $this->beta],
            'two levels' => [$twoLevels, $this->beta, $this->alpha],
            'no budget' => [$old->refresh(), $this->alpha, $this->beta],
        };
        $order = $this->recorded($request);
        $asked = $this->ask('cancellation', $request, $order);

        // Confirmed in 2027, when the department has a budget for that year too, with the same amounts in it.
        $this->travelTo('2027-01-20 10:20:30');
        $this->approvedTwice();
        $thisYear = $this->approved()->budget_id;
        $this->assertNotSame($thisYear, $oneLevel->budget_id);
        $elsewhere = fn () => array_map(fn (string $path) => $this->actingAs($this->procurement)->getJson($path)->assertOk()->json(), ['/api/requests', '/api/overview']);
        $lists = $elsewhere();
        $before = $this->everything();
        $detail = $this->detail($this->procurement, $request);
        $this->travel(1)->hours();

        // What nobody asked for is ignored.
        $response = $this->about($approver, $request, 'cancellation/confirm', [
            'cancellation_request_id' => (string) $asked, 'reason' => 'Leaks', 'note' => 'Leaks', 'released_amount' => '1.00', 'budget_id' => $thisYear,
        ])->assertOk();

        // Stored: one entry, the order's status, and the figure of one budget. The request row, updated_at included, is as before.
        $after = $this->everything();
        $entry = array_pop($after['audit_entries']);
        $details = json_decode($entry['restricted_details'], true);
        ksort($details);
        $this->assertSame(['budget_id' => $request->budget_id, 'cancellation_request_id' => $asked, 'order_id' => $order, 'released_amount' => $released], $details);
        $this->assertSame($approval === 'no budget', $request->budget_id === null);
        unset($entry['restricted_details']);
        $this->assertEquals([
            'id' => $entry['id'], 'purchase_request_id' => $request->id, 'event' => 'ORDER_CANCELLED', 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor_id' => $approver->id, 'actor_role' => 'MANAGER', 'occurred_at' => '2027-01-20 11:20:30',
            'note' => null, 'step' => 4, 'approval_level' => null, 'previous_manager_id' => null, 'assigned_manager_id' => null,
            'first_assignment' => null, 'decision_level' => null,
        ], $entry);
        $expected = $before;
        $expected['purchase_orders'][array_search($order, array_column($before['purchase_orders'], 'id'), true)]['status'] = 'CANCELLED';
        if ($released !== null) {
            $row = &$expected['budgets'][array_search($request->budget_id, array_column($before['budgets'], 'id'), true)];
            $this->assertSame(['7500.00', '21350.55'], [$row['reserved_amount'], $row['approved_amount']]);
            $row = array_merge($row, ['approved_amount' => $left, 'updated_at' => '2027-01-20 11:20:30']);
            unset($row);
        }
        $this->assertSame($expected, $after);
        $this->assertBudgetsMatchTheirRequests();

        // Returned: the order stays, with the released figures, and nobody can do anything more.
        $changed = $detail;
        $changed['order'] = array_merge($detail['order'], ['status' => 'CANCELLED', 'unsettled_request' => null]);
        if ($released !== null) {
            $changed['budget'] = array_merge($detail['budget'], ['approved_amount' => $left, 'available_amount' => $available]);
        }
        $changed['history'][] = [
            'event' => 'ORDER_CANCELLED', 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor' => [...$this->ref($approver), 'role' => 'MANAGER'], 'occurred_at' => '2027-01-20T11:20:30Z', 'note' => null,
            'forwarding_snapshot' => null, 'assignment' => null, 'approval_level' => null,
            'order' => [
                'order_id' => $order, 'placed_on' => null, 'correction_request_id' => null, 'cancellation_request_id' => $asked,
                'replaces_request_id' => null, 'reason' => null, 'note' => null, 'released_amount' => $released,
            ],
        ];
        $changed['allowed_actions'] = [];
        $this->assertSame($changed, $response->json('data'));
        foreach ([$this->procurement, $approver, $otherManager, $this->gamma] as $user) {
            $this->assertSame($changed, $this->detail($user, $request), "As seen by $user->name");
        }
        $this->assertSame($lists, $elsewhere(), 'The lists do not change, and the approved value counts decisions');
    }

    public function test_after_declines_replacements_and_a_wrong_record_the_amount_is_released_once_at_the_confirmation(): void
    {
        $request = $this->approved();
        $kept = $this->approved(); // the same amount, in the same budget
        $entries = fn () => AuditEntry::query()->where('event', AuditEvent::OrderCancelled)->get();
        $refused = function (int $asked, string $code) use ($request): void {
            $before = $this->everything();
            $this->assertApiError($this->about($this->alpha, $request, 'cancellation/confirm', ['cancellation_request_id' => $asked]), 409, $code);
            $this->assertSame($before, $this->everything(), 'Nothing stored');
        };

        $wrong = $this->recorded($request);
        $replaced = $this->ask('cancellation', $request, $wrong);
        $correction = $this->ask('correction', $request, $wrong, $replaced);
        array_map(fn (int $id) => $refused($id, 'ORDER_CHANGED'), [$replaced, $correction]);
        $this->answer($this->alpha, $request, 'correction/confirm', $correction);
        array_map(fn (int $id) => $refused($id, 'NOT_ORDERED'), [$replaced, $correction]);

        $real = $this->recorded($request, $wrong);
        $declined = $this->ask('cancellation', $request, $real);
        $this->answer($this->alpha, $request, 'cancellation/decline', $declined);
        $refused($declined, 'ORDER_CHANGED');
        $asked = $this->ask('cancellation', $request, $real, $declined);
        array_map(fn (int $id) => $refused($id, 'ORDER_CHANGED'), [$replaced, $correction, $declined]);
        $this->assertSame(['5900.00', 0], [$this->approvedAmount($request), $entries()->count()], 'Held until the confirmation');
        $this->assertBudgetsMatchTheirRequests();

        $this->answer($this->alpha, $request, 'cancellation/confirm', $asked);
        $refused($asked, 'ORDER_FINAL');

        $this->assertSame('2950.00', $this->approvedAmount($request), 'Released once; the other request keeps its amount');
        $this->assertSame([[$real, $asked, '2950.00']], $entries()->map(fn (AuditEntry $entry) => array_map(
            fn (string $key) => $entry->restricted_details[$key], ['order_id', 'cancellation_request_id', 'released_amount'],
        ))->all());
        $this->assertSame([[$wrong, 'RECORDED_IN_ERROR'], [$real, 'CANCELLED']], DB::table('purchase_orders')->orderBy('id')->get()->map(fn (object $o) => [$o->id, $o->status])->all());
        $this->assertBudgetsMatchTheirRequests();
        $this->assertSame(['issue_order'], $this->detail($this->procurement, $kept)['allowed_actions']);
    }
}
