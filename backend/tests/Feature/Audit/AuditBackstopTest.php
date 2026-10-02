<?php

namespace Tests\Feature\Audit;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests the audit_entries constraints on their own. Rows are inserted with the query builder,
 * bypassing the API, the actions' row lock + state check, and the model, so only the database
 * can refuse them.
 */
class AuditBackstopTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSITIONS = [
        'CREATED' => [null, 'DRAFT'],
        'SUBMITTED' => ['DRAFT', 'SUBMITTED'],
        'FORWARDED' => ['SUBMITTED', 'PENDING_APPROVAL'],
        'APPROVED' => ['PENDING_APPROVAL', 'APPROVED'],
        'REJECTED' => ['PENDING_APPROVAL', 'REJECTED'],
    ];

    private function insert(PurchaseRequest $request, string $event, User $actor, array $extra = []): void
    {
        [$from, $to] = self::TRANSITIONS[$event];

        DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor->id,
            'actor_role' => $actor->role->value,
            'occurred_at' => now(),
            // The database requires a snapshot on exactly the FORWARDED entries.
            'restricted_details' => $event === 'FORWARDED' ? json_encode(['supplier_name' => 'Supplier A']) : null,
            // ...and a reason on every REJECTED entry (audit_entries_decision_shape).
            'note' => $event === 'REJECTED' ? 'Over budget' : null,
        ] + $extra);
    }

    public function test_database_refuses_approved_and_rejected_for_the_same_request(): void
    {
        $manager = $this->manager();
        $request = $this->requestIn(RequestStatus::PendingApproval);

        $this->insert($request, 'APPROVED', $manager);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insert($request, 'REJECTED', $manager);
    }

    public function test_database_refuses_rejected_then_approved_for_the_same_request(): void
    {
        $manager = $this->manager();
        $request = $this->requestIn(RequestStatus::PendingApproval);

        $this->insert($request, 'REJECTED', $manager);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insert($request, 'APPROVED', $manager);
    }

    public function test_database_refuses_a_repeated_event_for_the_same_request(): void
    {
        $owner = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $owner);

        $this->insert($request, 'SUBMITTED', $owner);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insert($request, 'SUBMITTED', $owner);
    }

    public function test_database_accepts_each_legitimate_history_and_derives_the_step(): void
    {
        $owner = $this->employee();
        $procurement = $this->procurement();
        $manager = $this->manager();
        $approved = $this->requestIn(RequestStatus::Approved, $owner);
        $rejected = $this->requestIn(RequestStatus::Rejected, $owner);

        foreach ([[$approved, 'APPROVED'], [$rejected, 'REJECTED']] as [$request, $decision]) {
            $this->insert($request, 'CREATED', $owner);
            $this->insert($request, 'SUBMITTED', $owner);
            $this->insert($request, 'FORWARDED', $procurement);
            $this->insert($request, $decision, $manager);
        }

        // The same final decision on two different requests is fine; the key is per request.
        $this->assertSame(
            ['CREATED' => 0, 'SUBMITTED' => 1, 'FORWARDED' => 2, 'APPROVED' => 3],
            DB::table('audit_entries')->where('purchase_request_id', $approved->id)->orderBy('id')->pluck('step', 'event')->all(),
        );
        $this->assertSame(
            ['CREATED' => 0, 'SUBMITTED' => 1, 'FORWARDED' => 2, 'REJECTED' => 3],
            DB::table('audit_entries')->where('purchase_request_id', $rejected->id)->orderBy('id')->pluck('step', 'event')->all(),
        );
    }

    public function test_step_cannot_be_written_directly(): void
    {
        $manager = $this->manager();
        $request = $this->requestIn(RequestStatus::PendingApproval);

        // A writer cannot sidestep the key by supplying its own step (MySQL error 3105).
        $this->expectException(QueryException::class);
        $this->insert($request, 'REJECTED', $manager, ['step' => 4]);
    }
}
