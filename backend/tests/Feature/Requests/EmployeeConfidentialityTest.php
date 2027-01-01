<?php

namespace Tests\Feature\Requests;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Employee responses are explicit allow-lists (AC6.2, D11). These tests pin the exact key sets,
 * so any new field needs a deliberate test change, and forbid staff-only keys at any depth.
 */
class EmployeeConfidentialityTest extends TestCase
{
    use RefreshDatabase;

    public const FORBIDDEN = [
        'quotations', 'quotation', 'quotation_revision', 'supplier', 'supplier_id', 'supplier_name', 'suppliers',
        'total_amount', 'amount', 'selected_quotation_id', 'recommendation_reason', 'forwarding',
        'forwarding_snapshot', 'restricted_details', 'owner', 'owner_id', 'actor', 'actor_id',
        'assigned_manager', 'assigned_manager_id', 'previous_manager', 'previous_manager_id', 'assignment', 'reason',
        'approval', 'approval_policy', 'approval_level', 'approval_levels', 'approval_levels_if_selected',
        'department', 'department_id', 'current_level', 'current_approval_level', 'threshold', 'approval_threshold', 'second_manager', 'second_manager_id',
        'budget', 'budget_id', 'fits_budget_if_selected', 'year', 'reserved_amount', 'approved_amount', 'available_amount',
        'approved_before_orders', 'order', 'orders', 'orders_recorded_in_error', 'order_id', 'order_status', 'placed_on', 'received_quantity',
        'unsettled_request', 'requested_by', 'requested_at', 'confirming_manager', 'decline_reason', 'correction_request_id', 'cancellation_request_id', 'replaces_request_id', 'released_amount',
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

    public function test_employee_sees_no_quotation_data_once_procurement_has_added_quotations(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        $procurement = $this->procurement();
        $supplier = $this->supplier('Confidential Supplier Ltd');
        $id = $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $supplier->id, 'total_amount' => '4321.99', 'currency' => 'EUR',
        ])->assertCreated()->json('data.quotations.0.id');
        $this->actingAs($procurement)->patchJson("/api/requests/{$request->id}/quotations/$id", ['total_amount' => '4321.98'])->assertOk();
        $this->assertSame(2, $request->fresh()->quotation_revision);

        $detail = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk();
        $list = $this->actingAs($owner)->getJson('/api/requests')->assertOk();

        $this->assertSame(
            ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'],
            array_keys($detail->json('data')),
        );
        $this->assertSame(['id', 'title', 'status', 'currency', 'created_at', 'updated_at'], array_keys($list->json('data.0')));

        foreach ([$detail, $list] as $response) {
            $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($response->json()))));
            // No quotation value leaks under any key name either.
            foreach (['Confidential Supplier Ltd', '4321.98', '4321.99'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }
    }

    public function test_after_forwarding_the_employee_sees_only_the_status_event(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($request, AuditEvent::Created, null, RequestStatus::Draft, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);
        $this->budgetFor($request);

        $procurement = $this->procurement();
        $id = $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/quotations", [
            'supplier_id' => $this->supplier('Confidential Supplier Ltd')->id, 'total_amount' => '4321.99', 'currency' => 'EUR',
        ])->assertCreated()->json('data.quotations.0.id');
        $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/forward", [
            'selected_quotation_id' => $id, 'recommendation_reason' => 'Secret recommendation text', 'expected_quotation_revision' => 1,
            'assigned_manager_id' => $this->manager()->id, 'second_manager_id' => null,
        ])->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $detail = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk();
        $list = $this->actingAs($owner)->getJson('/api/requests')->assertOk();
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertSame('PENDING_APPROVAL', $detail->json('data.status'));
        $this->assertSame(
            ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'],
            array_keys($detail->json('data')),
        );
        $this->assertSame(
            ['event' => 'FORWARDED', 'from_status' => 'SUBMITTED', 'to_status' => 'PENDING_APPROVAL', 'actor_role' => 'PROCUREMENT', 'occurred_at' => $detail->json('data.history.2.occurred_at'), 'note' => null],
            $detail->json('data.history.2'),
        );
        $this->assertSame(['id', 'title', 'status', 'currency', 'created_at', 'updated_at'], array_keys($list->json('data.0')));

        foreach ([$detail, $list] as $response) {
            $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($response->json()))));
            foreach (['Confidential Supplier Ltd', '4321.99', 'Secret recommendation text'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }

        // The Employee reads never select the staff-only columns, nor load quotations.
        $this->assertDoesNotMatchRegularExpression('/select \* from `(purchase_requests|audit_entries)`/', $queries);
        foreach (['restricted_details', 'recommendation_reason', 'selected_quotation_id', '`quotations`', 'budget'] as $column) {
            $this->assertStringNotContainsString($column, $queries);
        }
    }

    public function test_a_manager_assignment_change_is_one_generic_event_without_names_ids_or_reason(): void
    {
        $owner = $this->employee();
        $procurement = $this->procurement();
        $alpha = User::factory()->manager()->create(['name' => 'Manager Alpha']);
        $beta = User::factory()->manager()->create(['name' => 'Manager Beta']);
        // A legacy request: first assignment, then a reassignment, then Beta decides.
        $request = $this->requestIn(RequestStatus::PendingApproval, $owner);

        $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/assignment", [
            'level' => 1, 'assigned_manager_id' => $alpha->id, 'expected_assigned_manager_id' => null, 'reason' => 'Secret first reason',
        ])->assertOk();
        $this->actingAs($procurement)->postJson("/api/requests/{$request->id}/assignment", [
            'level' => 1, 'assigned_manager_id' => $beta->id, 'expected_assigned_manager_id' => $alpha->id, 'reason' => 'Secret leave reason',
        ])->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $pending = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk();
        $list = $this->actingAs($owner)->getJson('/api/requests')->assertOk();
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->actingAs($beta)->postJson("/api/requests/{$request->id}/approve", ['comment' => 'Fine', 'expected_approval_level' => 1])->assertOk();
        $decided = $this->actingAs($owner)->getJson("/api/requests/{$request->id}")->assertOk();

        $generic = fn ($at) => ['event' => 'MANAGER_ASSIGNMENT_CHANGED', 'from_status' => 'PENDING_APPROVAL', 'to_status' => 'PENDING_APPROVAL', 'actor_role' => 'PROCUREMENT', 'occurred_at' => $at, 'note' => null];
        $history = $decided->json('data.history');
        $this->assertSame(['MANAGER_ASSIGNMENT_CHANGED', 'MANAGER_ASSIGNMENT_CHANGED', 'APPROVED'], array_column($history, 'event'));
        $this->assertSame($generic($history[0]['occurred_at']), $history[0]);
        $this->assertSame($generic($history[1]['occurred_at']), $history[1]);
        $this->assertSame(['outcome', 'note', 'decided_at'], array_keys($decided->json('data.decision')));

        foreach ([$pending, $list, $decided] as $response) {
            $this->assertSame([], array_values(array_intersect(self::FORBIDDEN, $this->allKeys($response->json()))));
            foreach (['Manager Alpha', 'Manager Beta', 'Secret first reason', 'Secret leave reason', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }
        $this->assertSame(['id', 'title', 'status', 'currency', 'created_at', 'updated_at'], array_keys($list->json('data.0')));

        // The Employee reads never select the Manager columns or the restricted details.
        $this->assertDoesNotMatchRegularExpression('/select \* from `(purchase_requests|audit_entries)`/', $queries);
        foreach (['assigned_manager_id', 'previous_manager_id', 'restricted_details', '`users`'] as $column) {
            $this->assertStringNotContainsString($column, $queries);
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
