<?php

namespace Tests\Feature\Orders;

use App\Enums\AuditEvent;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Requests\EmployeeConfidentialityTest;
use Tests\TestCase;

/**
 * An Employee learns that an order was recorded as placed, by which role and when. Never the supplier, the amount,
 * the day it was placed, a correction or cancellation that is only asked for, or that a request is not tracked.
 */
class OrderConfidentialityTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** Every AuditEvent is in one of these two lists. A new one fails the test until somebody decides. */
    private const VISIBLE = [
        AuditEvent::Created, AuditEvent::Submitted, AuditEvent::Forwarded, AuditEvent::Level1Approved, AuditEvent::Approved, AuditEvent::Rejected,
        AuditEvent::ManagerAssigned, AuditEvent::ManagerReassigned,
        AuditEvent::OrderIssued, AuditEvent::OrderRecordedInError, AuditEvent::OrderClosed, AuditEvent::OrderCancelled,
    ];

    private const HIDDEN = [
        AuditEvent::OrderCorrectionRequested, AuditEvent::OrderCorrectionWithdrawn, AuditEvent::OrderCorrectionDeclined,
        AuditEvent::OrderCancellationRequested, AuditEvent::OrderCancellationWithdrawn, AuditEvent::OrderCancellationDeclined,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->createPeople();
    }

    /** @return array{detail: array, list: array} as the owner sees them, checked for staff-only keys, values and columns */
    private function employeeView(PurchaseRequest $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $detail = $this->actingAs($this->owner)->getJson("/api/requests/{$request->id}")->assertOk();
        $list = $this->actingAs($this->owner)->getJson('/api/requests')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        foreach ([$detail, $list] as $response) {
            $this->assertSame([], array_values(array_intersect(EmployeeConfidentialityTest::FORBIDDEN, $this->allKeys($response->json()))));
            foreach (['Confidential Supplier Ltd', '2950.00', '2026-12-14', 'Secret reason', 'Procurement P', 'Manager Alpha'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }
        foreach (['purchase_order', 'approved_before_orders', 'restricted_details', '`quotations`', '`users`'] as $name) {
            $this->assertStringNotContainsString($name, $sql);
        }

        return ['detail' => $detail->json(), 'list' => $list->json()];
    }

    /** Every action that leaves the order recorded, for both kinds, with $check after each one. The order is ISSUED before and after. */
    private function askDeclineAndReplace(PurchaseRequest $request, int $order, callable $check): void
    {
        foreach ([['correction', 'cancellation'], ['cancellation', 'correction']] as [$kind, $other]) {
            $asked = null;
            // Pending, replaced, replaced back, declined, asked again, declined, replaced, withdrawn.
            foreach ([$kind, $other, $kind, "$kind/decline", $kind, "$kind/decline", $other, "$other/withdraw"] as $path) {
                if (str_contains($path, '/')) {
                    $this->answer(str_ends_with($path, 'decline') ? $this->alpha : $this->procurement, $request, $path, $asked);
                } else {
                    $asked = $this->ask($path, $request, $order, $asked);
                }
                $check();
            }
        }
    }

    public function test_the_employee_sees_only_that_an_order_was_recorded(): void
    {
        $request = $this->approved();
        $before = $this->employeeView($request);
        $this->travelTo('2026-12-15 10:20:30');

        $this->record($request, ['placed_on' => '2026-12-14'])->assertCreated();

        // One more entry; everything else, updated_at included, is identical.
        $expected = $before;
        $expected['detail']['data']['history'][] = [
            'event' => 'ORDER_ISSUED', 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor_role' => 'PROCUREMENT', 'occurred_at' => '2026-12-15T10:20:30Z', 'note' => null,
        ];
        $this->assertSame($expected, $this->employeeView($request));
    }

    public function test_the_employee_sees_no_request_about_an_order_until_a_correction_is_confirmed(): void
    {
        $request = $this->approved();
        $order = $this->record($request, ['placed_on' => '2026-12-10'])->assertCreated()->json('data.order.id');
        $bytes = fn () => array_map(fn (string $path) => $this->actingAs($this->owner)->getJson($path)->assertOk()->getContent(), ["/api/requests/{$request->id}", '/api/requests']);
        $before = [$this->employeeView($request), $bytes()];
        // Each on a later day, so a changed updated_at would show.
        $unseen = function () use ($request, $bytes, $before): void {
            $this->assertSame($before, [$this->employeeView($request), $bytes()]);
            $this->travel(1)->days();
        };

        $unseen();
        $this->askDeclineAndReplace($request, $order, $unseen);
        $asked = $this->ask('correction', $request, $order);
        $unseen();
        $this->travelTo('2027-01-20 10:20:30');
        $this->answer($this->alpha, $request, 'correction/confirm', $asked);

        $expected = $before[0];
        $expected['detail']['data']['history'][] = [
            'event' => 'ORDER_RECORDED_IN_ERROR', 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor_role' => 'MANAGER', 'occurred_at' => '2027-01-20T10:20:30Z', 'note' => null,
        ];
        $this->assertSame($expected, $this->employeeView($request));
    }

    public function test_the_employee_is_not_told_that_a_request_is_not_tracked(): void
    {
        $request = $this->approved();
        $before = $this->employeeView($request);

        DB::table('purchase_requests')->where('id', $request->id)->update(['approved_before_orders' => true]);

        $this->assertSame($before, $this->employeeView($request));
        $this->assertArrayNotHasKey('approved_before_orders', $request->fresh()->toArray(), 'Never serialised by accident');
    }

    public function test_every_audit_event_is_classified_as_visible_or_hidden_for_employees(): void
    {
        $names = fn (array $events) => array_column($events, 'value');

        $this->assertEqualsCanonicalizing($names(AuditEvent::cases()), $names([...self::VISIBLE, ...self::HIDDEN]));
        $this->assertEqualsCanonicalizing($names(self::VISIBLE), $names(AuditEvent::VISIBLE_TO_EMPLOYEE));
    }

    public function test_hidden_order_events_never_reach_the_employee(): void
    {
        $request = $this->approved();
        $details = json_encode(['order_id' => 1, 'reason' => 'Secret reason', 'correction_request_id' => 1, 'cancellation_request_id' => 1]);
        $managers = [AuditEvent::OrderCorrectionDeclined, AuditEvent::OrderRecordedInError, AuditEvent::OrderCancellationDeclined, AuditEvent::OrderCancelled];
        $insert = fn (AuditEvent $event) => DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => $event->value, 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor_id' => $this->alpha->id, 'actor_role' => in_array($event, $managers, true) ? 'MANAGER' : 'PROCUREMENT',
            'occurred_at' => '2026-12-11 08:00:00', 'restricted_details' => $details,
        ]);
        $before = $this->employeeView($request);

        array_map($insert, self::HIDDEN);
        $this->assertSame($before, $this->employeeView($request));
        $this->assertCount(6, array_filter(array_column($this->detail($this->procurement, $request)['history'], 'order')), 'Staff see them');

        $expected = $before;
        // One ending per request, so ORDER_CLOSED stands for ORDER_CANCELLED too.
        foreach (['ORDER_ISSUED' => 'PROCUREMENT', 'ORDER_RECORDED_IN_ERROR' => 'MANAGER', 'ORDER_CLOSED' => 'PROCUREMENT'] as $event => $role) {
            $insert(AuditEvent::from($event));
            $expected['detail']['data']['history'][] = [
                'event' => $event, 'from_status' => 'APPROVED', 'to_status' => 'APPROVED', 'actor_role' => $role, 'occurred_at' => '2026-12-11T08:00:00Z', 'note' => null,
            ];
        }
        $this->assertSame($expected, $this->employeeView($request));
    }

    public function test_finance_sees_nothing_about_orders(): void
    {
        $request = $this->approved();
        $finance = $this->finance();
        $budgets = fn () => array_map(
            fn (string $path) => $this->actingAs($finance)->getJson($path)->assertOk()->json(),
            ['/api/budgets', "/api/budgets/{$request->budget_id}"],
        );
        $before = $budgets();

        $order = $this->record($request)->assertCreated()->json('data.order.id');
        $this->assertSame($before, $budgets());

        $this->askDeclineAndReplace($request, $order, fn () => $this->assertSame($before, $budgets()));
        $this->answer($this->alpha, $request, 'correction/confirm', $this->ask('correction', $request, $order));
        $this->assertSame($before, $budgets());
        foreach (['/api/requests', "/api/requests/{$request->id}"] as $path) {
            $this->assertApiError($this->actingAs($finance)->getJson($path), 403, 'FORBIDDEN_ROLE');
        }
    }
}
