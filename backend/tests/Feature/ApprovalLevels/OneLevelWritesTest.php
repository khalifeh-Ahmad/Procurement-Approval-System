<?php

namespace Tests\Feature\ApprovalLevels;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A request below the threshold has one approval level: forwarding stores one level and the threshold
 * that was applied, and decisions and assignments are level-1 entries. Staff responses show the level;
 * Employee responses never do.
 */
class OneLevelWritesTest extends TestCase
{
    use RefreshDatabase;

    /** Never in an Employee response, at any depth. */
    private const LEVEL_KEYS = [
        'approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id', 'approval_level', 'decision_level',
        'approval', 'approval_policy', 'approval_levels_if_selected', 'levels', 'current_level', 'threshold', 'second_manager',
    ];

    /** The request row after a one-level forward, whatever happens to it afterwards. */
    private const ONE_LEVEL = ['approval_levels' => 1, 'current_approval_level' => 1, 'approval_threshold' => '10000.00', 'second_manager_id' => null];

    private User $owner;

    private User $procurement;

    private User $managerA;

    private User $managerB;

    private PurchaseRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->employee();
        $this->procurement = $this->procurement();
        $this->managerA = $this->manager();
        $this->managerB = $this->manager();
        $this->request = $this->requestIn(RequestStatus::Submitted, $this->owner);
        $this->budgetFor($this->request);
    }

    /** Adds a quotation through the API and forwards it to managerA, with $second at level 2 if given. */
    private function forwardWith(string $amount, ?User $second = null): void
    {
        $supplier = Supplier::factory()->create();
        $quotationId = $this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/quotations", [
            'supplier_id' => $supplier->id, 'total_amount' => $amount, 'currency' => $this->request->currency,
        ])->assertCreated()->json('data.quotations.0.id');

        $this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/forward", [
            'selected_quotation_id' => $quotationId,
            'recommendation_reason' => 'Only offer',
            'expected_quotation_revision' => 1,
            'assigned_manager_id' => $this->managerA->id,
            'second_manager_id' => $second?->id,
        ])->assertOk();
    }

    private function levels(): array
    {
        return (array) DB::table('purchase_requests')->where('id', $this->request->id)
            ->first(['approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id']);
    }

    private function auditLevels(): array
    {
        return DB::table('audit_entries')->where('purchase_request_id', $this->request->id)->orderBy('id')
            ->pluck('approval_level', 'event')->all();
    }

    public function test_forwarding_below_the_threshold_writes_one_level_and_the_applied_threshold(): void
    {
        $this->forwardWith('9999.99');

        $this->assertSame(self::ONE_LEVEL, $this->levels());
        // FORWARDED belongs to no level.
        $this->assertSame(['FORWARDED' => null], $this->auditLevels());
    }

    public function test_forwarding_a_large_amount_no_longer_writes_one_level(): void
    {
        $this->forwardWith('250000.00', $this->managerB);

        $this->assertSame(
            ['approval_levels' => 2, 'current_approval_level' => 1, 'approval_threshold' => '10000.00', 'second_manager_id' => $this->managerB->id],
            $this->levels(),
        );
        $this->assertSame(['FORWARDED' => null], $this->auditLevels());
    }

    public function test_assignment_and_decision_are_level_1_entries(): void
    {
        $this->forwardWith('3100.00');

        $this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/assignment", [
            'level' => 1,
            'assigned_manager_id' => $this->managerB->id,
            'expected_assigned_manager_id' => $this->managerA->id,
            'reason' => 'On leave',
        ])->assertOk();

        $this->actingAs($this->managerB)->postJson("/api/requests/{$this->request->id}/approve", ['comment' => 'OK', 'expected_approval_level' => 1])->assertOk();

        $this->assertSame(['FORWARDED' => null, 'MANAGER_REASSIGNED' => 1, 'APPROVED' => 1], $this->auditLevels());
        // Decided at its only level: the request keeps level 1 of 1.
        $this->assertSame(self::ONE_LEVEL, $this->levels());
    }

    public function test_a_rejection_is_a_level_1_entry(): void
    {
        $this->forwardWith('3100.00');

        $this->actingAs($this->managerA)->postJson("/api/requests/{$this->request->id}/reject", ['reason' => 'No budget', 'expected_approval_level' => 1])->assertOk();

        $this->assertSame(['FORWARDED' => null, 'REJECTED' => 1], $this->auditLevels());
    }

    public function test_staff_responses_show_the_one_level_and_employee_responses_expose_nothing_about_levels(): void
    {
        $this->forwardWith('3100.00');
        $this->actingAs($this->managerA)->postJson("/api/requests/{$this->request->id}/approve", ['comment' => 'OK', 'expected_approval_level' => 1])->assertOk();

        foreach ([$this->procurement, $this->managerA] as $user) {
            $detail = $this->actingAs($user)->getJson("/api/requests/{$this->request->id}")->assertOk()->json('data');
            $this->assertSame(
                ['levels' => 1, 'current_level' => 1, 'threshold' => ['amount' => '10000.00', 'currency' => 'EUR'], 'second_manager' => null],
                $detail['approval'],
            );
            $this->assertNull($detail['approval_policy'], 'Only while SUBMITTED');
            $this->assertSame([null], array_column($detail['quotations'], 'approval_levels_if_selected'));
            $this->assertSame(1, $detail['decision']['approval_level']);
            $this->assertSame([null, 1], array_column($detail['history'], 'approval_level'));

            $row = $this->actingAs($user)->getJson('/api/requests')->assertOk()->json('data.0');
            $this->assertSame(['levels' => 1, 'current_level' => 1, 'second_manager' => null], $row['approval']);
        }

        foreach (["/api/requests/{$this->request->id}", '/api/requests'] as $url) {
            $keys = $this->allKeys($this->actingAs($this->owner)->getJson($url)->assertOk()->json());

            $this->assertSame([], array_values(array_intersect(self::LEVEL_KEYS, $keys)), $url);
        }
    }
}
