<?php

namespace Tests\Feature\Requests;

use App\Actions\SubmitRequest;
use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubmitTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_submits_a_complete_draft_and_one_submitted_entry_is_written(): void
    {
        $owner = $this->employee();
        $response = $this->actingAs($owner)->postJson('/api/requests', [
            'title' => 'Laptops', 'justification' => 'New hires.', 'currency' => 'EUR',
            'items' => [['description' => 'Laptop', 'quantity' => 2], ['description' => 'Dock', 'quantity' => 2]],
        ]);
        $id = $response->json('data.id');

        $this->actingAs($owner)->postJson("/api/requests/$id/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.allowed_actions', [])
            ->assertJsonPath('data.history.1.event', 'SUBMITTED')
            ->assertJsonPath('data.history.1.from_status', 'DRAFT')
            ->assertJsonPath('data.history.1.to_status', 'SUBMITTED')
            ->assertJsonPath('data.history.1.actor_role', 'EMPLOYEE');

        $this->assertSame(['CREATED', 'SUBMITTED'], AuditEntry::where('purchase_request_id', $id)->orderBy('id')->pluck('event')->map->value->all());
    }

    public function test_incomplete_draft_is_refused_with_every_problem_listed_and_nothing_changes(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner, complete: false, items: []);

        $response = $this->actingAs($owner)->postJson("/api/requests/{$draft->id}/submit");

        $this->assertApiError($response, 422, 'SUBMISSION_INCOMPLETE')
            ->assertJsonPath('errors.title.0', 'A title is required.')
            ->assertJsonPath('errors.justification.0', 'A justification is required.')
            ->assertJsonPath('errors.currency.0', 'A currency is required.')
            ->assertJsonPath('errors.items.0', 'At least one item is required.');

        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status);
        $this->assertSame(0, AuditEntry::where('purchase_request_id', $draft->id)->count());
    }

    public function test_every_existing_item_must_be_valid_not_just_one(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner, items: [['Laptop', 2], [null, 1], ['   ', null], ['Dock', 1]]);

        $response = $this->actingAs($owner)->postJson("/api/requests/{$draft->id}/submit");

        $this->assertApiError($response, 422, 'SUBMISSION_INCOMPLETE');
        $this->assertSame([
            'items.1.description' => ['Item 2 needs a description.'],
            'items.2.description' => ['Item 3 needs a description.'],
            'items.2.quantity' => ['Item 3 needs a quantity of at least 1.'],
        ], $response->json('errors'));
        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status);
    }

    public function test_second_submission_is_a_409_and_creates_no_second_transition_or_audit_entry(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        $this->actingAs($owner)->postJson("/api/requests/{$draft->id}/submit")->assertOk();
        $updatedAt = $draft->fresh()->updated_at;

        $this->travel(5)->seconds();
        $response = $this->actingAs($owner)->postJson("/api/requests/{$draft->id}/submit");

        $this->assertApiError($response, 409, 'REQUEST_NOT_DRAFT')
            ->assertJsonPath('message', 'Request has already been submitted.')
            ->assertJsonPath('details', ['current_status' => 'SUBMITTED']);

        $this->assertSame(1, AuditEntry::where('purchase_request_id', $draft->id)->where('event', 'SUBMITTED')->count());
        $this->assertEquals($updatedAt, $draft->fresh()->updated_at, 'The refused submit must not write anything');
    }

    public function test_final_request_submit_says_request_is_final(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Rejected, $owner);

        $this->assertApiError($this->actingAs($owner)->postJson("/api/requests/{$request->id}/submit"), 409, 'REQUEST_NOT_DRAFT')
            ->assertJsonPath('message', 'Request is final.');
    }

    public function test_status_change_and_audit_entry_commit_or_roll_back_together(): void
    {
        $owner = $this->employee();
        $draft = $this->draftFor($owner);

        // Simulate the audit insert failing: a SUBMITTED entry already exists, so the unique step key rejects the new one.
        AuditEntry::record($draft, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        try {
            app(SubmitRequest::class)->handle($draft, $owner);
            $this->fail('Expected the audit insert to fail.');
        } catch (QueryException) {
            // expected
        }

        $this->assertSame(RequestStatus::Draft, $draft->fresh()->status, 'Status must roll back with the failed audit insert');
    }

    public function test_database_rejects_a_second_entry_for_the_same_event(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);

        $this->expectException(QueryException::class);
        AuditEntry::record($request, AuditEvent::Submitted, RequestStatus::Draft, RequestStatus::Submitted, $owner);
    }

    public function test_audit_entries_cannot_be_updated_or_deleted(): void
    {
        $owner = $this->employee();
        $entry = AuditEntry::record($this->draftFor($owner), AuditEvent::Created, null, RequestStatus::Draft, $owner);

        try {
            $entry->note = 'changed';
            $entry->save();
            $this->fail('Update should be refused.');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $entry->delete();
    }
}
