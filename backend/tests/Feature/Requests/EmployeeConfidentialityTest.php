<?php

namespace Tests\Feature\Requests;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Employee responses are explicit allow-lists (AC6.2, D11). These tests pin the exact key sets,
 * so any new field needs a deliberate test change, and forbid staff-only keys at any depth.
 */
class EmployeeConfidentialityTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN = [
        'quotations', 'quotation', 'quotation_revision', 'supplier', 'supplier_id', 'supplier_name', 'suppliers',
        'total_amount', 'amount', 'selected_quotation_id', 'recommendation_reason', 'forwarding',
        'forwarding_snapshot', 'restricted_details', 'owner', 'owner_id', 'actor', 'actor_id',
    ];

    public function test_employee_detail_has_exactly_the_allowed_keys(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        $json = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk()->json();

        $this->assertSame(['data'], array_keys($json));
        $this->assertSame(
            ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'],
            array_keys($json['data']),
        );
        $this->assertSame(['id', 'description', 'quantity'], array_keys($json['data']['items'][0]));
        $this->assertSame(['event', 'from_status', 'to_status', 'actor_role', 'occurred_at', 'note'], array_keys($json['data']['history'][0]));
        $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($json))));
    }

    public function test_employee_list_rows_have_exactly_the_allowed_keys(): void
    {
        $owner = $this->employee();
        $this->draftFor($owner);

        $json = $this->actingAs($owner)->getJson('/api/requests')->assertOk()->json();

        $this->assertSame(['id', 'title', 'status', 'currency', 'created_at', 'updated_at'], array_keys($json['data'][0]));
        $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($json['data']))));
    }

    public function test_every_employee_write_response_uses_the_employee_shape(): void
    {
        $owner = $this->employee();

        $created = $this->actingAs($owner)->postJson('/api/requests', [
            'title' => 'T', 'justification' => 'J', 'currency' => 'EUR', 'items' => [['description' => 'D', 'quantity' => 1]],
        ])->json();
        $id = $created['data']['id'];
        $updated = $this->actingAs($owner)->putJson("/api/requests/$id", [
            'title' => 'T2', 'justification' => 'J', 'currency' => 'EUR', 'items' => [['description' => 'D', 'quantity' => 1]],
        ])->json();
        $submitted = $this->actingAs($owner)->postJson("/api/requests/$id/submit")->json();

        foreach ([$created, $updated, $submitted] as $json) {
            $this->assertArrayNotHasKey('owner', $json['data']);
            $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($json))));
        }
    }

    public function test_dates_are_iso8601_utc(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $createdAt = $this->actingAs($owner)->getJson("/api/requests/{$draft->id}")->json('data.created_at');

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $createdAt);
    }
}
