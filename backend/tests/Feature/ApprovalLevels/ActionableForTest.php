<?php

namespace Tests\Feature\ApprovalLevels;

use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Awaiting my decision now", asked in three places that must agree: the list filter
 * actionable_for=me, the Overview's needs_action, and allowed_actions. assigned_to=me is something
 * else (the level-1 Manager, in any status) and keeps its meaning. approver=me is the Manager at
 * either level, in any status.
 */
class ActionableForTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    /** @return list<int> ids of the requests the list returns, ascending */
    private function listed(User $as, string $query): array
    {
        $ids = array_column($this->actingAs($as)->getJson("/api/requests?$query")->assertOk()->json('data'), 'id');
        sort($ids);

        return $ids;
    }

    private function needsAction(User $as): array
    {
        return $this->actingAs($as)->getJson('/api/overview')->assertOk()->json('data.needs_action');
    }

    /** One request in every state that matters, by name. */
    private function oneOfEach(): array
    {
        $requests = [
            'submitted' => $this->quoted('10000.00'),
            'level 1 of 1' => $this->oneLevel(),
            'level 1 of 2' => $this->atLevel1(),
            'level 2 of 2' => $this->atLevel2(),
            'approved at level 2' => $this->atLevel2(),
            'rejected at level 1' => $this->atLevel1(),
            'rejected at level 2' => $this->atLevel2(),
            'level 1 now with Gamma' => $this->atLevel1(),
            'level 2 now with Gamma' => $this->atLevel2(),
            'legacy with Alpha' => $this->legacy($this->alpha),
            'legacy with no Manager' => $this->legacy(null),
        ];
        $this->approve($this->beta, $requests['approved at level 2'], 2)->assertOk();
        $this->reject($this->alpha, $requests['rejected at level 1'], 1)->assertOk();
        $this->reject($this->beta, $requests['rejected at level 2'], 2)->assertOk();
        $this->assign($requests['level 1 now with Gamma'], 1, $this->gamma, $this->alpha)->assertOk();
        $this->assign($requests['level 2 now with Gamma'], 2, $this->gamma, $this->beta)->assertOk();

        return $requests;
    }

    /** @param  array<string, PurchaseRequest>  $requests */
    private function idsOf(array $requests, array $names): array
    {
        $ids = array_map(fn (string $name) => $requests[$name]->id, $names);
        sort($ids);

        return $ids;
    }

    public function test_the_filter_the_overview_and_allowed_actions_always_agree(): void
    {
        $requests = $this->oneOfEach();
        $expected = [
            [$this->alpha, ['level 1 of 1', 'level 1 of 2', 'legacy with Alpha']],
            [$this->beta, ['level 2 of 2']],
            [$this->gamma, ['level 1 now with Gamma', 'level 2 now with Gamma']],
        ];

        foreach ($expected as [$manager, $names]) {
            $ids = $this->idsOf($requests, $names);

            $this->assertSame($ids, $this->listed($manager, 'actionable_for=me'), "$manager->name: filter");

            $waiting = $this->needsAction($manager);
            $waitingIds = array_column($waiting['items'], 'id');
            sort($waitingIds);
            $this->assertSame($ids, $waitingIds, "$manager->name: overview");
            $this->assertSame(count($ids), $waiting['total']);

            foreach ($requests as $name => $request) {
                $this->assertSame(
                    in_array($request->id, $ids, true) ? ['approve', 'reject'] : [],
                    $this->detail($manager, $request)['allowed_actions'],
                    "$manager->name: allowed_actions on '$name'",
                );
            }
        }
    }

    public function test_a_first_approval_moves_the_request_from_one_inbox_to_the_other_but_not_out_of_assigned_to_me(): void
    {
        $request = $this->atLevel1();
        $views = fn (User $manager) => [$this->listed($manager, 'actionable_for=me'), $this->listed($manager, 'assigned_to=me')];

        $this->assertSame([[$request->id], [$request->id]], $views($this->alpha));
        $this->assertSame([[], []], $views($this->beta));

        $this->approve($this->alpha, $request, 1)->assertOk();
        $this->assertSame([[], [$request->id]], $views($this->alpha), 'Alpha still finds it as assigned');
        $this->assertSame([[$request->id], []], $views($this->beta), 'assigned_to is the level-1 Manager only');

        $this->approve($this->beta, $request, 2)->assertOk();
        $this->assertSame([[], [$request->id]], $views($this->alpha));
        $this->assertSame([[], []], $views($this->beta));
        $this->assertSame([$request->id], $this->listed($this->alpha, 'assigned_to=me&status=APPROVED'));
    }

    public function test_it_implies_pending_and_combines_with_the_other_filters_as_and(): void
    {
        $level1 = $this->atLevel1();
        $level2 = $this->atLevel2();

        $this->assertSame([$level1->id], $this->listed($this->alpha, 'actionable_for=me&status=PENDING_APPROVAL'));
        foreach (['SUBMITTED', 'APPROVED', 'REJECTED', 'DRAFT'] as $status) {
            $this->assertSame([], $this->listed($this->alpha, "actionable_for=me&status=$status"), $status);
        }

        $this->assertSame([$level1->id], $this->listed($this->alpha, 'actionable_for=me&assigned_to=me'));
        $this->assertSame([$level1->id, $level2->id], $this->listed($this->alpha, 'assigned_to=me'));
        $this->assertSame([$level2->id], $this->listed($this->beta, 'actionable_for=me'));
        $this->assertSame([], $this->listed($this->beta, 'actionable_for=me&assigned_to=me'));
        $this->assertSame([], $this->listed($this->alpha, 'actionable_for=me&assigned_to=none'));
    }

    public function test_only_managers_may_use_these_filters_and_only_with_me(): void
    {
        foreach (['actionable_for', 'approver'] as $filter) {
            foreach ([$this->procurement, $this->owner] as $user) {
                $response = $this->assertApiError($this->actingAs($user)->getJson("/api/requests?$filter=me"), 422, 'VALIDATION_FAILED');
                $this->assertSame([$filter], array_keys($response->json('errors')), $user->role->value);
            }
            foreach (['none', $this->alpha->id, 'ME', '1'] as $value) {
                $response = $this->assertApiError($this->actingAs($this->alpha)->getJson("/api/requests?$filter=$value"), 422, 'VALIDATION_FAILED');
                $this->assertSame([$filter], array_keys($response->json('errors')), "$filter=$value");
            }
        }
    }

    // --- approver=me --------------------------------------------------------------------------------

    public function test_approver_finds_the_requests_of_either_level_in_every_status(): void
    {
        $requests = $this->oneOfEach();
        $twoLevels = ['level 1 of 2', 'level 2 of 2', 'approved at level 2', 'rejected at level 1', 'rejected at level 2'];

        foreach ([
            // Level 1 went to Gamma on one request; Alpha still gave the first approval on the other.
            [$this->alpha, ['level 1 of 1', ...$twoLevels, 'level 2 now with Gamma', 'legacy with Alpha']],
            // The reverse; and 'level 1 of 2', where Beta's turn has not come.
            [$this->beta, [...$twoLevels, 'level 1 now with Gamma']],
            [$this->gamma, ['level 1 now with Gamma', 'level 2 now with Gamma']],
        ] as [$manager, $names]) {
            $this->assertSame($this->idsOf($requests, $names), $this->listed($manager, 'approver=me'), $manager->name);
        }
    }

    public function test_a_level_2_manager_finds_what_they_decided_by_status(): void
    {
        $requests = $this->oneOfEach();

        foreach ([
            'APPROVED' => ['approved at level 2'],
            'REJECTED' => ['rejected at level 1', 'rejected at level 2'],
            'PENDING_APPROVAL' => ['level 1 of 2', 'level 2 of 2', 'level 1 now with Gamma'],
            'SUBMITTED' => [],
        ] as $status => $names) {
            $this->assertSame($this->idsOf($requests, $names), $this->listed($this->beta, "approver=me&status=$status"), $status);
        }
        $this->assertSame([], $this->listed($this->beta, 'assigned_to=me'), 'assigned_to stays level 1 only');
        $this->assertSame([], $this->listed($this->beta, 'approver=me&assigned_to=me'), 'AND');
        $this->assertSame([$requests['level 2 of 2']->id], $this->listed($this->beta, 'approver=me&actionable_for=me'));
    }

    public function test_a_reassignment_moves_the_request_to_the_new_managers_approver_filter(): void
    {
        $request = $this->atLevel1();
        $holders = fn () => array_map(fn (User $manager) => $this->listed($manager, 'approver=me') === [$request->id], [$this->alpha, $this->beta, $this->gamma]);
        $this->assertSame([true, true, false], $holders());

        $this->assign($request, 1, $this->gamma, $this->alpha)->assertOk();
        $this->assertSame([false, true, true], $holders(), 'level 1: Alpha to Gamma');

        $this->approve($this->gamma, $request, 1)->assertOk();
        $this->assign($request, 2, $this->alpha, $this->beta)->assertOk();
        $this->assertSame([true, false, true], $holders(), 'level 2: Beta to Alpha');

        $this->approve($this->alpha, $request, 2)->assertOk();
        $this->assertSame([true, false, true], $holders(), 'unchanged once decided');
        $this->assertSame([$request->id], $this->listed($this->alpha, 'approver=me&status=APPROVED'));
    }

    public function test_list_rows_say_which_level_awaits_whom(): void
    {
        $requests = $this->oneOfEach();
        $rows = array_column($this->actingAs($this->procurement)->getJson('/api/requests')->assertOk()->json('data'), 'approval', 'id');

        foreach ([
            'submitted' => null,
            'level 1 of 1' => ['levels' => 1, 'current_level' => 1, 'second_manager' => null],
            'level 1 of 2' => ['levels' => 2, 'current_level' => 1, 'second_manager' => $this->ref($this->beta)],
            'level 2 of 2' => ['levels' => 2, 'current_level' => 2, 'second_manager' => $this->ref($this->beta)],
            'level 2 now with Gamma' => ['levels' => 2, 'current_level' => 2, 'second_manager' => $this->ref($this->gamma)],
            'legacy with no Manager' => ['levels' => 1, 'current_level' => 1, 'second_manager' => null],
        ] as $name => $approval) {
            $this->assertSame($approval, $rows[$requests[$name]->id], $name);
        }
    }

    // --- Overview -----------------------------------------------------------------------------------

    public function test_waiting_since_is_when_the_request_began_waiting_at_this_level(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $request = $this->quoted('10000.00');
        $procurement = $this->needsAction($this->procurement)['items'][0];
        $this->assertSame(['2026-12-01T09:00:00Z', null], [$procurement['waiting_since'], $procurement['approval_level']]);

        $this->travelTo('2026-12-02 09:00:00');
        $this->forward($request, $this->beta)->assertOk();
        $this->travelTo('2026-12-03 09:00:00');
        $this->assign($request, 1, $this->gamma, $this->alpha)->assertOk();
        $level1 = $this->needsAction($this->gamma)['items'][0];
        $this->assertSame(['2026-12-02T09:00:00Z', 1], [$level1['waiting_since'], $level1['approval_level']], 'Forwarding; a reassignment does not reset it');

        $this->travelTo('2026-12-04 09:00:00');
        $this->approve($this->gamma, $request, 1)->assertOk();
        $this->travelTo('2026-12-05 09:00:00');
        $this->assign($request, 2, $this->alpha, $this->beta)->assertOk();
        $level2 = $this->needsAction($this->alpha)['items'][0];
        $this->assertSame(['2026-12-04T09:00:00Z', 2], [$level2['waiting_since'], $level2['approval_level']], 'The first approval; a reassignment does not reset it');
    }

    public function test_needs_action_lists_the_longest_wait_at_the_current_level_first(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $early = $this->atLevel1(); // forwarded first, first approval last
        $this->travelTo('2026-12-02 09:00:00');
        $late = $this->atLevel2();
        $this->travelTo('2026-12-03 09:00:00');
        $this->approve($this->alpha, $early, 1)->assertOk();

        $this->assertSame([$late->id, $early->id], array_column($this->needsAction($this->beta)['items'], 'id'));
    }

    public function test_a_first_approval_changes_no_shared_figure(): void
    {
        $request = $this->atLevel1();
        $figures = function () {
            $data = $this->actingAs($this->procurement)->getJson('/api/overview')->assertOk()->json('data');
            unset($data['needs_action']);

            return $data;
        };
        $before = $figures();

        $this->approve($this->alpha, $request, 1)->assertOk();
        $this->assertSame($before, $figures());
        $this->assertSame([], $before['approved_value']);

        $this->approve($this->beta, $request, 2)->assertOk();
        $after = $figures();
        $this->assertSame([['currency' => 'EUR', 'total_amount' => '18400.55']], $after['approved_value']);
        $this->assertSame(1, end($after['monthly'])['approved']);
    }
}
