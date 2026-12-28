<?php

namespace Tests\Feature\Overview;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/overview (contract §2.6, §3.5): the same figures for Procurement and every Manager, over
 * every non-draft request; only needs_action belongs to the caller.
 *
 * requestIn() writes no audit entries, so log() adds the ones a test needs, at a chosen time.
 */
class OverviewTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-17 12:00:00';

    private const NOTHING_WAITING = ['total' => 0, 'items' => []];

    private User $owner;

    private User $procurement;

    private User $managerA;

    private User $managerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::NOW);

        $this->owner = User::factory()->employee()->create(['name' => 'Employee E']);
        $this->procurement = $this->procurement();
        $this->managerA = $this->manager();
        $this->managerB = $this->manager();
    }

    private function overview(User $user): array
    {
        return $this->actingAs($user)->getJson('/api/overview')->assertOk()->json('data');
    }

    /** Records $event on $request as if it happened at $at (UTC), then returns to the current test time. */
    private function log(PurchaseRequest $request, AuditEvent $event, string $at): void
    {
        $now = now();
        $this->travelTo($at);

        match ($event) {
            AuditEvent::Submitted => AuditEntry::record($request, $event, RequestStatus::Draft, RequestStatus::Submitted, $this->owner),
            AuditEvent::Forwarded => AuditEntry::record($request, $event, RequestStatus::Submitted, RequestStatus::PendingApproval, $this->procurement, restrictedDetails: [
                // What ForwardRequest snapshots; without a Manager, as entries older than assignment.
                'selected_quotation_id' => $request->selected_quotation_id,
                'supplier_name' => 'Fixture Supplier',
                'total_amount' => '3100.00',
                'currency' => $request->currency,
                'recommendation_reason' => $request->recommendation_reason,
                'quotation_revision' => 1,
            ]),
            AuditEvent::Approved => AuditEntry::record($request, $event, RequestStatus::PendingApproval, RequestStatus::Approved, $this->managerA),
            AuditEvent::Rejected => AuditEntry::record($request, $event, RequestStatus::PendingApproval, RequestStatus::Rejected, $this->managerA, 'No budget'),
        };

        $this->travelTo($now);
    }

    private function submittedAt(string $at): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $this->log($request, AuditEvent::Submitted, $at);

        return $request;
    }

    private function pendingSince(string $forwardedAt, ?User $manager, string $submittedAt = '2026-11-02 08:00:00'): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::PendingApproval, $this->owner, $manager);
        $this->log($request, AuditEvent::Submitted, $submittedAt);
        $this->log($request, AuditEvent::Forwarded, $forwardedAt);

        return $request;
    }

    /** A forwarded request in $currency whose selected quotation is $amount, next to an unselected one. */
    private function forwardedWorth(string $currency, string $amount, RequestStatus $status = RequestStatus::Approved): PurchaseRequest
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $request->forceFill(['currency' => $currency])->save();

        $this->quotationOn($request, $this->supplier('Not chosen'), '7777.77');
        $selected = $this->quotationOn($request, $this->supplier('Chosen'), $amount);

        $request->forceFill([
            'status' => $status,
            'selected_quotation_id' => $selected->id,
            'recommendation_reason' => 'Best offer',
            'assigned_manager_id' => $this->managerA->id,
            'approval_levels' => 1,
            'current_approval_level' => 1,
        ])->save();

        return $request;
    }

    private function ids(array $overview): array
    {
        return array_column($overview['needs_action']['items'], 'id');
    }

    /** Checks every month's shape; returns the months with at least one event, keyed by month: [submitted, approved, rejected]. */
    private function activeMonths(array $overview): array
    {
        $active = [];
        foreach ($overview['monthly'] as $row) {
            $this->assertSame(['month', 'submitted', 'approved', 'rejected'], array_keys($row));
            $figures = [$row['submitted'], $row['approved'], $row['rejected']];
            if ($figures !== [0, 0, 0]) {
                $active[$row['month']] = $figures;
            }
        }

        return $active;
    }

    // --- Access and shape ---------------------------------------------------------------------------

    public function test_a_guest_is_unauthenticated_and_an_employee_is_forbidden(): void
    {
        $this->submittedAt('2026-12-01 09:00:00');

        $this->assertApiError($this->getJson('/api/overview'), 401, 'UNAUTHENTICATED');
        $this->assertApiError($this->actingAs($this->owner)->getJson('/api/overview'), 403, 'FORBIDDEN_ROLE');
    }

    public function test_staff_get_exactly_the_documented_body(): void
    {
        $submitted = $this->submittedAt('2026-12-03 10:15:30');
        $pending = $this->pendingSince('2026-12-02 13:05:40', $this->managerA);

        $figures = [
            'status_counts' => ['SUBMITTED' => 1, 'PENDING_APPROVAL' => 1, 'APPROVED' => 0, 'REJECTED' => 0],
            'unassigned_pending' => 0,
            'monthly' => [
                ...array_map(
                    fn (string $month) => ['month' => $month, 'submitted' => 0, 'approved' => 0, 'rejected' => 0],
                    ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'],
                ),
                ['month' => '2026-11', 'submitted' => 1, 'approved' => 0, 'rejected' => 0],
                ['month' => '2026-12', 'submitted' => 1, 'approved' => 0, 'rejected' => 0],
            ],
            'approved_value' => [],
        ];
        $item = fn (PurchaseRequest $request, array $values) => [
            'id' => $request->id,
            'title' => 'Laptops for new hires',
            'status' => $values['status'],
            'owner' => ['id' => $this->owner->id, 'name' => 'Employee E'],
            'currency' => 'EUR',
            'selected_amount' => $values['selected_amount'],
            'waiting_since' => $values['waiting_since'],
            'approval_level' => $values['approval_level'],
        ];

        $waiting = [
            'Procurement' => [$this->procurement, [$item($submitted, ['status' => 'SUBMITTED', 'selected_amount' => null, 'waiting_since' => '2026-12-03T10:15:30Z', 'approval_level' => null])]],
            'assigned Manager' => [$this->managerA, [$item($pending, ['status' => 'PENDING_APPROVAL', 'selected_amount' => '3100.00', 'waiting_since' => '2026-12-02T13:05:40Z', 'approval_level' => 1])]],
            'other Manager' => [$this->managerB, []],
        ];

        // assertSame: exactly these keys, in this order, with these types (integers, decimal strings).
        foreach ($waiting as $case => [$user, $items]) {
            $this->assertSame(
                ['data' => [...$figures, 'needs_action' => ['total' => count($items), 'items' => $items]]],
                $this->actingAs($user)->getJson('/api/overview')->assertOk()->json(),
                $case,
            );
        }
    }

    public function test_the_response_is_never_cached(): void
    {
        foreach ([$this->procurement, $this->managerA] as $user) {
            $cacheControl = (string) $this->actingAs($user)->getJson('/api/overview')->assertOk()->headers->get('Cache-Control');

            $this->assertStringContainsString('no-store', $cacheControl, $user->role->value);
        }
    }

    public function test_an_empty_database_gives_zeros_and_empty_lists(): void
    {
        foreach ([$this->procurement, $this->managerA] as $user) {
            $response = $this->actingAs($user)->getJson('/api/overview')->assertOk();
            $data = $response->json('data');

            $this->assertSame(['SUBMITTED' => 0, 'PENDING_APPROVAL' => 0, 'APPROVED' => 0, 'REJECTED' => 0], $data['status_counts']);
            $this->assertSame(0, $data['unassigned_pending']);
            $this->assertCount(12, $data['monthly']);
            $this->assertSame([], $this->activeMonths($data));
            $this->assertSame(self::NOTHING_WAITING, $data['needs_action']);
            // JSON arrays, not objects: decoding cannot tell [] from {}.
            $this->assertStringContainsString('"approved_value":[]', $response->getContent());
            $this->assertStringContainsString('"items":[]', $response->getContent());
        }
    }

    // --- Figures ------------------------------------------------------------------------------------

    public function test_only_needs_action_differs_between_procurement_and_managers(): void
    {
        // Every figure is non-zero, and most of it belongs to managerA.
        $submitted = $this->submittedAt('2026-12-01 09:00:00');
        $this->pendingSince('2026-12-02 09:00:00', null);
        $ofA = $this->pendingSince('2026-12-03 09:00:00', $this->managerA);
        $ofB = $this->pendingSince('2026-12-04 09:00:00', $this->managerB);
        $this->log($this->forwardedWorth('USD', '4100.50'), AuditEvent::Approved, '2026-12-05 09:00:00');
        $this->log($this->forwardedWorth('EUR', '10.00', RequestStatus::Rejected), AuditEvent::Rejected, '2026-12-06 09:00:00');

        $procurement = $this->overview($this->procurement);
        $managerA = $this->overview($this->managerA);
        $managerB = $this->overview($this->managerB);

        $this->assertSame([$submitted->id], $this->ids($procurement));
        $this->assertSame([$ofA->id], $this->ids($managerA));
        $this->assertSame([$ofB->id], $this->ids($managerB));
        $this->assertSame([1, 1, 1], array_map(fn (array $overview) => $overview['needs_action']['total'], [$procurement, $managerA, $managerB]));

        unset($procurement['needs_action'], $managerA['needs_action'], $managerB['needs_action']);
        $this->assertSame(['SUBMITTED' => 1, 'PENDING_APPROVAL' => 3, 'APPROVED' => 1, 'REJECTED' => 1], $procurement['status_counts']);
        $this->assertSame(1, $procurement['unassigned_pending']);
        $this->assertSame(['2026-11' => [3, 0, 0], '2026-12' => [1, 1, 1]], $this->activeMonths($procurement));
        $this->assertSame([['currency' => 'USD', 'total_amount' => '4100.50']], $procurement['approved_value']);
        $this->assertSame($procurement, $managerA);
        $this->assertSame($procurement, $managerB);
    }

    public function test_drafts_change_nothing(): void
    {
        $this->submittedAt('2026-12-01 09:00:00');
        $this->pendingSince('2026-12-02 09:00:00', $this->managerA);
        $before = [$this->overview($this->procurement), $this->overview($this->managerA)];

        foreach ([$this->draftFor($this->owner), $this->draftFor($this->employee(), complete: false, items: [])] as $draft) {
            AuditEntry::record($draft, AuditEvent::Created, null, RequestStatus::Draft, $draft->owner);
        }

        $this->assertSame($before, [$this->overview($this->procurement), $this->overview($this->managerA)]);
        $this->assertNotContains('DRAFT', $this->allKeys($before));
    }

    public function test_each_status_count_equals_the_total_of_the_filtered_request_list(): void
    {
        // A different number per status, so no two figures can be swapped unnoticed.
        $expected = ['SUBMITTED' => 3, 'PENDING_APPROVAL' => 4, 'APPROVED' => 2, 'REJECTED' => 1];
        foreach ($expected as $status => $count) {
            for ($i = 0; $i < $count; $i++) {
                // Alternating Managers (or none): the figures are not personal.
                $this->requestIn(RequestStatus::from($status), null, [$this->managerA, $this->managerB, null][$i % 3]);
            }
        }
        $this->draftFor($this->owner);

        foreach ([$this->procurement, $this->managerA, $this->managerB] as $user) {
            $counts = $this->overview($user)['status_counts'];

            $this->assertSame($expected, $counts);
            foreach ($counts as $status => $count) {
                $this->assertSame(
                    $this->actingAs($user)->getJson("/api/requests?status=$status")->assertOk()->json('meta.total'),
                    $count,
                    "{$user->role->value} $status",
                );
            }
        }
    }

    public function test_unassigned_pending_counts_only_pending_requests_without_a_manager(): void
    {
        $this->requestIn(RequestStatus::PendingApproval);
        $this->requestIn(RequestStatus::PendingApproval);
        $this->requestIn(RequestStatus::PendingApproval, null, $this->managerA);
        // None of these has a Manager either, but none is pending.
        $this->requestIn(RequestStatus::Submitted);
        $this->requestIn(RequestStatus::Approved);
        $this->requestIn(RequestStatus::Rejected);
        $this->draftFor($this->owner);

        $this->assertSame(2, $this->overview($this->procurement)['unassigned_pending']);
        $this->assertSame(2, $this->overview($this->managerA)['unassigned_pending']);
    }

    public function test_monthly_splits_at_the_month_boundary_and_covers_twelve_months_across_the_year(): void
    {
        // The 31st: 11 months before it is "31 February", which overflows into March.
        $this->travelTo('2027-01-31 23:59:59');

        $this->submittedAt('2026-01-31 23:59:59'); // 13th month back: out
        $this->submittedAt('2026-02-01 00:00:00'); // first second of the 12th: in
        $this->submittedAt('2026-11-30 23:59:59');
        $this->submittedAt('2026-12-01 00:00:00');
        $this->submittedAt('2026-12-31 23:59:59');
        $this->submittedAt('2027-01-01 00:00:00');
        $this->submittedAt('2027-01-31 23:59:59'); // now

        $overview = $this->overview($this->procurement);

        $this->assertSame(
            ['2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12', '2027-01'],
            array_column($overview['monthly'], 'month'),
        );
        $this->assertSame([
            '2026-02' => [1, 0, 0],
            '2026-11' => [1, 0, 0],
            '2026-12' => [2, 0, 0],
            '2027-01' => [2, 0, 0],
        ], $this->activeMonths($overview));
        // Only the chart is limited to 12 months.
        $this->assertSame(7, $overview['status_counts']['SUBMITTED']);
    }

    public function test_an_entry_after_the_current_month_adds_no_thirteenth_month(): void
    {
        // The month can roll over between reading the clock and reading the entries.
        $this->submittedAt('2026-12-31 23:59:59'); // still the current month
        $this->submittedAt('2027-01-01 00:00:00');
        $this->log($this->requestIn(RequestStatus::Approved), AuditEvent::Approved, '2027-02-10 09:00:00');

        $overview = $this->overview($this->procurement);

        $this->assertCount(12, $overview['monthly']);
        $this->assertSame(['2026-01', '2026-12'], [$overview['monthly'][0]['month'], $overview['monthly'][11]['month']]);
        $this->assertSame(['2026-12' => [1, 0, 0]], $this->activeMonths($overview));
    }

    public function test_decisions_count_in_the_month_they_were_made(): void
    {
        $approved = $this->requestIn(RequestStatus::Approved, $this->owner, $this->managerA);
        $this->log($approved, AuditEvent::Submitted, '2026-09-30 10:00:00');
        $this->log($approved, AuditEvent::Forwarded, '2026-10-05 10:00:00');
        $this->log($approved, AuditEvent::Approved, '2026-12-01 10:00:00');

        $rejected = $this->requestIn(RequestStatus::Rejected, $this->owner, $this->managerA);
        $this->log($rejected, AuditEvent::Submitted, '2026-09-15 10:00:00');
        $this->log($rejected, AuditEvent::Forwarded, '2026-10-06 10:00:00');
        $this->log($rejected, AuditEvent::Rejected, '2026-11-20 10:00:00');

        // FORWARDED (October) is not charted.
        $expected = ['2026-09' => [2, 0, 0], '2026-11' => [0, 0, 1], '2026-12' => [0, 1, 0]];

        $this->assertSame($expected, $this->activeMonths($this->overview($this->procurement)));
        $this->assertSame($expected, $this->activeMonths($this->overview($this->managerB)));
    }

    public function test_approved_value_sums_selected_quotations_per_currency_as_exact_strings(): void
    {
        // Created in neither alphabetical order nor grouped by currency.
        $this->forwardedWorth('USD', '4100.50');
        $this->forwardedWorth('EUR', '0.10');
        $this->forwardedWorth('GBP', '9999999999.99');
        $this->forwardedWorth('EUR', '0.20');
        $this->forwardedWorth('GBP', '9999999999.99');
        // Not approved: not counted.
        $this->forwardedWorth('EUR', '500.00', RequestStatus::PendingApproval);
        $this->forwardedWorth('USD', '600.00', RequestStatus::Rejected);

        $expected = [
            ['currency' => 'EUR', 'total_amount' => '0.30'],
            ['currency' => 'GBP', 'total_amount' => '19999999999.98'],
            ['currency' => 'USD', 'total_amount' => '4100.50'],
        ];

        $this->assertSame($expected, $this->overview($this->procurement)['approved_value']);
        $this->assertSame($expected, $this->overview($this->managerB)['approved_value']);
    }

    // --- needs_action -------------------------------------------------------------------------------

    public function test_procurement_sees_submitted_requests_longest_waiting_first(): void
    {
        $third = $this->submittedAt('2026-12-05 09:00:00');
        $first = $this->submittedAt('2026-12-03 09:00:00');
        $second = $this->submittedAt('2026-12-04 09:00:00');
        $this->pendingSince('2026-12-01 09:00:00', $this->managerA);
        // A quotation that nobody selected is not a selected amount.
        $this->quotationOn($first, $this->supplier());

        $overview = $this->overview($this->procurement);

        $this->assertSame([$first->id, $second->id, $third->id], $this->ids($overview));
        $this->assertSame(3, $overview['needs_action']['total']);
        $this->assertSame(['2026-12-03T09:00:00Z', '2026-12-04T09:00:00Z', '2026-12-05T09:00:00Z'], array_column($overview['needs_action']['items'], 'waiting_since'));
        $this->assertSame([null, null, null], array_column($overview['needs_action']['items'], 'selected_amount'));
    }

    public function test_at_most_six_items_are_listed_with_ties_broken_by_id_while_total_counts_all(): void
    {
        $tied = [];
        for ($i = 0; $i < 8; $i++) {
            $tied[] = $this->submittedAt('2026-12-05 09:00:00')->id;
        }
        $oldest = $this->submittedAt('2026-12-04 09:00:00')->id;

        $overview = $this->overview($this->procurement);

        $this->assertSame([$oldest, ...array_slice($tied, 0, 5)], $this->ids($overview));
        $this->assertSame(9, $overview['needs_action']['total']);
    }

    public function test_a_manager_sees_only_their_own_pending_requests_longest_forwarded_first(): void
    {
        // Submitted first, forwarded last: the Manager's wait starts at forwarding.
        $later = $this->pendingSince('2026-12-09 09:00:00', $this->managerA, submittedAt: '2026-11-01 09:00:00');
        $earlier = $this->pendingSince('2026-12-08 09:00:00', $this->managerA, submittedAt: '2026-11-20 09:00:00');
        $other = $this->pendingSince('2026-12-01 09:00:00', $this->managerB);
        // Nobody's: a legacy request, a submitted one, and a decided one of managerA.
        $this->pendingSince('2026-12-01 09:00:00', null);
        $this->submittedAt('2026-12-01 09:00:00');
        $this->requestIn(RequestStatus::Approved, $this->owner, $this->managerA);

        $mine = $this->overview($this->managerA);
        $theirs = $this->overview($this->managerB);

        $this->assertSame([$earlier->id, $later->id], $this->ids($mine));
        $this->assertSame(2, $mine['needs_action']['total']);
        $this->assertSame(['2026-12-08T09:00:00Z', '2026-12-09T09:00:00Z'], array_column($mine['needs_action']['items'], 'waiting_since'));
        $this->assertSame(['3100.00', '3100.00'], array_column($mine['needs_action']['items'], 'selected_amount'));
        $this->assertSame([$other->id], $this->ids($theirs));
        $this->assertSame(1, $theirs['needs_action']['total']);
    }

    public function test_a_reassignment_moves_the_item_to_the_new_manager_and_keeps_waiting_since(): void
    {
        $request = $this->pendingSince('2026-12-02 13:05:40', $this->managerA);
        $before = $this->overview($this->managerA)['needs_action'];
        $this->assertSame([$request->id], array_column($before['items'], 'id'));
        $this->assertSame('2026-12-02T13:05:40Z', $before['items'][0]['waiting_since']);
        $this->assertSame(self::NOTHING_WAITING, $this->overview($this->managerB)['needs_action']);

        $this->travelTo('2026-12-18 09:00:00');
        $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/assignment", [
            'level' => 1,
            'assigned_manager_id' => $this->managerB->id,
            'expected_assigned_manager_id' => $this->managerA->id,
            'reason' => 'On leave',
        ])->assertOk();

        $this->assertSame(self::NOTHING_WAITING, $this->overview($this->managerA)['needs_action']);
        // The very same item, waiting_since included.
        $this->assertSame($before, $this->overview($this->managerB)['needs_action']);
    }

    // --- Two-level approval -------------------------------------------------------------------------

    public function test_a_first_approval_of_a_two_level_request_is_not_an_approval(): void
    {
        $request = $this->pendingSince('2026-12-02 09:00:00', $this->managerA);
        // Written directly, at chosen times: these are the figures' tests, not the workflow's.
        DB::table('purchase_requests')->where('id', $request->id)->update([
            'approval_levels' => 2, 'current_approval_level' => 2, 'approval_threshold' => '1000.00', 'second_manager_id' => $this->managerB->id,
        ]);
        $decision = fn (string $event, string $toStatus, User $manager, int $level) => DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => $event, 'from_status' => 'PENDING_APPROVAL', 'to_status' => $toStatus,
            'actor_id' => $manager->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'approval_level' => $level,
        ]);
        $decision('LEVEL_1_APPROVED', 'PENDING_APPROVAL', $this->managerA, 1);

        foreach ([$this->procurement, $this->managerA, $this->managerB] as $user) {
            $overview = $this->overview($user);

            $this->assertSame(['SUBMITTED' => 0, 'PENDING_APPROVAL' => 1, 'APPROVED' => 0, 'REJECTED' => 0], $overview['status_counts']);
            $this->assertSame(['2026-11' => [1, 0, 0]], $this->activeMonths($overview));
            $this->assertSame([], $overview['approved_value']);
        }

        // The final approval counts, once.
        DB::table('purchase_requests')->where('id', $request->id)->update(['status' => 'APPROVED']);
        $decision('APPROVED', 'APPROVED', $this->managerB, 2);

        $overview = $this->overview($this->procurement);
        $this->assertSame(1, $overview['status_counts']['APPROVED']);
        $this->assertSame(['2026-11' => [1, 0, 0], '2026-12' => [0, 1, 0]], $this->activeMonths($overview));
        $this->assertSame([['currency' => 'EUR', 'total_amount' => '3100.00']], $overview['approved_value']);
    }

    // --- Queries ------------------------------------------------------------------------------------

    public function test_the_query_count_does_not_grow_with_the_number_of_items(): void
    {
        $queries = function (User $user, int $items): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $overview = $this->overview($user);
            DB::disableQueryLog();

            $this->assertCount($items, $overview['needs_action']['items']);

            return count(DB::getQueryLog());
        };
        // Each request has its own owner (and quotation), so a lazy load would cost a query per item.
        $add = function (): void {
            $this->log($this->requestIn(RequestStatus::Submitted), AuditEvent::Submitted, '2026-12-01 09:00:00');
            $this->log($this->requestIn(RequestStatus::PendingApproval, null, $this->managerA), AuditEvent::Forwarded, '2026-12-01 09:00:00');
        };

        $add();
        $one = [$queries($this->procurement, 1), $queries($this->managerA, 1)];

        for ($i = 0; $i < 5; $i++) {
            $add();
        }

        $this->assertSame($one, [$queries($this->procurement, 6), $queries($this->managerA, 6)]);
    }
}
