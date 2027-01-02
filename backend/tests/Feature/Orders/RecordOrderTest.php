<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/** POST /api/requests/{id}/order: what is stored, which input is refused, in what order the refusals come, and who may. */
class RecordOrderTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->createPeople();
    }

    /** Refused with this 409, and nothing is stored. */
    private function assertRefused(PurchaseRequest $request, array $body, string $code, array $details, string $case = ''): void
    {
        $before = $this->everything();
        $response = $this->assertApiError($this->record($request, $body), 409, $code);

        $this->assertSame($details, $response->json('details'), "$code $case");
        $this->assertSame($before, $this->everything(), "$code $case: nothing stored");
    }

    // --- Recording ------------------------------------------------------------------------------

    public function test_recording_stores_an_exact_copy_and_one_audit_entry_and_changes_nothing_else(): void
    {
        $request = $this->approved();
        $quotation = $request->selectedQuotation;
        $this->quotationOn($request, $this->supplier('Cheaper Ltd'), '1.00');
        // The quotation holds the name of its day; the order copies that, not today's.
        DB::table('suppliers')->where('id', $quotation->supplier_id)->update(['name' => 'Renamed Ltd']);
        $before = $this->everything();
        $detail = $this->detail($this->procurement, $request);
        $this->assertSame(['issue_order'], $detail['allowed_actions']);
        $this->assertSame([false, null, []], [$detail['approved_before_orders'], $detail['order'], $detail['orders_recorded_in_error']]);
        $elsewhere = fn () => array_map(fn (string $path) => $this->getJson($path)->assertOk()->json(), ['/api/requests', '/api/overview']);
        $lists = $elsewhere();
        $this->travelTo('2026-12-15 10:20:30');

        $response = $this->record($request, ['placed_on' => '2026-12-14'])->assertCreated();

        // Stored: the order, its lines and one entry.
        $after = $this->everything();
        $orders = $after['purchase_orders'];
        $id = $orders[0]['id'];
        $this->assertSame([[
            'id' => $id, 'purchase_request_id' => $request->id, 'quotation_id' => $quotation->id, 'supplier_id' => $quotation->supplier_id,
            'supplier_name' => 'Confidential Supplier Ltd', 'currency' => 'EUR', 'total_amount' => '2950.00', 'placed_on' => '2026-12-14',
            'status' => 'ISSUED', 'current_for_request_id' => $request->id,
        ]], $orders);
        $items = $request->items->all();
        $lines = $after['purchase_order_items'];
        $this->assertSame([
            ['id' => $lines[0]['id'], 'purchase_order_id' => $id, 'requested_item_id' => $items[0]->id, 'description' => 'Laptop', 'quantity' => 2, 'received_quantity' => null],
            ['id' => $lines[1]['id'], 'purchase_order_id' => $id, 'requested_item_id' => $items[1]->id, 'description' => 'Docking station', 'quantity' => 5, 'received_quantity' => null],
        ], $lines);
        $entry = array_pop($after['audit_entries']);
        $this->assertSame(
            [$request->id, 'ORDER_ISSUED', 'APPROVED', 'APPROVED', $this->procurement->id, 'PROCUREMENT', '2026-12-15 10:20:30', null, null],
            [$entry['purchase_request_id'], $entry['event'], $entry['from_status'], $entry['to_status'], $entry['actor_id'], $entry['actor_role'], $entry['occurred_at'], $entry['note'], $entry['step']],
        );
        $this->assertEquals(['order_id' => $id, 'placed_on' => '2026-12-14'], json_decode($entry['restricted_details'], true));

        // The request row (updated_at included), the budget and every other table are as before.
        $this->assertSame($before, array_merge($after, ['purchase_orders' => [], 'purchase_order_items' => []]));

        // Returned: the detail as before, but for the order, its history entry and the action.
        $data = $response->json('data');
        $this->assertSame([
            'id' => $id, 'status' => 'ISSUED', 'placed_on' => '2026-12-14', 'supplier_name' => 'Confidential Supplier Ltd',
            'total_amount' => '2950.00', 'currency' => 'EUR',
            'items' => [
                ['id' => $lines[0]['id'], 'description' => 'Laptop', 'quantity' => 2, 'received_quantity' => null],
                ['id' => $lines[1]['id'], 'description' => 'Docking station', 'quantity' => 5, 'received_quantity' => null],
            ],
            'unsettled_request' => null,
        ], $data['order']);
        $this->assertSame([...$detail['history'], [
            'event' => 'ORDER_ISSUED', 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
            'actor' => [...$this->ref($this->procurement), 'role' => 'PROCUREMENT'], 'occurred_at' => '2026-12-15T10:20:30Z', 'note' => null,
            'forwarding_snapshot' => null, 'assignment' => null, 'approval_level' => null,
            'order' => [
                'order_id' => $id, 'placed_on' => '2026-12-14', 'correction_request_id' => null, 'cancellation_request_id' => null,
                'replaces_request_id' => null, 'reason' => null, 'note' => null, 'released_amount' => null,
            ],
        ]], $data['history']);
        $this->assertSame(array_merge($detail, ['order' => $data['order'], 'history' => $data['history'], 'allowed_actions' => ['request_order_cancellation', 'request_order_correction']]), $data);
        $this->assertSame($data, $this->detail($this->procurement, $request));
        $this->assertSame(array_merge($data, ['allowed_actions' => []]), $this->detail($this->alpha, $request), 'A Manager sees the same');
        $this->actingAs($this->procurement);
        $this->assertSame($lists, $elsewhere(), 'Staff list and Overview');

        // Frozen: a later rename does not reach the order either.
        $this->patchJson("/api/suppliers/{$quotation->supplier_id}", ['name' => 'Renamed again Ltd'])->assertOk();
        $this->assertSame($data['order'], $this->detail($this->procurement, $request)['order']);
    }

    public function test_extra_fields_in_the_body_change_nothing(): void
    {
        $request = $this->approved();
        $other = $this->quotationOn($request, $this->supplier('Cheaper Ltd'), '1.00');

        $order = $this->record($request, [
            'supplier_id' => $other->supplier_id, 'supplier_name' => 'Cheaper Ltd', 'total_amount' => '1.00', 'currency' => 'USD', 'quotation_id' => $other->id,
            'status' => 'CLOSED', 'items' => [['id' => $request->items[0]->id, 'description' => 'Yacht', 'quantity' => 99, 'received_quantity' => 1]],
        ])->assertCreated()->json('data.order');

        $this->assertSame(['ISSUED', 'Confidential Supplier Ltd', '2950.00', 'EUR'], [$order['status'], $order['supplier_name'], $order['total_amount'], $order['currency']]);
        $this->assertSame([['Laptop', 2, null], ['Docking station', 5, null]], array_map(fn (array $item) => [$item['description'], $item['quantity'], $item['received_quantity']], $order['items']));
        $this->assertSame(
            [$request->selected_quotation_id, $request->selectedQuotation->supplier_id],
            array_values((array) DB::table('purchase_orders')->first(['quotation_id', 'supplier_id'])),
        );
    }

    // --- Input ----------------------------------------------------------------------------------

    public function test_each_field_is_validated(): void
    {
        $request = $this->approved();
        $this->travelTo('2026-12-15 10:00:00');
        $before = $this->everything();
        $valid = ['placed_on' => '2026-12-15', 'previous_order_id' => null];
        $url = "/api/requests/{$request->id}/order";

        $bodies = ['both missing' => [[], ['placed_on', 'previous_order_id']]];
        $bodies['placed_on missing'] = [['previous_order_id' => null], ['placed_on']];
        $bodies['previous_order_id missing'] = [['placed_on' => '2026-12-15'], ['previous_order_id']];
        foreach ([null, '', 'tomorrow', '15.12.2026', '2026-12-5', '2026-02-30', '2026-13-01', '2026-12-15T09:00:00Z', 20261215, ['2026-12-15'], '2026-12-16'] as $value) {
            $bodies['placed_on '.json_encode($value)] = [['placed_on' => $value] + $valid, ['placed_on']];
        }
        foreach ([0, -1, 'none', '1.5', 1.5, [1]] as $value) {
            $bodies['previous_order_id '.json_encode($value)] = [['previous_order_id' => $value] + $valid, ['previous_order_id']];
        }

        foreach ($bodies as $case => [$body, $fields]) {
            $response = $this->actingAs($this->procurement)->postJson($url, $body);
            $this->assertSame([422, 'VALIDATION_FAILED', $fields], [$response->status(), $response->json('code'), array_keys($response->json('errors') ?? [])], $case);
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');

        $this->record($request, $valid)->assertCreated()->assertJsonPath('data.order.placed_on', '2026-12-15');
    }

    public function test_tomorrow_is_refused_and_today_accepted_by_the_utc_day(): void
    {
        $request = $this->approved();

        // Already the 16th in Germany.
        $this->travelTo('2026-12-15 23:59:59');
        $this->assertInvalid($request, fn () => $this->record($request, ['placed_on' => '2026-12-16']), ['placed_on' => ['The date must not be after today (UTC).']]);

        $this->travelTo('2026-12-16 00:00:00');
        $this->record($request, ['placed_on' => '2026-12-16'])->assertCreated();
    }

    public function test_the_day_before_the_final_approval_is_refused(): void
    {
        $oneLevel = $this->approved();
        $twoLevels = $this->atLevel2(); // first approval on the 10th
        $this->travelTo('2026-12-12 00:30:00');
        $this->approve($this->beta, $twoLevels, 2)->assertOk();
        $this->travelTo('2026-12-15 10:00:00');
        $message = fn (string $day) => ['placed_on' => ["The date must not be earlier than the day of the final approval ($day, UTC)."]];

        $this->assertInvalid($oneLevel, fn () => $this->record($oneLevel, ['placed_on' => '2026-12-09']), $message('2026-12-10'));
        // The final approval counts, not the first one.
        foreach (['2026-12-10', '2026-12-11'] as $day) {
            $this->assertInvalid($twoLevels, fn () => $this->record($twoLevels, ['placed_on' => $day]), $message('2026-12-12'));
        }
        $this->assertDatabaseEmpty('purchase_orders');

        $this->record($twoLevels, ['placed_on' => '2026-12-12'])->assertCreated();
    }

    public function test_the_same_day_as_the_final_approval_is_accepted_whatever_the_time(): void
    {
        $this->travelTo('2026-12-10 23:59:59');
        $request = $this->approved();
        $this->travelTo('2026-12-11 08:00:00');

        $this->record($request, ['placed_on' => '2026-12-10'])->assertCreated()->assertJsonPath('data.order.placed_on', '2026-12-10');
    }

    // --- State: codes and their order --------------------------------------------------------------

    /** Wrong in every way that is checked after the shape, so the code shows which check came first. */
    private const ALL_WRONG = ['placed_on' => '2026-12-01', 'previous_order_id' => 999999];

    public function test_only_an_approved_request_can_have_an_order(): void
    {
        foreach ([RequestStatus::Submitted, RequestStatus::PendingApproval, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status, $this->owner, $status === RequestStatus::Submitted ? null : $this->alpha);

            // The shape comes before the state.
            $this->assertApiError($this->record($request, ['placed_on' => 'x']), 422, 'VALIDATION_FAILED');
            foreach ([[], self::ALL_WRONG] as $body) {
                $this->assertRefused($request, $body, 'REQUEST_NOT_APPROVED', ['current_status' => $status->value]);
            }
        }
    }

    public function test_a_request_approved_before_orders_is_not_tracked(): void
    {
        $request = $this->approved();
        DB::table('purchase_requests')->where('id', $request->id)->update(['approved_before_orders' => true]);

        $detail = $this->detail($this->procurement, $request);
        $this->assertSame([true, null, []], [$detail['approved_before_orders'], $detail['order'], $detail['allowed_actions']]);
        foreach ([[], self::ALL_WRONG] as $body) {
            $this->assertRefused($request, $body, 'ORDER_NOT_TRACKED', ['current_status' => 'APPROVED']);
        }

        // No action can produce this, but it shows that the marker is checked before the order.
        $this->insertOrder($request);
        $this->assertRefused($request, [], 'ORDER_NOT_TRACKED', ['current_status' => 'APPROVED']);
    }

    public function test_an_order_in_any_status_that_counts_blocks_another_one(): void
    {
        $request = $this->approved();
        $order = $this->record($request)->assertCreated()->json('data.order.id');
        $counting = array_filter(OrderStatus::cases(), fn (OrderStatus $status) => $status !== OrderStatus::RecordedInError);
        $asked = null;
        // How the order gets into each status, one after the other: through the API, or null where no endpoint writes it (and for ISSUED).
        $reach = [
            'CLOSED' => null, 'ISSUED' => null,
            'CORRECTION_REQUESTED' => 'correction', 'CORRECTION_DECLINED' => 'correction/decline',
            'CANCELLATION_REQUESTED' => 'cancellation', 'CANCELLATION_DECLINED' => 'cancellation/decline',
            'CANCELLED' => 'cancellation/confirm',
        ];
        $this->assertEqualsCanonicalizing(array_column($counting, 'value'), array_keys($reach));

        foreach ($reach as $status => $path) {
            if ($status === 'CANCELLED') {
                $asked = $this->ask('cancellation', $request, $order, $asked); // it was declined before
            }
            if ($path === null) {
                $this->setOrderStatus($order, $status);
            } elseif (str_contains($path, '/')) {
                $this->answer($this->alpha, $request, $path, $asked);
            } else {
                $asked = $this->ask($path, $request, $order, $asked);
            }

            // Also with the id of the order itself, as after a repeated send.
            foreach ([[], self::ALL_WRONG, ['previous_order_id' => $order]] as $body) {
                $this->assertRefused($request, $body, 'ORDER_EXISTS', ['current_status' => 'APPROVED', 'order_status' => $status], $status);
            }
            $detail = $this->detail($this->procurement, $request);
            $this->assertSame([$status, []], [$detail['order']['status'], $detail['orders_recorded_in_error']]);
            $this->assertNotContains('issue_order', $detail['allowed_actions']);
        }
    }

    public function test_after_a_record_confirmed_as_an_error_only_the_newest_one_is_accepted_as_previous(): void
    {
        $request = $this->approved();
        $other = $this->approved();
        $foreign = $this->record($other)->assertCreated()->json('data.order.id');
        $this->setOrderStatus($foreign, 'RECORDED_IN_ERROR');
        $changed = ['current_status' => 'APPROVED'];

        // Nothing was confirmed as an error here yet.
        $this->assertRefused($request, ['previous_order_id' => $foreign], 'ORDER_CHANGED', $changed);
        $first = $this->record($request)->assertCreated()->json('data.order.id');
        $this->setOrderStatus($first, 'RECORDED_IN_ERROR');
        $this->assertSame(['issue_order'], $this->detail($this->procurement, $request)['allowed_actions'], 'Offered again');
        $second = $this->record($request, ['previous_order_id' => $first])->assertCreated()->json('data.order.id');
        $this->setOrderStatus($second, 'RECORDED_IN_ERROR');

        foreach (['none' => null, 'an older one' => $first, 'of another request' => $foreign, 'unknown' => 999999] as $case => $id) {
            $this->assertRefused($request, ['previous_order_id' => $id], 'ORDER_CHANGED', $changed, $case);
            $this->assertRefused($request, ['previous_order_id' => $id, 'placed_on' => '2026-12-01'], 'ORDER_CHANGED', $changed, "$case, before the date check");
        }

        $data = $this->record($request, ['previous_order_id' => $second])->assertCreated()->json('data');
        $this->assertNotContains($data['order']['id'], [$first, $second]);
        $this->assertSame([['id' => $second, 'placed_on' => '2026-12-10'], ['id' => $first, 'placed_on' => '2026-12-10']], $data['orders_recorded_in_error'], 'Newest first');
        $this->assertSame([$first, $second, $data['order']['id']], array_values(array_filter(array_map(fn (array $entry) => $entry['order']['order_id'] ?? null, $data['history']))));
        $this->assertSame(['request_order_cancellation', 'request_order_correction'], $data['allowed_actions']);
    }

    public function test_an_approved_request_without_its_approval_entry_is_a_plain_500_and_stores_nothing(): void
    {
        $request = $this->requestIn(RequestStatus::Approved, $this->owner, $this->alpha); // writes no audit entry
        $before = $this->everything();
        config(['app.debug' => false]);
        Exceptions::fake();

        $response = $this->record($request)->assertStatus(500);

        // No request id, no exception, no trace.
        $this->assertSame(['message' => 'Server Error'], $response->json());
        Exceptions::assertReported(LogicException::class);
        $this->assertSame($before, $this->everything());
    }

    // --- Who ------------------------------------------------------------------------------------

    public function test_only_procurement_may_record_and_the_role_is_decided_first(): void
    {
        $approved = $this->approved();
        $draft = $this->draftFor($this->owner);
        $before = $this->everything();
        $urls = array_map(fn (int $id) => "/api/requests/$id/order", [$approved->id, $draft->id, 999999]);
        $bodies = [['placed_on' => '2026-12-10', 'previous_order_id' => null], ['placed_on' => 'x']];

        // Alpha approved the request; the owner owns it.
        $forbidden = ['code' => 'FORBIDDEN_ROLE', 'message' => 'Your role cannot perform this action.'];
        foreach ([$this->owner, $this->alpha, $this->gamma, $this->finance()] as $user) {
            foreach ($urls as $url) {
                foreach ($bodies as $body) {
                    $this->assertSame($forbidden, $this->actingAs($user)->postJson($url, $body)->assertStatus(403)->json(), "{$user->role->value} $url");
                }
            }
        }
        // A request Procurement cannot see is a 404, before the input is considered.
        foreach ([$draft->id, 999999, 'abc'] as $id) {
            foreach ($bodies as $body) {
                $this->assertApiError($this->actingAs($this->procurement)->postJson("/api/requests/$id/order", $body), 404, 'NOT_FOUND');
            }
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    public function test_recording_needs_a_login(): void
    {
        $request = $this->requestIn(RequestStatus::Approved);

        $this->assertApiError($this->postJson("/api/requests/{$request->id}/order", ['placed_on' => '2026-12-10', 'previous_order_id' => null]), 401, 'UNAUTHENTICATED');
        $this->assertDatabaseEmpty('purchase_orders');
    }

    // --- Atomicity ------------------------------------------------------------------------------

    public function test_a_failing_audit_write_leaves_no_order_and_no_line(): void
    {
        $request = $this->approved();
        $before = $this->everything();
        $inside = null;
        AuditEntry::creating(function () use (&$inside) {
            $inside = [DB::table('purchase_orders')->count(), DB::table('purchase_order_items')->count()];
            throw new RuntimeException('simulated audit failure');
        });
        Exceptions::fake();

        $this->record($request)->assertStatus(500);

        $this->assertSame([1, 2], $inside, 'They had been written');
        $this->assertSame($before, $this->everything());
    }

    public function test_a_failing_line_write_leaves_no_order_and_no_entry(): void
    {
        $request = $this->approved();
        $before = $this->everything();
        $inside = null;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inside) {
            if (str_starts_with($sql, 'insert into `purchase_order_items`')) {
                $inside = DB::table('purchase_orders')->count();
                throw new RuntimeException('simulated line failure');
            }
        });
        Exceptions::fake();

        $this->record($request)->assertStatus(500);

        $this->assertSame(1, $inside, 'The order had been written');
        $this->assertSame($before, $this->everything());
    }
}
