<?php

namespace Tests\Feature\Requests;

use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DraftTest extends TestCase
{
    use RefreshDatabase;

    private function body(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Monitors',
            'justification' => 'Second screens for the support team.',
            'currency' => 'EUR',
            'items' => [['description' => '27-inch monitor', 'quantity' => 4]],
        ], $overrides);
    }

    // --- Create (AC0.1, AC0.2) -------------------------------------------------------------

    public function test_employee_creates_an_empty_draft_with_one_created_audit_entry(): void
    {
        $employee = $this->employee();

        $response = $this->actingAs($employee)->postJson('/api/requests');

        $response->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.allowed_actions', ['edit', 'submit'])
            ->assertJsonPath('data.history.0.event', 'CREATED')
            ->assertJsonPath('data.history.0.from_status', null)
            ->assertJsonPath('data.history.0.to_status', 'DRAFT')
            ->assertJsonPath('data.history.0.actor_role', 'EMPLOYEE');

        $id = $response->json('data.id');
        $response->assertHeader('Location', url("/api/requests/$id"));

        $this->assertDatabaseHas('purchase_requests', ['id' => $id, 'owner_id' => $employee->id, 'status' => 'DRAFT']);
        $this->assertSame(1, AuditEntry::where('purchase_request_id', $id)->count());
        $this->assertDatabaseHas('audit_entries', [
            'purchase_request_id' => $id, 'event' => 'CREATED', 'actor_id' => $employee->id, 'actor_role' => 'EMPLOYEE',
        ]);
    }

    public function test_employee_can_create_a_draft_with_initial_content(): void
    {
        $this->actingAs($this->employee())->postJson('/api/requests', $this->body())
            ->assertCreated()
            ->assertJsonPath('data.title', 'Monitors')
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.items.0.description', '27-inch monitor')
            ->assertJsonPath('data.items.0.quantity', 4);
    }

    public function test_procurement_and_manager_cannot_create_requests(): void
    {
        foreach ([$this->procurement(), $this->manager()] as $staff) {
            $this->assertApiError($this->actingAs($staff)->postJson('/api/requests', $this->body()), 403, 'FORBIDDEN_ROLE');
        }

        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('audit_entries', 0);
    }

    public function test_guests_cannot_create_requests(): void
    {
        $this->assertApiError($this->postJson('/api/requests'), 401, 'UNAUTHENTICATED');
    }

    // --- Replace draft (AC0.3) --------------------------------------------------------------

    public function test_owner_replaces_draft_content_and_the_whole_item_list_without_an_audit_entry(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner, items: [['Old A', 1], ['Old B', 2]]);

        $this->actingAs($owner)->putJson("/api/requests/{$draft->id}", $this->body([
            'currency' => 'USD',
            'items' => [['description' => 'New', 'quantity' => 3]],
        ]))
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.description', 'New');

        $this->assertDatabaseMissing('requested_items', ['description' => 'Old A']);
        $this->assertDatabaseMissing('requested_items', ['description' => 'Old B']);
        $this->assertSame(0, AuditEntry::where('purchase_request_id', $draft->id)->count(), 'Draft edits are not audited');
    }

    public function test_a_draft_may_be_saved_empty_or_with_incomplete_items(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $this->actingAs($owner)->putJson("/api/requests/{$draft->id}", [
            'title' => null, 'justification' => '', 'currency' => null,
            'items' => [['description' => null, 'quantity' => null], ['description' => 'Mouse', 'quantity' => null]],
        ])
            ->assertOk()
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.justification', null)
            ->assertJsonPath('data.items.0.description', null)
            ->assertJsonPath('data.items.1.quantity', null);

        $this->actingAs($owner)->putJson("/api/requests/{$draft->id}", $this->body(['items' => []]))
            ->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_draft_input_shape_is_validated(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $response = $this->actingAs($owner)->putJson("/api/requests/{$draft->id}", $this->body([
            'currency' => 'JPY',
            'items' => [['description' => 'x', 'quantity' => 0], ['description' => 'y', 'quantity' => 'two']],
        ]));

        $this->assertApiError($response, 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['currency', 'items.0.quantity', 'items.1.quantity']);
    }

    public function test_put_requires_every_key_because_it_replaces_the_draft(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $response = $this->actingAs($owner)->putJson("/api/requests/{$draft->id}", ['title' => 'Only a title']);

        $this->assertApiError($response, 422, 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['justification', 'currency', 'items']);
    }

    // --- Ownership and roles (N1, N6) -------------------------------------------------------

    public function test_another_employee_cannot_view_edit_or_submit_a_draft_and_sees_404(): void
    {
        $draft = $this->draftFor($this->employee());
        $other = $this->employee();

        $this->assertApiError($this->actingAs($other)->getJson("/api/requests/{$draft->id}"), 404, 'NOT_FOUND');
        $this->assertApiError($this->actingAs($other)->putJson("/api/requests/{$draft->id}", $this->body()), 404, 'NOT_FOUND');
        $this->assertApiError($this->actingAs($other)->postJson("/api/requests/{$draft->id}/submit"), 404, 'NOT_FOUND');

        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status);
        $this->assertSame('Laptops for new hires', $draft->fresh()->title);
    }

    public function test_not_found_is_identical_for_hidden_and_nonexistent_requests(): void
    {
        $draft = $this->draftFor($this->employee());
        $other = $this->employee();

        $hidden = $this->actingAs($other)->getJson("/api/requests/{$draft->id}")->json();
        $missing = $this->actingAs($other)->getJson('/api/requests/999999')->json();

        $this->assertSame($missing, $hidden);
        $this->assertSame(['code' => 'NOT_FOUND', 'message' => 'Not found.'], $hidden);
    }

    public function test_staff_cannot_see_drafts(): void
    {
        $draft = $this->draftFor($this->employee());

        foreach ([$this->procurement(), $this->manager()] as $staff) {
            $this->assertApiError($this->actingAs($staff)->getJson("/api/requests/{$draft->id}"), 404, 'NOT_FOUND');
            $this->actingAs($staff)->getJson('/api/requests')->assertOk()->assertJsonCount(0, 'data');
            $this->actingAs($staff)->getJson('/api/requests?status=DRAFT')->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_staff_get_403_on_employee_write_routes_before_any_lookup(): void
    {
        $draft = $this->draftFor($this->employee());

        foreach ([$this->procurement(), $this->manager()] as $staff) {
            // Same 403 for a real draft id and a nonexistent id: the role check reveals nothing.
            foreach ([$draft->id, 999999] as $id) {
                $this->assertApiError($this->actingAs($staff)->putJson("/api/requests/$id", $this->body()), 403, 'FORBIDDEN_ROLE');
                $this->assertApiError($this->actingAs($staff)->postJson("/api/requests/$id/submit"), 403, 'FORBIDDEN_ROLE');
            }
        }
    }

    public function test_staff_can_see_non_draft_requests(): void
    {
        $submitted = $this->requestIn(RequestStatus::Submitted);

        $this->actingAs($this->procurement())->getJson("/api/requests/{$submitted->id}")
            ->assertOk()->assertJsonPath('data.status', 'SUBMITTED')->assertJsonPath('data.owner.id', $submitted->owner_id);
    }

    // --- Locked after submission (AC0.4, AC1.3) -----------------------------------------------

    public function test_submitted_or_later_requests_cannot_be_edited(): void
    {
        foreach ([RequestStatus::Submitted, RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $owner = $this->employee();
            $request = $this->requestIn($status, $owner);

            $response = $this->actingAs($owner)->putJson("/api/requests/{$request->id}", $this->body(['currency' => 'GBP']));

            $this->assertApiError($response, 409, 'REQUEST_NOT_DRAFT')
                ->assertJsonPath('details.current_status', $status->value)
                ->assertJsonPath('message', $status->isFinal() ? 'Request is final.' : 'Only draft requests can be edited.');

            $this->assertSame('EUR', $request->fresh()->currency);
            $this->assertSame(['Laptop'], $request->items()->pluck('description')->all());
        }
    }

    public function test_employee_list_contains_only_their_own_requests_including_drafts(): void
    {
        $me = $this->employee();
        $mine = [$this->draftFor($me)->id, $this->requestIn(RequestStatus::Submitted, $me)->id];
        $this->draftFor($this->employee());
        $this->requestIn(RequestStatus::Submitted);

        $ids = $this->actingAs($me)->getJson('/api/requests')->assertOk()->json('data.*.id');
        sort($ids);

        $this->assertSame($mine, $ids);

        $this->actingAs($me)->getJson('/api/requests?status=SUBMITTED')->assertOk()->assertJsonCount(1, 'data');
        $this->assertApiError($this->actingAs($me)->getJson('/api/requests?status=BOGUS'), 422, 'VALIDATION_FAILED');
    }

    public function test_read_responses_are_not_cacheable(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $cacheControl = $this->actingAs($owner)->getJson("/api/requests/{$draft->id}")->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    public function test_quantity_check_constraint_is_enforced_by_mysql(): void
    {
        $draft = PurchaseRequest::factory()->create();

        $this->expectException(QueryException::class);
        $draft->items()->create(['description' => 'x', 'quantity' => 0]);
    }
}
