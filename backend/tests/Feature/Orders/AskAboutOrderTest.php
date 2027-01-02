<?php

namespace Tests\Feature\Orders;

use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * POST /api/requests/{id}/order/correction (it was never placed) and …/order/cancellation (it was cancelled with the
 * supplier), and their answers. One set of rules for both kinds: what each action stores, what it blocks, in what order
 * the refusals come, who may, which old screens are refused, and that asking for one kind replaces the other. What a
 * confirmed cancellation releases is in ConfirmCancellationTest.
 */
class AskAboutOrderTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private const KINDS = ['correction', 'cancellation'];

    private const ANSWERS = ['correction/withdraw', 'correction/decline', 'correction/confirm', 'cancellation/withdraw', 'cancellation/decline', 'cancellation/confirm'];

    private const PATHS = [...self::KINDS, ...self::ANSWERS];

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

    /** Each kind, with the other one. */
    public static function kinds(): array
    {
        return ['correction' => ['correction', 'cancellation'], 'cancellation' => ['cancellation', 'correction']];
    }

    private function isForManager(string $path): bool
    {
        return str_ends_with($path, '/decline') || str_ends_with($path, '/confirm');
    }

    /** The one who may: Procurement asks and withdraws, Alpha approved at the only level. */
    private function actor(string $path): User
    {
        return $this->isForManager($path) ? $this->alpha : $this->procurement;
    }

    /**
     * Refused with this 409, its message and details, and nothing is stored. It wins over the 403, so an answer
     * for Managers is also sent by Gamma, who did not approve.
     */
    private function assertRefused(PurchaseRequest $request, string $path, array $body, string $code, ?string $orderStatus, string $case = ''): void
    {
        foreach ($this->isForManager($path) ? [$this->alpha, $this->gamma] : [$this->procurement] as $caller) {
            $message = "$path by $caller->name, $code, $orderStatus: $case ".json_encode($body);
            $before = $this->everything();
            $response = $this->about($caller, $request, $path, $body);

            $this->assertSame([409, $code, self::MESSAGES[$code]], [$response->status(), $response->json('code'), $response->json('message')], $message);
            $this->assertSame(
                ['current_status' => $request->status->value] + ($orderStatus === null ? [] : ['order_status' => $orderStatus]), $response->json('details'), $message,
            );
            $this->assertSame($before, $this->everything(), "$message: nothing stored");
        }
    }

    // --- States and effects ---------------------------------------------------------------------

    /** Every transition but the confirmed cancellation, the only one that also changes the budget. */
    public function test_every_transition_changes_only_the_order_status_and_writes_exactly_one_entry(): void
    {
        $colleague = User::factory()->procurement()->create(['name' => 'Procurement Q']);

        foreach ([[$this->approved(), $this->alpha, $this->beta], [$this->approvedTwice(), $this->beta, $this->alpha]] as [$request, $approver, $otherManager]) {
            $order = $this->recorded($request);
            $ids = [];
            $held = DB::table('budgets')->where('id', $request->budget_id)->value('approved_amount');
            $this->assertNotSame('0.00', $held, 'There is an amount to keep');

            // Who, which action, the key of the request it names or replaces, the key of the one it creates, and the resulting status.
            $steps = [
                [$this->procurement, 'correction', null, 'A', 'CORRECTION_REQUESTED'],
                [$approver, 'correction/decline', 'A', null, 'CORRECTION_DECLINED'],
                [$colleague, 'correction', 'A', 'B', 'CORRECTION_REQUESTED'],
                [$this->procurement, 'correction/withdraw', 'B', null, 'ISSUED'],
                [$this->procurement, 'correction', null, 'C', 'CORRECTION_REQUESTED'],
                [$approver, 'correction/decline', 'C', null, 'CORRECTION_DECLINED'],
                [$colleague, 'correction/withdraw', 'C', null, 'ISSUED'],
                [$this->procurement, 'cancellation', null, 'D', 'CANCELLATION_REQUESTED'],
                [$approver, 'cancellation/decline', 'D', null, 'CANCELLATION_DECLINED'],
                [$colleague, 'cancellation', 'D', 'E', 'CANCELLATION_REQUESTED'],
                [$this->procurement, 'cancellation/withdraw', 'E', null, 'ISSUED'],
                [$this->procurement, 'cancellation', null, 'F', 'CANCELLATION_REQUESTED'],
                [$approver, 'cancellation/decline', 'F', null, 'CANCELLATION_DECLINED'],
                [$colleague, 'cancellation/withdraw', 'F', null, 'ISSUED'],
                // One kind replaces the other: pending by pending both ways, then declined by pending both ways.
                [$this->procurement, 'cancellation', null, 'G', 'CANCELLATION_REQUESTED'],
                [$colleague, 'correction', 'G', 'H', 'CORRECTION_REQUESTED'],
                [$this->procurement, 'cancellation', 'H', 'I', 'CANCELLATION_REQUESTED'],
                [$approver, 'cancellation/decline', 'I', null, 'CANCELLATION_DECLINED'],
                [$colleague, 'correction', 'I', 'J', 'CORRECTION_REQUESTED'],
                [$approver, 'correction/decline', 'J', null, 'CORRECTION_DECLINED'],
                [$this->procurement, 'cancellation', 'J', 'K', 'CANCELLATION_REQUESTED'],
                [$approver, 'cancellation/decline', 'K', null, 'CANCELLATION_DECLINED'],
                [$colleague, 'correction', 'K', 'L', 'CORRECTION_REQUESTED'],
                [$approver, 'correction/confirm', 'L', null, 'RECORDED_IN_ERROR'],
            ];

            $unsettled = null;
            foreach ($steps as $number => [$actor, $path, $names, $key, $status]) {
                [$kind, $action] = [...explode('/', $path), 'ask'];
                $event = 'ORDER_'.($action === 'withdraw' ? strtoupper($kind).'_WITHDRAWN' : $status);
                $case = "{$request->approval_levels} level(s), step $number, $path";
                $names = $names === null ? null : $ids[$names];
                $reason = "Secret reason $number";
                $body = ['reason' => $reason] + $this->bodyFor($path, $order, $names);
                $before = $this->everything();
                $detail = $this->detail($this->procurement, $request);
                $this->travel(1)->minutes();
                $now = now()->utc();

                // What nobody asked for is ignored, the reason of a confirmation too.
                $response = $this->about($actor, $request, $path, $body + ['status' => 'CLOSED', 'note' => 'Leaks', 'placed_on' => '2026-01-01'])->assertOk();

                // Stored: one entry, and the order's status. Everything else, the request and the budget included, is as before.
                $after = $this->everything();
                $entry = array_pop($after['audit_entries']);
                $details = match ($action) {
                    'ask' => ['order_id' => $order, 'replaces_request_id' => $names, 'reason' => $reason],
                    'confirm' => ['order_id' => $order, "{$kind}_request_id" => $names],
                    default => ['order_id' => $order, "{$kind}_request_id" => $names, 'reason' => $reason],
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
                        'correction_request_id' => null, 'cancellation_request_id' => null, "{$kind}_request_id" => $action === 'ask' ? $entry['id'] : $names,
                        'replaces_request_id' => $action === 'ask' ? $names : null, 'reason' => $action === 'confirm' ? null : $reason,
                        'note' => null, 'released_amount' => null,
                    ],
                ];
                [$procurement, $manager] = match ($status) {
                    'ISSUED' => [['request_order_cancellation', 'request_order_correction'], []],
                    'CORRECTION_REQUESTED' => [['withdraw_order_correction', 'request_order_cancellation'], ['confirm_order_correction', 'decline_order_correction']],
                    'CORRECTION_DECLINED' => [['withdraw_order_correction', 'request_order_correction', 'request_order_cancellation'], []],
                    'CANCELLATION_REQUESTED' => [['withdraw_order_cancellation', 'request_order_correction'], ['confirm_order_cancellation', 'decline_order_cancellation']],
                    'CANCELLATION_DECLINED' => [['withdraw_order_cancellation', 'request_order_cancellation', 'request_order_correction'], []],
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

        $wrong = $cancellation = $asked = [];
        foreach ([0, 1] as $n) {
            $previous = $wrong[$n - 1] ?? null;
            $wrong[$n] = $this->record($request, ['previous_order_id' => $previous])->assertCreated()->json('data.order.id');
            $rows = [DB::table('purchase_orders')->find($wrong[$n]), DB::table('purchase_order_items')->where('purchase_order_id', $wrong[$n])->orderBy('id')->get()->all()];

            // A new order starts without a request of its own, whatever was asked about the one before.
            // The correction replaces a declined cancellation the first time, and a pending one the second time.
            $cancellation[$n] = $this->ask('cancellation', $request, $wrong[$n]);
            $refused('CANCELLATION_REQUESTED', [$previous, $wrong[$n]]);
            if ($n === 0) {
                $this->answer($this->alpha, $request, 'cancellation/decline', $cancellation[$n]);
                $refused('CANCELLATION_DECLINED', [$previous, $wrong[$n]]);
            }
            $asked[$n] = $this->ask('correction', $request, $wrong[$n], $cancellation[$n]);
            $refused('CORRECTION_REQUESTED', [$previous, $wrong[$n]]);
            if ($n === 1) {
                $first = $asked[$n];
                $this->answer($this->alpha, $request, 'correction/decline', $first);
                $refused('CORRECTION_DECLINED', [$previous, $wrong[$n]]);
                $asked[$n] = $this->ask('correction', $request, $wrong[$n], $first);
                $refused('CORRECTION_REQUESTED', [$previous, $wrong[$n]]);
            }
            $this->answer($this->alpha, $request, 'correction/confirm', $asked[$n]);

            // Kept: every column but the status (and the one generated from it), and every line.
            $kept = [DB::table('purchase_orders')->find($wrong[$n]), DB::table('purchase_order_items')->where('purchase_order_id', $wrong[$n])->orderBy('id')->get()->all()];
            $rows[0]->status = 'RECORDED_IN_ERROR';
            $rows[0]->current_for_request_id = null;
            $this->assertEquals($rows, $kept);
            $this->assertCount(2, $kept[1]);
        }

        $data = $this->record($request, ['previous_order_id' => $wrong[1]])->assertCreated()->json('data');
        $real = $data['order']['id'];

        $this->assertSame(['ISSUED', null], [$data['order']['status'], $data['order']['unsettled_request']]);
        $this->assertSame([['id' => $wrong[1], 'placed_on' => '2026-12-10'], ['id' => $wrong[0], 'placed_on' => '2026-12-10']], $data['orders_recorded_in_error'], 'Newest first');
        $this->assertCount(3, array_unique([...$wrong, $real]));
        $this->assertSame([
            // Event, order, correction, cancellation, and the request it replaces.
            ['ORDER_ISSUED', $wrong[0], null, null, null],
            ['ORDER_CANCELLATION_REQUESTED', $wrong[0], null, $cancellation[0], null],
            ['ORDER_CANCELLATION_DECLINED', $wrong[0], null, $cancellation[0], null],
            ['ORDER_CORRECTION_REQUESTED', $wrong[0], $asked[0], null, $cancellation[0]],
            ['ORDER_RECORDED_IN_ERROR', $wrong[0], $asked[0], null, null],
            ['ORDER_ISSUED', $wrong[1], null, null, null],
            ['ORDER_CANCELLATION_REQUESTED', $wrong[1], null, $cancellation[1], null],
            ['ORDER_CORRECTION_REQUESTED', $wrong[1], $first, null, $cancellation[1]],
            ['ORDER_CORRECTION_DECLINED', $wrong[1], $first, null, null],
            ['ORDER_CORRECTION_REQUESTED', $wrong[1], $asked[1], null, $first],
            ['ORDER_RECORDED_IN_ERROR', $wrong[1], $asked[1], null, null],
            ['ORDER_ISSUED', $real, null, null, null],
        ], array_values(array_map(
            fn (array $entry) => [
                $entry['event'], $entry['order']['order_id'], $entry['order']['correction_request_id'],
                $entry['order']['cancellation_request_id'], $entry['order']['replaces_request_id'],
            ],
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
        $fields = [];
        foreach (self::KINDS as $kind) {
            $fields["$kind/confirm"] = ["{$kind}_request_id" => $idValues];
            $fields[$kind] = ['order_id' => $idValues, 'replaces_request_id' => ['missing', 0, -1, 'none', '1.5', 1.5, [1]], 'reason' => $reasonValues];
            $fields["$kind/withdraw"] = $fields["$kind/decline"] = ["{$kind}_request_id" => $idValues, 'reason' => $reasonValues];
        }
        $this->assertEqualsCanonicalizing(self::PATHS, array_keys($fields));
        $before = $this->everything();

        foreach ($fields as $path => $values) {
            $valid = $this->bodyFor($path, $order, 1);
            $cases = [[[], array_keys($valid)]];
            foreach ($values as $field => $wrongValues) {
                foreach ($wrongValues as $value) {
                    $cases[] = [$value === 'missing' ? array_diff_key($valid, [$field => 1]) : [$field => $value] + $valid, [$field]];
                }
            }
            foreach ([$request, $never] as $on) {
                foreach ($cases as [$body, $invalid]) {
                    $response = $this->about($this->actor($path), $on, $path, $body);
                    $this->assertEqualsCanonicalizing(
                        [422, 'VALIDATION_FAILED', ...$invalid], [$response->status(), $response->json('code'), ...array_keys($response->json('errors') ?? [])],
                        "$path ".substr(json_encode($body), 0, 200),
                    );
                }
            }
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    #[DataProvider('kinds')]
    public function test_reasons_are_trimmed_and_may_have_2000_characters_and_ids_are_stored_as_integers(string $kind, string $other): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $long = str_repeat('ü', 2000);
        $last = fn () => AuditEntry::query()->where('purchase_request_id', $request->id)->orderByDesc('id')->first();

        foreach (['withdraw', 'decline'] as $action) {
            $this->about($this->procurement, $request, $kind, ['order_id' => (string) $order, 'replaces_request_id' => null, 'reason' => "  $long \n"])->assertOk();
            $asked = $last();
            $this->assertEquals(['order_id' => $order, 'replaces_request_id' => null, 'reason' => $long], $asked->restricted_details);
            $this->assertIsInt($asked->restricted_details['order_id']);

            $this->about($this->actor("$kind/$action"), $request, "$kind/$action", ["{$kind}_request_id" => (string) $asked->id, 'reason' => "  $long \n"])->assertOk();
            $this->assertEquals(['order_id' => $order, "{$kind}_request_id" => $asked->id, 'reason' => $long], $last()->restricted_details);
            $this->assertIsInt($last()->restricted_details["{$kind}_request_id"]);
        }

        $replaced = $asked->id;
        foreach ([$kind, $other] as $next) {
            $this->about($this->procurement, $request, $next, ['order_id' => $order, 'replaces_request_id' => (string) $replaced, 'reason' => 'Again'])->assertOk();
            $this->assertSame($replaced, $last()->restricted_details['replaces_request_id']);
            $replaced = $last()->id;
        }
    }

    // --- State: codes and their order --------------------------------------------------------------

    public function test_without_an_order_that_counts_nothing_can_be_asked_or_answered(): void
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
            foreach (self::PATHS as $path) {
                $this->assertRefused($request, $path, $this->bodyFor($path, $order, $asked), 'NOT_ORDERED', null, "request $number");
            }
        }
    }

    public function test_a_closed_or_cancelled_order_is_final(): void
    {
        // What the order had when it was closed: no request about it, a pending or a declined one of each kind. Cancelling it
        // always needs a pending cancellation, which takes the place of what was there.
        foreach ([null, 'correction', 'correction/decline', 'cancellation', 'cancellation/decline'] as $ended) {
            $request = $this->approved();
            $order = $this->recorded($request);
            $asked = $ended === null ? null : $this->ask(strtok($ended, '/'), $request, $order);
            if ($ended !== null && $this->isForManager($ended)) {
                $this->answer($this->alpha, $request, $ended, $asked);
            }

            foreach (['CLOSED', 'CANCELLED'] as $status) {
                if ($status === 'CLOSED') {
                    $open = DB::table('purchase_orders')->where('id', $order)->value('status');
                    $this->setOrderStatus($order, 'CLOSED'); // no endpoint closes yet
                } else {
                    $this->setOrderStatus($order, $open);
                    $asked = $ended === 'cancellation' ? $asked : $this->ask('cancellation', $request, $order, $asked);
                    $this->answer($this->alpha, $request, 'cancellation/confirm', $asked);
                }

                foreach (self::PATHS as $path) {
                    // Asking may name no request, an answer must: null would be a 422.
                    $named = in_array($path, self::KINDS, true) ? $asked : $asked ?? 999999;
                    foreach ([$this->bodyFor($path, $order, $named), $this->bodyFor($path, 999999, 999999)] as $body) {
                        $this->assertRefused($request, $path, $body, 'ORDER_FINAL', $status, $ended ?? 'nothing asked');
                    }
                }
                foreach ([$this->procurement, $this->alpha] as $user) {
                    $detail = $this->detail($user, $request);
                    $this->assertSame([$status, null, []], [$detail['order']['status'], $detail['order']['unsettled_request'], $detail['allowed_actions']]);
                }
            }
        }
    }

    // --- Stale screens, and one kind replacing the other --------------------------------------------

    #[DataProvider('kinds')]
    public function test_only_the_request_that_is_waiting_or_declined_now_can_be_answered(string $kind, string $other): void
    {
        $elsewhere = $this->approved();
        $foreign = $this->ask($kind, $elsewhere, $this->recorded($elsewhere)); // still pending there
        $request = $this->approved();
        $order = $this->recorded($request);
        $withdrawn = $this->ask($kind, $request, $order);
        $this->answer($this->procurement, $request, "$kind/withdraw", $withdrawn);
        $refused = function (string $status, array $ids, array $paths = self::ANSWERS) use ($request): void {
            foreach ($paths as $path) {
                foreach ($ids as $case => $id) {
                    $this->assertRefused($request, $path, $this->bodyFor($path, 0, $id), 'ORDER_CHANGED', $status, $case);
                }
            }
        };
        $answersOf = fn (string $one) => array_filter(self::ANSWERS, fn (string $path) => str_starts_with($path, $one));
        [$pendingStatus, $declinedStatus] = [strtoupper($kind).'_REQUESTED', strtoupper($kind).'_DECLINED'];
        $old = ['withdrawn' => $withdrawn, 'of another request' => $foreign, 'unknown' => 999999];

        $refused('ISSUED', $old);

        // Declined: it can only be withdrawn, and only as the kind it is.
        $declined = $this->ask($kind, $request, $order);
        $this->answer($this->alpha, $request, "$kind/decline", $declined);
        $refused($declinedStatus, $old);
        $refused($declinedStatus, ['declined' => $declined], array_diff(self::ANSWERS, ["$kind/withdraw"]));

        // Replaced by the other kind after the decline, and that one while it is pending.
        $old['declined, then replaced'] = $declined;
        $replaced = $this->ask($other, $request, $order, $declined);
        $refused(strtoupper($other).'_REQUESTED', $old);
        $refused(strtoupper($other).'_REQUESTED', ['the other kind' => $replaced], $answersOf($kind));

        $pending = $this->ask($kind, $request, $order, $replaced);
        // Every other entry of this request: its approval, the order, the withdrawal, the decline and the replaced request among them.
        foreach (DB::table('audit_entries')->where('purchase_request_id', $request->id)->where('id', '!=', $pending)->get() as $entry) {
            $old["$entry->event $entry->id"] = $entry->id;
        }
        $this->assertCount(4 + 5 + 5, $old, 'The four above, five entries up to the order and five about it');
        $refused($pendingStatus, $old);
        $refused($pendingStatus, ['the other kind' => $pending], $answersOf($other));

        $this->answer($this->alpha, $request, "$kind/confirm", $pending);
    }

    #[DataProvider('kinds')]
    public function test_asking_names_the_order_and_the_request_it_replaces(string $kind, string $other): void
    {
        $elsewhere = $this->approved();
        $foreignOrder = $this->recorded($elsewhere);
        $foreign = $this->ask($kind, $elsewhere, $foreignOrder);
        $request = $this->approved();
        [$wrong, $confirmed] = $this->wrongRecord($request);
        $order = $this->record($request, ['previous_order_id' => $wrong])->assertCreated()->json('data.order.id');
        $refused = function (string $code, string $status, array $kinds, array $orders, array $replaced) use ($request): void {
            foreach ($kinds as $asking) {
                foreach ($orders as $orderId) {
                    foreach ($replaced as $id) {
                        $this->assertRefused($request, $asking, $this->bodyFor($asking, $orderId, $id), $code, $status);
                    }
                }
            }
        };
        [$pending, $declined] = [strtoupper($kind).'_REQUESTED', strtoupper($kind).'_DECLINED'];
        $otherOrders = [$wrong, $foreignOrder, 999999];

        $refused('ORDER_CHANGED', 'ISSUED', self::KINDS, $otherOrders, [null]);
        // Also a request about this order that a colleague has withdrawn since.
        $withdrawn = $this->ask($kind, $request, $order);
        $this->answer($this->procurement, $request, "$kind/withdraw", $withdrawn);
        $refused('ORDER_CHANGED', 'ISSUED', self::KINDS, [$order], [$withdrawn, $confirmed, $foreign, 999999]);

        $first = $this->ask($kind, $request, $order);
        // The order is compared first; then the same kind is already waiting, whatever the screen showed.
        $refused('ORDER_CHANGED', $pending, self::KINDS, $otherOrders, [null, $first]);
        $refused('ORDER_UNSETTLED', $pending, [$kind], [$order], [null, $first, 999999]);
        // The other kind replaces it, but only if the screen showed it.
        $refused('ORDER_CHANGED', $pending, [$other], [$order], [null, $confirmed, $foreign, 999999]);

        $this->answer($this->alpha, $request, "$kind/decline", $first);
        $second = $this->ask($kind, $request, $order, $first);
        $refused('ORDER_CHANGED', $pending, [$other], [$order], [null, $first]);
        $this->answer($this->alpha, $request, "$kind/decline", $second);
        $refused('ORDER_CHANGED', $declined, self::KINDS, $otherOrders, [$second]);
        $refused('ORDER_CHANGED', $declined, self::KINDS, [$order], [null, $first, $confirmed, $foreign, 999999]);

        $third = $this->ask($other, $request, $order, $second);
        $refused('ORDER_UNSETTLED', strtoupper($other).'_REQUESTED', [$other], [$order], [null, $second, $third]);
        $refused('ORDER_CHANGED', strtoupper($other).'_REQUESTED', [$kind], [$order], [null, $first, $second]);

        $this->ask($kind, $request, $order, $third);
    }

    public function test_an_old_screen_never_touches_the_real_order_recorded_since(): void
    {
        $request = $this->approved();
        $wrong = $this->recorded($request);
        $cancellation = $this->ask('cancellation', $request, $wrong);
        $confirmed = $this->ask('correction', $request, $wrong, $cancellation);
        $this->answer($this->alpha, $request, 'correction/confirm', $confirmed);

        // A record form opened before the first order, sent or repeated after its correction was confirmed.
        $before = $this->everything();
        $response = $this->assertApiError($this->record($request), 409, 'ORDER_CHANGED');
        $this->assertSame(['current_status' => 'APPROVED'], $response->json('details'));
        $this->assertSame($before, $this->everything(), 'No order and no entry');

        $real = $this->record($request, ['previous_order_id' => $wrong])->assertCreated()->json('data.order.id');
        $old = function (string $status) use ($request, $wrong, $cancellation, $confirmed): void {
            foreach (self::PATHS as $path) {
                foreach (in_array($path, self::KINDS, true) ? [null, $cancellation, $confirmed] : [$cancellation, $confirmed] as $id) {
                    $this->assertRefused($request, $path, $this->bodyFor($path, $wrong, $id), 'ORDER_CHANGED', $status);
                }
            }
        };

        $old('ISSUED');
        foreach (self::KINDS as $kind) {
            foreach ([$cancellation, $confirmed] as $id) {
                $this->assertRefused($request, $kind, $this->bodyFor($kind, $real, $id), 'ORDER_CHANGED', 'ISSUED', 'the first request about the real order replaces none');
            }
        }
        $asked = null;
        foreach (['cancellation', 'correction'] as $kind) {
            $asked = $this->ask($kind, $request, $real, $asked);
            $old(strtoupper($kind).'_REQUESTED');
            $this->answer($this->alpha, $request, "$kind/decline", $asked);
            $old(strtoupper($kind).'_DECLINED');
        }
    }

    // --- Who ------------------------------------------------------------------------------------

    public function test_the_role_is_decided_first_then_visibility_then_the_input(): void
    {
        $request = $this->approved();
        $order = $this->recorded($request);
        $asked = $this->ask('correction', $request, $order);
        $draft = $this->draftFor($this->owner);
        $finance = $this->finance();
        $before = $this->everything();
        $forbidden = ['code' => 'FORBIDDEN_ROLE', 'message' => 'Your role cannot perform this action.'];

        foreach (self::PATHS as $path) {
            // Alpha approved the request, Procurement asked, and the owner owns it.
            $wrongRoles = [$this->owner, $this->isForManager($path) ? $this->procurement : $this->alpha, $finance];
            foreach ([$this->bodyFor($path, $order, $asked), []] as $body) {
                foreach ($wrongRoles as $user) {
                    foreach ([$request, $draft, 999999] as $on) {
                        $this->assertSame($forbidden, $this->about($user, $on, $path, $body)->assertStatus(403)->json(), "$path, {$user->role->value}");
                    }
                }
                foreach ([$draft, 999999] as $on) {
                    $this->assertApiError($this->about($this->actor($path), $on, $path, $body), 404, 'NOT_FOUND');
                }
            }
        }
        $this->assertSame($before, $this->everything(), 'Nothing stored');
    }

    public function test_every_action_needs_a_login(): void
    {
        $request = $this->requestIn(RequestStatus::Approved);

        foreach (self::PATHS as $path) {
            $this->assertApiError($this->postJson("/api/requests/{$request->id}/order/$path"), 401, 'UNAUTHENTICATED');
        }
    }

    /** Runs the decline and the confirmation as each of these Managers, who must be refused. */
    private function assertNotTheApprover(PurchaseRequest $request, string $kind, int $asked, User ...$managers): void
    {
        foreach ($managers as $manager) {
            foreach (["$kind/decline", "$kind/confirm"] as $path) {
                $before = $this->everything();
                $response = $this->assertApiError($this->about($manager, $request, $path, $this->bodyFor($path, 0, $asked)), 403, 'NOT_ASSIGNED_MANAGER');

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
            $asked = null;
            foreach (['cancellation', 'correction'] as $kind) {
                $asked = $this->ask($kind, $request, $order, $asked);
                $this->assertNotTheApprover($request, $kind, $asked, ...$others);
                $this->answer($approver, $request, "$kind/decline", $asked);
            }

            $confirmed = $this->ask('correction', $request, $order, $asked);
            $this->assertNotTheApprover($request, 'correction', $confirmed, ...$others);
            $this->answer($approver, $request, 'correction/confirm', $confirmed);

            $real = $this->recorded($request, $order);
            $this->answer($approver, $request, 'cancellation/confirm', $this->ask('cancellation', $request, $real));
        }
    }

    // --- Atomicity ------------------------------------------------------------------------------

    #[TestWith(['correction'])]
    #[TestWith(['cancellation'])]
    public function test_a_failing_write_leaves_neither_a_status_nor_an_entry_nor_a_release(string $last): void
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
        $paths = [
            'correction', 'correction/withdraw', 'cancellation', 'cancellation/withdraw', 'cancellation', 'correction', 'cancellation', 'cancellation/decline',
            'correction', 'correction/decline', $last, "$last/confirm",
        ];
        foreach ($paths as $path) {
            $body = $this->bodyFor($path, $order, $asked);
            $before = $this->everything();

            // Whichever is written last, the ones before it must not stay.
            $writes = ['insert into `audit_entries`', 'update `purchase_orders`', ...($path === 'cancellation/confirm' ? ['update `budgets`'] : [])];
            foreach ($writes as $failing) {
                $reached = 0;
                $this->about($this->actor($path), $request, $path, $body)->assertStatus(500);
                $this->assertSame([1, $before], [$reached, $this->everything()], "$path, $failing");
            }
            $failing = null;

            $this->about($this->actor($path), $request, $path, $body)->assertOk();
            $asked = match (true) {
                in_array($path, self::KINDS, true) => DB::table('audit_entries')->max('id'),
                str_ends_with($path, '/withdraw') => null,
                default => $asked,
            };
        }
    }
}
