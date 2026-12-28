<?php

namespace Tests\Feature\ApprovalLevels;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Forwarding with one or two Managers: input, the order of the refusals, and what is frozen and audited. */
class TwoLevelForwardTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    private const REQUIRED = 'A second Manager is required: the amount is at or above EUR 10000.00.';

    private const NOT_NEEDED = 'This amount needs one approval; do not choose a second Manager.';

    private const NOT_A_MANAGER = 'The selected user is not a Manager.';

    private const SAME = 'The second Manager must differ from the first.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPeople();
    }

    /** The FORWARDED entry's stored snapshot, with keys sorted (MySQL JSON does not keep their order). */
    private function storedSnapshot(int $requestId): array
    {
        $snapshot = json_decode(DB::table('audit_entries')->where('purchase_request_id', $requestId)->where('event', 'FORWARDED')->value('restricted_details'), true);
        ksort($snapshot);

        return $snapshot;
    }

    public function test_a_two_level_forward_freezes_the_policy_and_both_managers_and_audits_them(): void
    {
        $request = $this->quoted('10000.00');
        $budget = $this->budgetFor($request);
        $quotationId = $request->quotations()->value('id');

        $data = $this->forward($request, $this->beta)->assertOk()->json('data');

        $this->assertSame('PENDING_APPROVAL', $data['status']);
        $this->assertSame($this->ref($this->alpha), $data['assigned_manager']);
        $this->assertSame(['levels' => 2, 'current_level' => 1, 'threshold' => ['amount' => '10000.00', 'currency' => 'EUR'], 'second_manager' => $this->ref($this->beta)], $data['approval']);
        $this->assertSame(['assign_manager', 'assign_second_manager'], $data['allowed_actions']);
        // Only a SUBMITTED request shows what forwarding would apply.
        $this->assertNull($data['approval_policy']);
        $this->assertSame([null], array_column($data['quotations'], 'approval_levels_if_selected'));

        $this->assertSame([
            'approval_levels' => 2,
            'approval_threshold' => '10000.00',
            'assigned_manager_id' => $this->alpha->id,
            'assigned_manager_name' => 'Manager Alpha',
            'budget_department_id' => $budget->department_id,
            'budget_department_name' => $budget->department->name,
            'budget_id' => $budget->id,
            'budget_year' => now()->utc()->year,
            'currency' => 'EUR',
            'quotation_revision' => 1,
            'recommendation_reason' => 'Secret recommendation text',
            'second_manager_id' => $this->beta->id,
            'second_manager_name' => 'Manager Beta',
            'selected_quotation_id' => $quotationId,
            'supplier_name' => 'Confidential Supplier Ltd',
            'total_amount' => '10000.00',
        ], $this->storedSnapshot($request->id));

        $entry = collect($data['history'])->firstWhere('event', 'FORWARDED');
        $this->assertSame(2, $entry['forwarding_snapshot']['approval_levels']);
        $this->assertSame('10000.00', $entry['forwarding_snapshot']['approval_threshold']);
        $this->assertSame($this->ref($this->beta), $entry['forwarding_snapshot']['second_manager']);
        $this->assertNull($entry['approval_level'], 'FORWARDED belongs to no level');
        $this->assertSame([['FORWARDED', null, $this->procurement->id, null]], $this->trail($request));
    }

    public function test_a_one_level_forward_also_freezes_the_threshold_it_was_compared_with(): void
    {
        $request = $this->quoted('9999.99');

        $data = $this->forward($request, null)->assertOk()->json('data');

        $this->assertSame(['levels' => 1, 'current_level' => 1, 'threshold' => ['amount' => '10000.00', 'currency' => 'EUR'], 'second_manager' => null], $data['approval']);
        $this->assertSame(['assign_manager'], $data['allowed_actions']);

        $snapshot = $this->storedSnapshot($request->id);
        $this->assertSame([1, '10000.00', null, null], [$snapshot['approval_levels'], $snapshot['approval_threshold'], $snapshot['second_manager_id'], $snapshot['second_manager_name']]);
        $entry = collect($data['history'])->firstWhere('event', 'FORWARDED');
        $this->assertSame([1, '10000.00', null], [$entry['forwarding_snapshot']['approval_levels'], $entry['forwarding_snapshot']['approval_threshold'], $entry['forwarding_snapshot']['second_manager']]);
    }

    public function test_the_snapshot_keeps_the_second_manager_chosen_at_forwarding(): void
    {
        $request = $this->atLevel1();
        $this->assign($request, 2, $this->gamma, $this->beta)->assertOk();

        $detail = $this->detail($this->procurement, $request);

        $this->assertSame($this->ref($this->gamma), $detail['approval']['second_manager']);
        $this->assertSame($this->ref($this->beta), collect($detail['history'])->firstWhere('event', 'FORWARDED')['forwarding_snapshot']['second_manager']);
    }

    public function test_second_manager_id_must_be_sent_as_null_or_a_positive_integer(): void
    {
        foreach (['9999.99', '10000.00'] as $amount) {
            $request = $this->quoted($amount);
            $before = $this->stored($request);

            // Not sent at all: an old client must not be read as "one level".
            $body = [
                'selected_quotation_id' => $request->quotations()->value('id'), 'recommendation_reason' => 'R',
                'expected_quotation_revision' => 1, 'assigned_manager_id' => $this->alpha->id,
            ];
            $missing = $this->actingAs($this->procurement)->postJson("/api/requests/{$request->id}/forward", $body);
            $this->assertApiError($missing, 422, 'VALIDATION_FAILED');
            $this->assertSame(['second_manager_id'], array_keys($missing->json('errors')));

            foreach ([0, -1, 'x', 1.5, [1]] as $bad) {
                $response = $this->forward($request, null, ['second_manager_id' => $bad]);
                $this->assertApiError($response, 422, 'VALIDATION_FAILED');
                $this->assertSame(['second_manager_id'], array_keys($response->json('errors')), json_encode($bad));
            }

            $this->assertSame($before, $this->stored($request), 'Nothing stored');
        }
    }

    public function test_the_second_manager_refusals_and_their_order(): void
    {
        $two = $this->quoted('10000.00');
        $one = $this->quoted('9999.99');

        $cases = [
            // 6. two levels, none given
            [$two, ['second_manager_id' => null], self::REQUIRED],
            // 7. one level, one given: whoever it is (before 8 and 9)
            [$one, ['second_manager_id' => $this->beta->id], self::NOT_NEEDED],
            [$one, ['second_manager_id' => $this->owner->id], self::NOT_NEEDED],
            [$one, ['second_manager_id' => $this->alpha->id], self::NOT_NEEDED],
            // 8. not a Manager
            [$two, ['second_manager_id' => $this->owner->id], self::NOT_A_MANAGER],
            [$two, ['second_manager_id' => $this->procurement->id], self::NOT_A_MANAGER],
            [$two, ['second_manager_id' => 999999], self::NOT_A_MANAGER],
            // 9. the first Manager again
            [$two, ['second_manager_id' => $this->alpha->id], self::SAME],
        ];

        foreach ($cases as [$request, $overrides, $message]) {
            $this->assertInvalid($request, fn () => $this->forward($request, null, $overrides), ['second_manager_id' => [$message]]);
        }

        // The refused request is untouched and can still be forwarded.
        $this->forward($two, $this->beta)->assertOk();
    }

    public function test_the_existing_refusals_come_before_the_second_manager(): void
    {
        $request = $this->quoted('10000.00');
        $noSecond = fn (array $overrides) => fn () => $this->forward($request, null, $overrides);

        // 5. first Manager, 4. selected quotation, 2. revision
        $this->assertInvalid($request, $noSecond(['assigned_manager_id' => $this->owner->id]), ['assigned_manager_id' => [self::NOT_A_MANAGER]]);
        $this->assertInvalid($request, $noSecond(['selected_quotation_id' => 999999]), ['selected_quotation_id' => ['The selected quotation does not belong to this request.']]);
        $this->assertConflict($request, $noSecond(['expected_quotation_revision' => 0]), 'QUOTATIONS_CHANGED', ['current_status' => 'SUBMITTED']);

        // 1. status
        $this->forward($request, $this->beta)->assertOk();
        $this->assertConflict($request, $noSecond([]), 'ALREADY_FORWARDED', ['current_status' => 'PENDING_APPROVAL']);
    }
}
