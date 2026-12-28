<?php

namespace Tests\Feature\Departments;

use App\Actions\SubmitRequest;
use App\Enums\RequestStatus;
use App\Models\Department;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A request keeps the department its owner had when submitting it. Staff see it; the Employee's responses do not change. */
class RequestDepartmentTest extends TestCase
{
    use RefreshDatabase;

    private Department $operations;

    private Department $marketing;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operations = Department::factory()->create(['name' => 'Operations']);
        $this->marketing = Department::factory()->create(['name' => 'Marketing']);
        $this->owner = User::factory()->employee()->create(['department_id' => $this->operations->id]);
    }

    private function departmentOf(PurchaseRequest $request): ?int
    {
        return DB::table('purchase_requests')->where('id', $request->id)->value('department_id');
    }

    /** Moves the owner in the database only: $this->owner still says Operations. */
    private function moveOwnerToMarketing(): void
    {
        DB::table('users')->where('id', $this->owner->id)->update(['department_id' => $this->marketing->id]);
    }

    public function test_submitting_stores_the_owners_department(): void
    {
        $draft = $this->draftFor($this->owner);
        $this->assertNull($this->departmentOf($draft));

        $this->actingAs($this->owner)->postJson("/api/requests/{$draft->id}/submit")->assertOk();

        $this->assertSame($this->operations->id, $this->departmentOf($draft));
    }

    public function test_a_refused_submit_stores_no_department(): void
    {
        $draft = $this->draftFor($this->owner, complete: false);

        $this->assertApiError($this->actingAs($this->owner)->postJson("/api/requests/{$draft->id}/submit"), 422, 'SUBMISSION_INCOMPLETE');

        $this->assertNull($this->departmentOf($draft));
    }

    public function test_moving_the_owner_later_does_not_move_the_request(): void
    {
        $draft = $this->draftFor($this->owner);
        $this->actingAs($this->owner)->postJson("/api/requests/{$draft->id}/submit")->assertOk();
        $before = (array) DB::table('purchase_requests')->find($draft->id);

        $this->moveOwnerToMarketing();

        $this->assertSame($before, (array) DB::table('purchase_requests')->find($draft->id));
        $this->actingAs($this->procurement())->getJson("/api/requests/{$draft->id}")
            ->assertOk()->assertJsonPath('data.department', ['id' => $this->operations->id, 'name' => 'Operations']);
    }

    public function test_the_department_is_read_when_submitting_not_from_the_signed_in_user_object(): void
    {
        $draft = $this->draftFor($this->owner);
        $draft->load('owner.department');
        $this->moveOwnerToMarketing();
        $this->assertSame($this->operations->id, $this->owner->department_id, 'The actor is stale.');

        app(SubmitRequest::class)->handle($draft, $this->owner);

        $this->assertSame($this->marketing->id, $this->departmentOf($draft));
    }

    public function test_the_department_stays_through_forwarding_and_the_decision(): void
    {
        $draft = $this->draftFor($this->owner);
        $this->actingAs($this->owner)->postJson("/api/requests/{$draft->id}/submit")->assertOk();
        $this->moveOwnerToMarketing();
        $manager = $this->manager();
        $quotation = $this->quotationOn($draft->refresh(), $this->supplier());
        $this->budgetFor($draft);

        $expected = ['id' => $this->operations->id, 'name' => 'Operations'];
        $this->actingAs($this->procurement())->postJson("/api/requests/{$draft->id}/forward", [
            'selected_quotation_id' => $quotation->id, 'recommendation_reason' => 'Only offer', 'expected_quotation_revision' => 0,
            'assigned_manager_id' => $manager->id, 'second_manager_id' => null,
        ])->assertOk()->assertJsonPath('data.department', $expected);
        $this->actingAs($manager)->postJson("/api/requests/{$draft->id}/approve", ['comment' => null, 'expected_approval_level' => 1])
            ->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.department', $expected);
    }

    public function test_procurement_and_managers_see_the_department_in_the_detail_only(): void
    {
        $request = $this->requestIn(RequestStatus::Submitted, $this->owner);

        foreach ([$this->procurement(), $this->manager()] as $staff) {
            $this->actingAs($staff)->getJson("/api/requests/{$request->id}")
                ->assertOk()->assertJsonPath('data.department', ['id' => $this->operations->id, 'name' => 'Operations']);
            $this->assertNotContains('department', $this->allKeys($this->actingAs($staff)->getJson('/api/requests')->assertOk()->json()));
        }
    }

    public function test_a_request_from_before_departments_shows_null(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval, $this->owner);
        DB::table('purchase_requests')->where('id', $request->id)->update(['department_id' => null]);

        $data = $this->actingAs($this->procurement())->getJson("/api/requests/{$request->id}")->assertOk()->json('data');

        $this->assertArrayHasKey('department', $data);
        $this->assertNull($data['department']);
    }

    public function test_the_employee_responses_are_exactly_as_before(): void
    {
        $detail = ['id', 'title', 'justification', 'currency', 'status', 'items', 'decision', 'history', 'allowed_actions', 'created_at', 'updated_at'];
        $draft = $this->draftFor($this->owner);
        $submitted = $this->actingAs($this->owner)->postJson("/api/requests/{$draft->id}/submit")->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $shown = $this->actingAs($this->owner)->getJson("/api/requests/{$draft->id}")->assertOk();
        $list = $this->actingAs($this->owner)->getJson('/api/requests')->assertOk();
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        foreach ([$submitted, $shown] as $response) {
            $this->assertSame($detail, array_keys($response->json('data')));
            $this->assertSame(
                ['event', 'from_status', 'to_status', 'actor_role', 'occurred_at', 'note'],
                array_keys($response->json('data.history.0')),
            );
        }
        $this->assertSame(['id', 'title', 'status', 'currency', 'created_at', 'updated_at'], array_keys($list->json('data.0')));

        // Neither a key nor the name, and the Employee reads do not even select the column.
        foreach ([$submitted, $shown, $list] as $response) {
            $this->assertStringNotContainsStringIgnoringCase('department', $response->getContent());
            $this->assertStringNotContainsString('Operations', $response->getContent());
        }
        $this->assertDoesNotMatchRegularExpression('/select \* from `purchase_requests`/', $queries);
        $this->assertStringNotContainsString('department', $queries);
    }

    public function test_the_department_is_never_serialised_with_the_request_model(): void
    {
        $this->assertArrayNotHasKey('department_id', $this->requestIn(RequestStatus::Submitted, $this->owner)->refresh()->toArray());
    }
}
