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
 * Until the threshold policy ships, every request has one approval level, whatever its amount:
 * forwarding writes one level and no threshold (grandfathered), and decisions and assignments are
 * level-1 entries. Nothing about levels reaches an API response yet.
 */
class OneLevelWritesTest extends TestCase
{
    use RefreshDatabase;

    private const LEVEL_KEYS = ['approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id', 'approval_level', 'decision_level'];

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
    }

    /** Adds a quotation through the API and forwards it to managerA. */
    private function forwardWith(string $amount): void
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

    public function test_forwarding_writes_one_grandfathered_level_even_for_a_large_amount(): void
    {
        $this->forwardWith('250000.00');

        $this->assertSame(['approval_levels' => 1, 'current_approval_level' => 1, 'approval_threshold' => null, 'second_manager_id' => null], $this->levels());
        // FORWARDED belongs to no level.
        $this->assertSame(['FORWARDED' => null], $this->auditLevels());
    }

    public function test_assignment_and_decision_are_level_1_entries(): void
    {
        $this->forwardWith('3100.00');

        $this->actingAs($this->procurement)->postJson("/api/requests/{$this->request->id}/assignment", [
            'assigned_manager_id' => $this->managerB->id,
            'expected_assigned_manager_id' => $this->managerA->id,
            'reason' => 'On leave',
        ])->assertOk();

        $this->actingAs($this->managerB)->postJson("/api/requests/{$this->request->id}/approve", ['comment' => 'OK'])->assertOk();

        $this->assertSame(['FORWARDED' => null, 'MANAGER_REASSIGNED' => 1, 'APPROVED' => 1], $this->auditLevels());
        // Decided at its only level: the request keeps level 1 of 1.
        $this->assertSame(['approval_levels' => 1, 'current_approval_level' => 1, 'approval_threshold' => null, 'second_manager_id' => null], $this->levels());
    }

    public function test_a_rejection_is_a_level_1_entry(): void
    {
        $this->forwardWith('3100.00');

        $this->actingAs($this->managerA)->postJson("/api/requests/{$this->request->id}/reject", ['reason' => 'No budget'])->assertOk();

        $this->assertSame(['FORWARDED' => null, 'REJECTED' => 1], $this->auditLevels());
    }

    public function test_no_response_exposes_approval_levels_yet(): void
    {
        $this->forwardWith('3100.00');
        $this->actingAs($this->managerA)->postJson("/api/requests/{$this->request->id}/approve", ['comment' => 'OK'])->assertOk();

        foreach ([$this->procurement, $this->managerA, $this->owner] as $user) {
            foreach (["/api/requests/{$this->request->id}", '/api/requests'] as $url) {
                $keys = $this->allKeys($this->actingAs($user)->getJson($url)->assertOk()->json());

                $this->assertSame([], array_values(array_intersect(self::LEVEL_KEYS, $keys)), "{$user->role->value} $url");
            }
        }
    }
}
