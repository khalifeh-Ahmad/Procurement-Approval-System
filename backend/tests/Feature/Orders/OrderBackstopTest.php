<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The order constraints on their own. Rows are written with the query builder, bypassing the action and its lock,
 * so only the database can refuse them. Each refusal must come from the constraint that is meant.
 */
class OrderBackstopTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** Role, and what restricted_details needs besides order_id. */
    private const EVENTS = [
        'ORDER_ISSUED' => ['PROCUREMENT', []],
        'ORDER_CORRECTION_REQUESTED' => ['PROCUREMENT', ['reason']],
        'ORDER_CORRECTION_WITHDRAWN' => ['PROCUREMENT', ['reason', 'correction_request_id']],
        'ORDER_CORRECTION_DECLINED' => ['MANAGER', ['reason', 'correction_request_id']],
        'ORDER_RECORDED_IN_ERROR' => ['MANAGER', ['correction_request_id']],
        'ORDER_CANCELLATION_REQUESTED' => ['PROCUREMENT', ['reason']],
        'ORDER_CANCELLATION_WITHDRAWN' => ['PROCUREMENT', ['reason', 'cancellation_request_id']],
        'ORDER_CANCELLATION_DECLINED' => ['MANAGER', ['reason', 'cancellation_request_id']],
        'ORDER_CANCELLED' => ['MANAGER', ['cancellation_request_id']],
        'ORDER_CLOSED' => ['PROCUREMENT', []],
    ];

    private PurchaseRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
        $this->request = $this->requestIn(RequestStatus::Approved, $this->owner, $this->alpha);
    }

    /**
     * $write is refused by this CHECK, foreign key or unique key. Where two constraints forbid the same thing, MySQL
     * names either one, depending on how the schema was built: then $constraint lists both.
     */
    private function assertRefusedBy(string|array $constraint, callable $write, string $case = ''): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertSame(1, preg_match('/(?:Check constraint \'|CONSTRAINT `|for key \'\w+\.)(\w+)/', $e->errorInfo[2], $match), "$case: {$e->errorInfo[2]}");
            $this->assertContains($match[1], (array) $constraint, $case);

            return;
        }

        $this->fail("The database accepted the row: $case");
    }

    // --- purchase_orders ------------------------------------------------------------------------

    public function test_an_order_must_copy_the_selected_quotation_of_its_own_request(): void
    {
        $unselected = $this->quotationOn($this->request, $this->supplier('Other Ltd'), '10.00');
        $foreign = $this->requestIn(RequestStatus::Approved, $this->owner);

        $this->assertRefusedBy('purchase_orders_selected_quotation_foreign', fn () => $this->insertOrder($this->request, ['quotation_id' => $unselected->id]), 'not selected');
        $this->assertRefusedBy('purchase_orders_selected_quotation_foreign', fn () => $this->insertOrder($this->request, ['quotation_id' => $foreign->selected_quotation_id]), 'of another request');
        foreach (['supplier_id' => $unselected->supplier_id, 'currency' => 'USD', 'total_amount' => '3099.99'] as $column => $wrong) {
            $this->assertRefusedBy('purchase_orders_terms_foreign', fn () => $this->insertOrder($this->request, [$column => $wrong]), $column);
        }

        $this->insertOrder($this->request);
        $this->assertDatabaseCount('purchase_orders', 1);
    }

    public function test_what_an_order_was_copied_from_can_no_longer_change(): void
    {
        $other = $this->quotationOn($this->request, $this->supplier('Other Ltd'), '10.00');
        $quotation = DB::table('quotations')->where('id', $this->request->selected_quotation_id);
        $request = DB::table('purchase_requests')->where('id', $this->request->id);
        // Before there is an order, the same changes are accepted.
        $quotation->clone()->update(['total_amount' => '3000.00']);
        $request->clone()->update(['selected_quotation_id' => $other->id]);
        $request->clone()->update(['selected_quotation_id' => $this->request->selected_quotation_id]);
        $this->insertOrder($this->request);

        foreach (['total_amount' => '3100.00', 'supplier_id' => $other->supplier_id] as $column => $value) {
            $this->assertRefusedBy('purchase_orders_terms_foreign', fn () => $quotation->clone()->update([$column => $value]), $column);
        }
        // Older keys forbid these two as well: the currency is the request's, and a selected quotation is never deleted.
        $this->assertRefusedBy(['purchase_orders_terms_foreign', 'quotations_request_currency_foreign'], fn () => $quotation->clone()->update(['currency' => 'USD']), 'currency');
        $this->assertRefusedBy(['purchase_orders_terms_foreign', 'purchase_requests_selected_quotation_foreign'], fn () => $quotation->clone()->delete(), 'delete');
        $this->assertRefusedBy('purchase_orders_selected_quotation_foreign', fn () => $request->clone()->update(['selected_quotation_id' => $other->id]), 'selection');

        // The unselected one is not affected.
        $this->assertSame(1, DB::table('quotations')->where('id', $other->id)->delete());
    }

    public function test_a_request_has_one_order_that_counts_and_any_number_recorded_in_error(): void
    {
        $key = 'purchase_orders_current_for_request_id_unique';
        $first = $this->insertOrder($this->request);
        $counting = array_filter(OrderStatus::cases(), fn (OrderStatus $status) => $status !== OrderStatus::RecordedInError);
        $this->assertCount(7, $counting);

        foreach ($counting as $status) {
            $this->setOrderStatus($first, $status->value);
            $this->assertRefusedBy($key, fn () => $this->insertOrder($this->request), "a second order while {$status->value}");
        }

        $this->setOrderStatus($first, 'RECORDED_IN_ERROR');
        $second = $this->insertOrder($this->request);
        $this->assertRefusedBy($key, fn () => $this->setOrderStatus($first, 'ISSUED'), 'the wrong record comes back');

        $this->setOrderStatus($second, 'RECORDED_IN_ERROR');
        $third = $this->insertOrder($this->request);
        $this->assertSame(
            [$first => null, $second => null, $third => $this->request->id],
            DB::table('purchase_orders')->orderBy('id')->pluck('current_for_request_id', 'id')->all(),
        );
        // Another request is not affected.
        $this->insertOrder($this->requestIn(RequestStatus::Approved, $this->owner));
    }

    // --- purchase_order_items -------------------------------------------------------------------

    public function test_order_lines_have_sound_quantities_one_line_per_item_and_keep_their_order(): void
    {
        $order = $this->insertOrder($this->request);
        $item = $this->request->items()->value('id');
        $second = $this->request->items()->create(['description' => 'Mouse', 'quantity' => 3])->id;
        $line = fn (array $overrides = []) => DB::table('purchase_order_items')->insert(array_merge([
            'purchase_order_id' => $order, 'requested_item_id' => $item, 'description' => 'Laptop', 'quantity' => 2, 'received_quantity' => null,
        ], $overrides));

        foreach ([['quantity' => 0], ['quantity' => 0, 'received_quantity' => 0], ['received_quantity' => 3]] as $wrong) {
            $this->assertRefusedBy('purchase_order_items_quantities', fn () => $line($wrong), json_encode($wrong));
        }
        $line();
        $line(['requested_item_id' => $second, 'quantity' => 1]);
        $this->assertRefusedBy('purchase_order_items_order_item_unique', fn () => $line(), 'the same item twice');

        $received = fn (int $quantity) => DB::table('purchase_order_items')->where('requested_item_id', $item)->update(['received_quantity' => $quantity]);
        $received(0);
        $received(2);
        $this->assertRefusedBy('purchase_order_items_quantities', fn () => $received(3), 'more than ordered');

        $this->assertRefusedBy('purchase_order_items_purchase_order_id_foreign', fn () => DB::table('purchase_orders')->delete(), 'an order with lines');
        $this->assertRefusedBy('purchase_order_items_requested_item_id_foreign', fn () => DB::table('requested_items')->where('id', $item)->delete(), 'an ordered item');
    }

    // --- purchase_requests.approved_before_orders -----------------------------------------------

    public function test_only_an_approved_request_can_be_marked(): void
    {
        $mark = fn (PurchaseRequest $request, array $also = []) => DB::table('purchase_requests')->where('id', $request->id)->update(['approved_before_orders' => true] + $also);

        foreach (RequestStatus::cases() as $status) {
            if ($status !== RequestStatus::Approved) {
                $request = $this->requestIn($status, $this->owner);
                $this->assertRefusedBy('purchase_requests_approved_before_orders', fn () => $mark($request), $status->value);
            }
        }

        $this->assertSame(1, $mark($this->request));
        $this->assertRefusedBy('purchase_requests_approved_before_orders', fn () => $mark($this->request, ['status' => 'REJECTED']), 'a marked request');
    }

    // --- audit_entries --------------------------------------------------------------------------

    private function details(string $event, array $overrides = []): array
    {
        $all = ['reason' => 'Never placed', 'correction_request_id' => 7, 'cancellation_request_id' => 7];

        return array_merge(['order_id' => 40], array_intersect_key($all, array_flip(self::EVENTS[$event][1])), $overrides);
    }

    private function insertEvent(string $event, array $columns = [], ?array $details = null, ?PurchaseRequest $request = null): void
    {
        [$role] = self::EVENTS[$event];

        DB::table('audit_entries')->insert(array_merge([
            'purchase_request_id' => ($request ?? $this->request)->id,
            'event' => $event,
            'from_status' => 'APPROVED',
            'to_status' => 'APPROVED',
            'actor_id' => ($role === 'MANAGER' ? $this->alpha : $this->procurement)->id,
            'actor_role' => $role,
            'occurred_at' => now(),
            'restricted_details' => json_encode($details ?? $this->details($event)),
        ], $columns));
    }

    public function test_order_events_may_repeat_except_that_a_request_has_one_ending(): void
    {
        $endings = ['ORDER_CLOSED', 'ORDER_CANCELLED'];

        foreach (array_diff(array_keys(self::EVENTS), $endings) as $event) {
            $this->insertEvent($event);
            $this->insertEvent($event);
        }
        $this->assertSame([null], DB::table('audit_entries')->distinct()->pluck('step')->all());

        foreach ($endings as $ending) {
            $request = $this->requestIn(RequestStatus::Approved, $this->owner);
            $this->insertEvent($ending, request: $request);
            $this->assertSame(4, DB::table('audit_entries')->where('event', $ending)->value('step'));
            foreach ($endings as $second) {
                $this->assertRefusedBy('audit_entries_purchase_request_id_step_unique', fn () => $this->insertEvent($second, request: $request), "$second after $ending");
            }
        }
    }

    public function test_the_shape_of_every_order_event_is_fixed(): void
    {
        foreach (self::EVENTS as $event => [$role, $needs]) {
            $columns = ['note' => ['note' => 'The supplier is Alpha Ltd'], 'no from_status' => ['from_status' => null]];
            foreach (array_diff(['EMPLOYEE', 'PROCUREMENT', 'MANAGER'], [$role]) as $wrong) {
                $columns["by $wrong"] = ['actor_role' => $wrong];
            }
            foreach (['DRAFT', 'SUBMITTED', 'PENDING_APPROVAL', 'REJECTED'] as $status) {
                $columns["from $status"] = ['from_status' => $status];
                $columns["to $status"] = ['to_status' => $status];
            }
            foreach ($columns as $case => $wrong) {
                $this->assertRefusedBy('audit_entries_order_shape', fn () => $this->insertEvent($event, $wrong), "$event, $case");
            }

            $details = [];
            foreach (['order_id', ...$needs] as $key) {
                $details["no $key"] = array_diff_key($this->details($event), [$key => 0]);
                $values = $key === 'reason' ? [null, '', " \t\n ", 5, true, ['x']] : [null, '40', 4.5, true, [40]];
                foreach ($values as $value) {
                    $details["$key ".json_encode($value)] = $this->details($event, [$key => $value]);
                }
            }
            // The link of the other kind does not count.
            foreach (['correction_request_id' => 'cancellation_request_id', 'cancellation_request_id' => 'correction_request_id'] as $key => $other) {
                if (in_array($key, $needs, true)) {
                    $details["only $other"] = array_diff_key($this->details($event, [$other => 7]), [$key => 0]);
                }
            }
            foreach ($details as $case => $wrong) {
                $this->assertRefusedBy('audit_entries_order_shape', fn () => $this->insertEvent($event, [], $wrong), "$event, $case");
            }
            $this->assertRefusedBy(['audit_entries_order_shape', 'audit_entries_restricted_details_shape'], fn () => $this->insertEvent($event, ['restricted_details' => null]), "$event, no details");

            $this->assertDatabaseMissing('audit_entries', ['event' => $event]);
            $this->insertEvent($event, request: $this->requestIn(RequestStatus::Approved, $this->owner));
        }
        $this->assertDatabaseCount('audit_entries', 10);
    }
}
