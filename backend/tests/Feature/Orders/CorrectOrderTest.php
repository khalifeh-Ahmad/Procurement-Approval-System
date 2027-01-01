<?php

namespace Tests\Feature\Orders;

use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/**
 * POST /api/requests/{id}/order/correction, and its withdraw, decline and confirm: an order that was never placed.
 * What each action stores, what it blocks, in what order the refusals come, who may, and which old screens are refused.
 */
class CorrectOrderTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private const ACTIONS = ['ask', 'withdraw', 'decline', 'confirm'];

    private const MESSAGES = [
        'NOT_ORDERED' => 'No order is recorded for this request.',
        'ORDER_FINAL' => 'This order is already closed or cancelled.',
        'ORDER_UNSETTLED' => 'A request about this order is not settled yet; review it before continuing.',
        'ORDER_CHANGED' => 'The order records of this request have changed; review and retry.',
    ];

    private const NOT_THE_APPROVER = 'Only the Manager who gave the final approval can confirm or decline this.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->createPeople();
    }

    /** Approved by Alpha at level 1 and Beta at level 2: EUR 18400.55. */
    private function approvedTwice(): PurchaseRequest
    {
        $request = $this->atLevel2();
        $this->approve($this->beta, $request, 2)->assertOk();

        return $request->refresh();
    }

    private function recorded(PurchaseRequest $request): int
    {
        return $this->record($request)->assertCreated()->json('data.order.id');
    }

    /** The one who may: Procurement asks and withdraws, Alpha approved at the only level. */
    private function actor(string $action): User
    {
        return in_array($action, ['ask', 'withdraw'], true) ? $this->procurement : $this->alpha;
    }

    private function valid(string $action, int $order, ?int $asked): array
    {
        return match ($action) {
            'ask' => ['order_id' => $order, 'replaces_request_id' => $asked, 'reason' => 'Secret reason'],
            'confirm' => ['correction_request_id' => $asked],
            default => ['correction_request_id' => $asked, 'reason' => 'Secret reason'],
        };
    }

    /** Refused with this 409, its message and details, and nothing is stored. */
    private function assertRefused(User $as, PurchaseRequest $request, string $action, array $body, string $code, ?string $orderStatus, string $case = ''): void
    {
        $case = "$action, $code, $orderStatus: $case";
        $before = $this->everything();
        $response = $this->correct($as, $request, $action, $body);

        $this->assertSame([409, $code, self::MESSAGES[$code]], [$response->status(), $response->json('code'), $response->json('message')], $case);
        $this->assertSame(
            ['current_status' => $request->status->value] + ($orderStatus === null ? [] : ['order_status' => $orderStatus]), $response->json('details'), $case,
        );
        $this->assertSame($before, $this->everything(), "$case: nothing stored");
    }

    // --- States and effects ---------------------------------------------------------------------

    public function test_every_transition_changes_only_the_order_status_and_writes_exactly_one_entry(): void
    {
        $colleague = User::factory()->procurement()->create(['name' => 'Procurement Q']);

        foreach ([[$this->approved(), $this->alpha, $this->beta], [$this->approvedTwice(), $this->beta, $this->alpha]] as [$request, $approver, $otherManager]) {
            $order = $this->recorded($request);
            $ids = [];
            $held = DB::table('budgets')->where('id', $request->budget_id)->value('approved_amount');
            $this->assertNotSame('0.00', $held, 'There is an amount to keep');

            // Who, which action, the key of the request it names, the key of the one it creates, the resulting status and the event.
            $steps = [
                [$this->procurement, 'ask', null, 'A', 'CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED'],
                [$approver, 'decline', 'A', null, 'CORRECTION_DECLINED', 'ORDER_CORRECTION_DECLINED'],
                [$colleague, 'ask', 'A', 'B', 'CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED'],
                [$this->procurement, 'withdraw', 'B', null, 'ISSUED', 'ORDER_CORRECTION_WITHDRAWN'],
                [$this->procurement, 'ask', null, 'C', 'CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED'],
                [$approver, 'decline', 'C', null, 'CORRECTION_DECLINED', 'ORDER_CORRECTION_DECLINED'],
                [$colleague, 'withdraw', 'C', null, 'ISSUED', 'ORDER_CORRECTION_WITHDRAWN'],
                [$this->procurement, 'ask', null, 'D', 'CORRECTION_REQUESTED', 'ORDER_CORRECTION_REQUESTED'],
                [$approver, 'confirm', 'D', null, 'RECORDED_IN_ERROR', 'ORDER_RECORDED_IN_ERROR'],
            ];

            $unsettled = null;
            foreach ($steps as $number => [$actor, $action, $names, $key, $status, $event]) {
                $case = "{$request->approval_levels} level(s), step $number, $action";
                $names = $names === null ? null : $ids[$names];
                $reason = "Secret reason $number";
                $body = ['reason' => $reason] + $this->valid($action, $order, $names);
                $before = $this->everything();
                $detail = $this->detail($this->procurement, $request);
                $this->travel(1)->hours();
                $now = now()->utc();

                // What nobody asked for is ignored, the reason of a confirmation too.
                $response = $this->correct($actor, $request, $action, $body + ['status' => 'CLOSED', 'note' => 'Leaks', 'placed_on' => '2026-01-01'])->assertOk();

                // Stored: one entry, and the order's status. Everything else, the request and the budget included, is as before.
                $after = $this->everything();
                $entry = array_pop($after['audit_entries']);
                $details = match ($action) {
                    'ask' => ['order_id' => $order, 'replaces_request_id' => $names, 'reason' => $reason],
                    'confirm' => ['order_id' => $order, 'correction_request_id' => $names],
                    default => ['order_id' => $order, 'correction_request_id' => $names, 'reason' => $reason],
                };
                $stored = json_decode($entry['restricted_details'], true);
                ksort($stored);
                $sorted = $details;
                ksort($sorted);
                $this->assertSame($sorted, $stored, $case);
                unset($entry['restricted_details']);
                $this->assertEquals([
                    'id' => $entry['id'], 'purchase_request_id' => $request->id, 'event' => $event, 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
                    'actor_id' => $actor->id, 'actor_role' => $actor === $approver ? 'MANAGER' : 'PROCUREMENT', 'occurred_at' => $now->toDateTimeString(),
                    'note' => null, 'step' => null, 'approval_level' => null, 'previous_manager_id' => null, 'assigned_manager_id' => null,
                    'first_assignment' => null, 'decision_level' => null,
                ], $entry, $case);
                $expected = $before;
                $position = array_search($order, array_column($expected['purchase_orders'], 'id'), true);
                $expected['purchase_orders'][$position]['status'] = $status;
                if ($status === 'RECORDED_IN_ERROR') {
                    $expected['purchase_orders'][$position]['current_for_request_id'] = null; // generated from the status
                }
                $this->assertSame($expected, $after, $case);

                // Returned: the detail as before, but for the order, its history entry and the actions.
                if ($key !== null) {
                    $ids[$key] = $entry['id'];
                }
                $unsettled = match ($action) {
                    'ask' => [
                        'id' => $entry['id'], 'reason' => $reason, 'requested_by' => [...$this->ref($actor), 'role' => 'PROCUREMENT'],
                        'requested_at' => $now->format('Y-m-d\TH:i:s\Z'), 'confirming_manager' => $this->ref($approver), 'decline_reason' => null,
                    ],
                    'decline' => array_merge($unsettled, ['decline_reason' => $reason]),
                    default => null,
                };
                $changed = $detail;
                $changed['order'] = $status === 'RECORDED_IN_ERROR' ? null : array_merge($detail['order'], ['status' => $status, 'unsettled_request' => $unsettled]);
                $changed['orders_recorded_in_error'] = $status === 'RECORDED_IN_ERROR' ? [['id' => $order, 'placed_on' => '2026-12-10']] : [];
                $changed['history'][] = [
                    'event' => $event, 'from_status' => 'APPROVED', 'to_status' => 'APPROVED',
                    'actor' => [...$this->ref($actor), 'role' => $actor === $approver ? 'MANAGER' : 'PROCUREMENT'], 'occurred_at' => $now->format('Y-m-d\TH:i:s\Z'), 'note' => null,
                    'forwarding_snapshot' => null, 'assignment' => null, 'approval_level' => null,
                    'order' => [
                        'order_id' => $order, 'placed_on' => null,
                        'correction_request_id' => $action === 'ask' ? $entry['id'] : $names, 'cancellation_request_id' => null,
                        'replaces_request_id' => $action === 'ask' ? $names : null, 'reason' => $action === 'confirm' ? null : $reason,
                        'note' => null, 'released_amount' => null,
                    ],
                ];
                [$procurement, $manager] = match ($status) {
                    'ISSUED' => [['request_order_correction'], []],
                    'CORRECTION_REQUESTED' => [['withdraw_order_correction'], ['confirm_order_correction', 'decline_order_correction']],
                    'CORRECTION_DECLINED' => [['withdraw_order_correction', 'request_order_correction'], []],
                    'RECORDED_IN_ERROR' => [['issue_order'], []],
                };
                $views = [[$this->procurement, $procurement], [$colleague, $procurement], [$approver, $manager], [$otherManager, []], [$this->gamma, []]];
                foreach ($views as [$user, $allowed]) {
                    $view = array_merge($changed, ['allowed_actions' => $allowed]);
                    $this->assertSame($view, $this->detail($user, $request), "$case, as seen by $user->name");
                    if ($user === $actor) {
                        $this->assertSame($view, $response->json('data'), "$case, returned");
                    }
                }
            }

            $this->assertSame($held, DB::table('budgets')->where('id', $request->budget_id)->value('approved_amount'), 'Still held');
            $this->assertBudgetsMatchTheirRequests();
        }
    }

    public function test_another_order_is_recorded_only_after_the_confirmation_and_the_history_tells_the_records_apart(): void
    {
        $request = $this->approved();
        $budget = (array) DB::table('budgets')->find($request->budget_id);
        $refused = function (string $status, array $previous) use ($request): void {
            foreach ($previous as $id) {
                $before = $this->everything();
                $response = $this->assertApiError($this->record($request, ['previous_order_id' => $id]), 409, 'ORDER_EXISTS');
                $this->assertSame(['current_status' => 'APPROVED', 'order_status' => $status], $response->json('details'));
                $this->assertSame($before, $this->everything(), 'Nothing stored');
            }
        };

        $wrong = $asked = $trail = [];
        foreach ([0, 1] as $n) {
            $previous = $wrong[$n - 1] ?? null;
            $wrong[$n] = $this->record($request, ['previous_order_id' => $previous])->assertCreated()->json('data.order.id');
            $rows = [DB::table('purchase_orders')->find($wrong[$n]), DB::table('purchase_order_items')->where('purchase_order_id', $wrong[$n])->orderBy('id')->get()->all()];

            // A new order starts without a request of its own, whatever was asked about the one before.
            $first = $this->ask($request, $wrong[$n]);
            $refused('CORRECTION_REQUESTED', [$previous, $wrong[$n]]);
            $this->answer($this->alpha, $request, 'decline', $first);
            $refused('CORRECTION_DECLINED', [$previous, $wrong[$n]]);
            $asked[$n] = $this->ask($request, $wrong[$n], $first);
            $refused('CORRECTION_REQUESTED', [$previous, $wrong[$n]]);
            $this->answer($this->alpha, $request, 'confirm', $asked[$n]);

            // Kept: every column but the status (and the one generated from it), and every line.
            $kept = [DB::table('purchase_orders')->find($wrong[$n]), DB::table('purchase_order_items')->where('purchase_order_id', $wrong[$n])->orderBy('id')->get()->all()];
            $rows[0]->status = 'RECORDED_IN_ERROR';
            $rows[0]->current_for_request_id = null;
            $this->assertEquals($rows, $kept);
            $this->assertCount(2, $kept[1]);

            $trail = [
                ...$trail,
                ['ORDER_ISSUED', $wrong[$n], null, null], ['ORDER_CORRECTION_REQUESTED', $wrong[$n], $first, null], ['ORDER_CORRECTION_DECLINED', $wrong[$n], $first, null],
                ['ORDER_CORRECTION_REQUESTED', $wrong[$n], $asked[$n], $first], ['ORDER_RECORDED_IN_ERROR', $wrong[$n], $asked[$n], null],
            ];
        }

        $data = $this->record($request, ['previous_order_id' => $wrong[1]])->assertCreated()->json('data');
        $real = $data['order']['id'];

        $this->assertSame(['ISSUED', null], [$data['order']['status'], $data['order']['unsettled_request']]);
        $this->assertSame([['id' => $wrong[1], 'placed_on' => '2026-12-10'], ['id' => $wrong[0], 'placed_on' => '2026-12-10']], $data['orders_recorded_in_error'], 'Newest first');
        $this->assertCount(3, array_unique([...$wrong, $real]));
        $this->assertSame([...$trail, ['ORDER_ISSUED', $real, null, null]], array_values(array_map(
            fn (array $entry) => [$entry['event'], $entry['order']['order_id'], $entry['order']['correction_request_id'], $entry['order']['replaces_request_id']],
            array_filter($data['history'], fn (array $entry) => $entry['order'] !== null),
        )));
        $this->assertSame($budget, (array) DB::table('budgets')->find($request->budget_id), 'Three records, one approved amount');
    }

    // --- Input ----------------------------------------------------------------------------------

    public function test_each_field_is_validated_before_the_state_is_checked(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $never = $this->approved(); // no order: a valid body is a 409
        $idValues = ['missing', null, '', 0, -1, 'none', '1.5', 1.5, [1]];
        $reasonValues = ['missing', null, '', " \n\t ", 5, ['x'], str_repeat('ü', 2001)];
        $fields = [
            'ask' => ['order_id' => $idValues, 'replaces_request_id' => ['missing', 0, -1, 'none', '1.5', 1.5, [1]], 'reason' => $reasonValues],
            'withdraw' => ['correction_request_id' => $idValues, 'reason' => $reasonValues],
            'decline' => ['correction_request_id' => $idValues, 'reason' => $reasonValues],
            'confirm' => ['correction_request_id' => $idValues],
        ];
        $before = $this->everything();

        foreach ($fields as $action => $values) {
            $valid = $this->valid($action, $order, 1);
            $cases = [[[], array_keys($valid)]];
            foreach ($values as $field => $wrongValues) {
                foreach ($wrongValues as $value) {
                    $cases[] = [$value === 'missing' ? array_diff_key($valid, [$field => 1]) : [$field => $value] + $valid, [$field]];
                }
            }
            foreach ([$request, $never] as $on) {
                foreach ($cases as [$body, $invalid]) {
                    $response = $this->correct($this->actor($action), $on, $action, $body);
                    $this->assertEqualsCanonicalizing(
                        [422, 'VALIDATION_FAILED', ...$invalid], [$response->status(), $response->json('code'), ...array_keys($response->json('errors') ?? [])],
                        "$action ".substr(json_encode($body), 0, 200),
                    );
                }
            }
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    public function test_reasons_are_trimmed_and_may_have_2000_characters_and_ids_are_stored_as_integers(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $long = str_repeat('ü', 2000);
        $last = fn () => AuditEntry::query()->where('purchase_request_id', $request->id)->orderByDesc('id')->first();

        foreach (['withdraw', 'decline'] as $action) {
            $this->correct($this->procurement, $request, 'ask', ['order_id' => (string) $order, 'replaces_request_id' => null, 'reason' => "  $long \n"])->assertOk();
            $asked = $last();
            $this->assertEquals(['order_id' => $order, 'replaces_request_id' => null, 'reason' => $long], $asked->restricted_details);
            $this->assertIsInt($asked->restricted_details['order_id']);

            $this->correct($this->actor($action), $request, $action, ['correction_request_id' => (string) $asked->id, 'reason' => "  $long \n"])->assertOk();
            $this->assertEquals(['order_id' => $order, 'correction_request_id' => $asked->id, 'reason' => $long], $last()->restricted_details);
            $this->assertIsInt($last()->restricted_details['correction_request_id']);
        }

        $this->correct($this->procurement, $request, 'ask', ['order_id' => $order, 'replaces_request_id' => (string) $asked->id, 'reason' => 'Again'])->assertOk();
        $this->assertSame($asked->id, $last()->restricted_details['replaces_request_id']);
    }

    // --- State: codes and their order --------------------------------------------------------------

    /** Every refusal wins over the 403: Gamma is a Manager who did not approve. */
    private function callers(string $action): array
    {
        return in_array($action, ['ask', 'withdraw'], true) ? [$this->procurement] : [$this->alpha, $this->gamma];
    }

    public function test_without_an_order_that_counts_nothing_can_be_corrected(): void
    {
        $untracked = $this->approved();
        DB::table('purchase_requests')->where('id', $untracked->id)->update(['approved_before_orders' => true]);
        $onlyWrong = $this->approved();
        [$order, $asked] = $this->wrongRecord($onlyWrong);
        $requests = [
            $this->requestIn(RequestStatus::Submitted, $this->owner), $this->requestIn(RequestStatus::PendingApproval, $this->owner, $this->alpha),
            $this->requestIn(RequestStatus::Rejected, $this->owner, $this->alpha), $this->approved(), $untracked, $onlyWrong,
        ];

        foreach ($requests as $number => $request) {
            foreach (self::ACTIONS as $action) {
                foreach ($this->callers($action) as $caller) {
                    $this->assertRefused($caller, $request, $action, $this->valid($action, $order, $asked), 'NOT_ORDERED', null, "request $number");
                }
            }
        }
    }

    public function test_a_closed_or_cancelled_order_is_final(): void
    {
        // With no request about it, a pending one and a declined one, as the order ended.
        foreach ([null, 'pending', 'declined'] as $ended) {
            $request = $this->approved();
            $order = $this->recorded($request);
            $asked = $ended === null ? null : $this->ask($request, $order);
            if ($ended === 'declined') {
                $this->answer($this->alpha, $request, 'decline', $asked);
            }

            foreach (['CLOSED', 'CANCELLED'] as $status) {
                $this->setOrderStatus($order, $status);

                foreach (self::ACTIONS as $action) {
                    foreach ($this->callers($action) as $caller) {
                        foreach ([$this->valid($action, $order, $action === 'ask' ? $asked : $asked ?? 999999), $this->valid($action, 999999, 999999)] as $body) {
                            $this->assertRefused($caller, $request, $action, $body, 'ORDER_FINAL', $status, $ended ?? 'nothing asked');
                        }
                    }
                }
                foreach ([$this->procurement, $this->alpha] as $user) {
                    $detail = $this->detail($user, $request);
                    $this->assertSame([$status, null, []], [$detail['order']['status'], $detail['order']['unsettled_request'], $detail['allowed_actions']]);
                }
            }
        }
    }

    /** Until slice 3, where asking for a correction replaces the cancellation (design P15). */
    public function test_an_order_with_an_unsettled_cancellation_is_not_changed_by_a_correction(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $asked = $this->ask($request, $order);

        foreach (['CANCELLATION_REQUESTED', 'CANCELLATION_DECLINED'] as $status) {
            $this->setOrderStatus($order, $status);

            $this->assertRefused($this->procurement, $request, 'ask', $this->valid('ask', 999999, null), 'ORDER_CHANGED', $status, 'another order');
            foreach ([null, $asked] as $replaces) {
                $this->assertRefused($this->procurement, $request, 'ask', $this->valid('ask', $order, $replaces), 'ORDER_UNSETTLED', $status);
            }
            foreach (['withdraw', 'decline', 'confirm'] as $action) {
                foreach ($this->callers($action) as $caller) {
                    $this->assertRefused($caller, $request, $action, $this->valid($action, $order, $asked), 'ORDER_CHANGED', $status);
                }
            }
            foreach ([$this->procurement, $this->alpha] as $user) {
                $this->assertSame([], $this->detail($user, $request)['allowed_actions']);
            }
        }
    }

    // --- Stale screens ----------------------------------------------------------------------------

    public function test_only_the_request_that_is_waiting_or_declined_now_can_be_answered(): void
    {
        $elsewhere = $this->approved();
        $foreign = $this->ask($elsewhere, $this->recorded($elsewhere)); // still pending there
        $request = $this->approved();
        $order = $this->recorded($request);
        $withdrawn = $this->ask($request, $order);
        $this->answer($this->procurement, $request, 'withdraw', $withdrawn);
        $refused = function (array $actions, string $status, array $ids) use ($request): void {
            foreach ($actions as $action) {
                foreach ($this->callers($action) as $caller) {
                    foreach ($ids as $case => $id) {
                        $this->assertRefused($caller, $request, $action, $this->valid($action, 0, $id), 'ORDER_CHANGED', $status, $case);
                    }
                }
            }
        };
        $old = ['withdrawn' => $withdrawn, 'of another request' => $foreign, 'unknown' => 999999];
        $answers = ['withdraw', 'decline', 'confirm'];

        $refused($answers, 'ISSUED', $old);

        $declined = $this->ask($request, $order);
        $this->answer($this->alpha, $request, 'decline', $declined);
        $refused(['withdraw'], 'CORRECTION_DECLINED', $old);
        $refused(['decline', 'confirm'], 'CORRECTION_DECLINED', $old + ['declined' => $declined]);

        $pending = $this->ask($request, $order, $declined);
        // Entries of this request of every other kind: its approval, the order, the withdrawal and the decline among them.
        foreach (DB::table('audit_entries')->where('purchase_request_id', $request->id)->where('id', '!=', $pending)->get() as $entry) {
            $old["$entry->event $entry->id"] = $entry->id;
        }
        $this->assertCount(4 + 5 + 3, $old, 'The three above, four entries before the order and five about it');
        $refused($answers, 'CORRECTION_REQUESTED', $old);

        $this->answer($this->alpha, $request, 'confirm', $pending);
    }

    public function test_asking_names_the_order_and_the_request_it_replaces(): void
    {
        $elsewhere = $this->approved();
        $foreignOrder = $this->recorded($elsewhere);
        $foreign = $this->ask($elsewhere, $foreignOrder);
        $request = $this->approved();
        [$wrong, $confirmed] = $this->wrongRecord($request);
        $order = $this->record($request, ['previous_order_id' => $wrong])->assertCreated()->json('data.order.id');
        $refused = function (string $code, string $status, array $orders, array $replaced) use ($request): void {
            foreach ($orders as $orderId) {
                foreach ($replaced as $id) {
                    $this->assertRefused($this->procurement, $request, 'ask', $this->valid('ask', $orderId, $id), $code, $status, json_encode([$orderId, $id]));
                }
            }
        };
        $otherOrders = [$wrong, $foreignOrder, 999999];

        $refused('ORDER_CHANGED', 'ISSUED', $otherOrders, [null]);
        $refused('ORDER_CHANGED', 'ISSUED', [$order], [$confirmed, $foreign, 999999]);

        $first = $this->ask($request, $order);
        // The order is compared first; then the same kind is already waiting, whatever the screen showed.
        $refused('ORDER_CHANGED', 'CORRECTION_REQUESTED', $otherOrders, [null, $first]);
        $refused('ORDER_UNSETTLED', 'CORRECTION_REQUESTED', [$order], [null, $first, 999999]);

        $this->answer($this->alpha, $request, 'decline', $first);
        $second = $this->ask($request, $order, $first);
        $this->answer($this->alpha, $request, 'decline', $second);
        $refused('ORDER_CHANGED', 'CORRECTION_DECLINED', $otherOrders, [$second]);
        $refused('ORDER_CHANGED', 'CORRECTION_DECLINED', [$order], [null, $first, $confirmed, $foreign, 999999]);

        $this->ask($request, $order, $second);
    }

    public function test_an_old_screen_never_touches_the_real_order_recorded_since(): void
    {
        $request = $this->approved();
        [$wrong, $confirmed] = $this->wrongRecord($request);

        // A record form opened before the first order, sent or repeated after its correction was confirmed.
        $before = $this->everything();
        $response = $this->assertApiError($this->record($request), 409, 'ORDER_CHANGED');
        $this->assertSame(['current_status' => 'APPROVED'], $response->json('details'));
        $this->assertSame($before, $this->everything(), 'No order and no entry');

        $real = $this->record($request, ['previous_order_id' => $wrong])->assertCreated()->json('data.order.id');
        $old = function (string $status) use ($request, $wrong, $confirmed): void {
            $this->assertRefused($this->procurement, $request, 'ask', $this->valid('ask', $wrong, null), 'ORDER_CHANGED', $status);
            foreach (['withdraw', 'decline', 'confirm'] as $action) {
                foreach ($this->callers($action) as $caller) {
                    $this->assertRefused($caller, $request, $action, $this->valid($action, $wrong, $confirmed), 'ORDER_CHANGED', $status);
                }
            }
        };

        $old('ISSUED');
        $asked = $this->ask($request, $real);
        $old('CORRECTION_REQUESTED');
        $this->answer($this->alpha, $request, 'decline', $asked);
        $old('CORRECTION_DECLINED');
    }

    // --- Who ------------------------------------------------------------------------------------

    public function test_the_role_is_decided_first_then_visibility_then_the_input(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $asked = $this->ask($request, $order);
        $draft = $this->draftFor($this->owner);
        $finance = $this->finance();
        $before = $this->everything();
        $forbidden = ['code' => 'FORBIDDEN_ROLE', 'message' => 'Your role cannot perform this action.'];

        foreach (self::ACTIONS as $action) {
            // Alpha approved the request, Procurement asked, and the owner owns it.
            $wrongRoles = in_array($action, ['ask', 'withdraw'], true) ? [$this->owner, $this->alpha, $finance] : [$this->owner, $this->procurement, $finance];
            foreach ([$this->valid($action, $order, $asked), []] as $body) {
                foreach ($wrongRoles as $user) {
                    foreach ([$request, $draft, 999999] as $on) {
                        $this->assertSame($forbidden, $this->correct($user, $on, $action, $body)->assertStatus(403)->json(), "$action, {$user->role->value}");
                    }
                }
                foreach ([$draft, 999999] as $on) {
                    $this->assertApiError($this->correct($this->actor($action), $on, $action, $body), 404, 'NOT_FOUND');
                }
            }
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    public function test_every_action_needs_a_login(): void
    {
        $request = $this->requestIn(RequestStatus::Approved);

        foreach (['', '/withdraw', '/decline', '/confirm'] as $path) {
            $this->assertApiError($this->postJson("/api/requests/{$request->id}/order/correction$path"), 401, 'UNAUTHENTICATED');
        }
    }

    /** Runs decline and confirm as each of these Managers, who must be refused. */
    private function assertNotTheApprover(PurchaseRequest $request, int $asked, User ...$managers): void
    {
        foreach ($managers as $manager) {
            foreach (['decline', 'confirm'] as $action) {
                $before = $this->everything();
                $response = $this->assertApiError($this->correct($manager, $request, $action, $this->valid($action, 0, $asked)), 403, 'NOT_ASSIGNED_MANAGER');

                $this->assertSame(self::NOT_THE_APPROVER, $response->json('message'));
                $this->assertSame($before, $this->everything(), 'Nothing stored');
            }
        }
    }

    public function test_only_the_final_approver_can_decline_or_confirm(): void
    {
        $oneLevel = $this->approved();
        $twoLevels = $this->approvedTwice();

        // Replaced before the approval: Alpha by Gamma at the only level, and Beta by Gamma at level 2.
        $replaced = $this->oneLevel();
        $this->assign($replaced, 1, $this->gamma, $this->alpha)->assertOk();
        $this->approve($this->gamma, $replaced, 1)->assertOk();
        $replacedSecond = $this->atLevel2();
        $this->assign($replacedSecond, 2, $this->gamma, $this->beta)->assertOk();
        $this->approve($this->gamma, $replacedSecond, 2)->assertOk();

        $cases = [
            [$oneLevel, $this->alpha, [$this->beta, $this->gamma]],
            [$twoLevels, $this->beta, [$this->alpha, $this->gamma]],
            [$replaced->refresh(), $this->gamma, [$this->alpha, $this->beta]],
            [$replacedSecond->refresh(), $this->gamma, [$this->alpha, $this->beta]],
        ];
        foreach ($cases as [$request, $approver, $others]) {
            $order = $this->recorded($request);
            $declined = $this->ask($request, $order);
            $this->assertNotTheApprover($request, $declined, ...$others);
            $this->answer($approver, $request, 'decline', $declined);

            $confirmed = $this->ask($request, $order, $declined);
            $this->assertNotTheApprover($request, $confirmed, ...$others);
            $this->answer($approver, $request, 'confirm', $confirmed);
        }
    }

    // --- Atomicity ------------------------------------------------------------------------------

    public function test_a_failing_write_leaves_neither_a_status_nor_an_entry(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $failing = null;
        $reached = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$failing, &$reached) {
            if ($failing !== null && str_starts_with($sql, $failing)) {
                $reached++;
                throw new RuntimeException('simulated failure');
            }
        });
        Exceptions::fake();

        $asked = null;
        foreach (['ask', 'withdraw', 'ask', 'decline', 'ask', 'confirm'] as $number => $action) {
            $body = $this->valid($action, $order, $action === 'ask' && $number < 4 ? null : $asked);
            $before = $this->everything();

            // Whichever of the two is written second, the first one must not stay.
            foreach (['insert into `audit_entries`', 'update `purchase_orders`'] as $failing) {
                $reached = 0;
                $this->correct($this->actor($action), $request, $action, $body)->assertStatus(500);
                $this->assertSame([1, $before], [$reached, $this->everything()], "$action, $failing");
            }
            $failing = null;

            $this->correct($this->actor($action), $request, $action, $body)->assertOk();
            $asked = $action === 'ask' ? DB::table('audit_entries')->max('id') : $asked;
        }
    }
}
