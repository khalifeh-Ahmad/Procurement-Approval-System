<?php

namespace Tests\Feature\ApprovalLevels;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The two approval-level migrations against existing data: rolled back to the schema before them
 * (with every newer migration), then migrated up again. DDL commits implicitly in MySQL, so the data is committed
 * (DatabaseTruncation, not RefreshDatabase) and tearDown restores the full schema and empties the
 * tables for the tests after this one.
 */
class ApprovalLevelsMigrationTest extends TestCase
{
    use DatabaseTruncation;

    private const MIGRATIONS = [
        '2026_12_14_100100_add_approval_levels_to_audit_entries_table',
        '2026_12_14_100000_add_approval_levels_to_purchase_requests_table',
    ];

    private const REQUEST_COLUMNS = ['approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id'];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->manager();
    }

    protected function tearDown(): void
    {
        // Whatever the test did, leave every migration applied and no committed rows behind.
        Artisan::call('migrate', ['--force' => true]);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    private function rollBackApprovalLevels(): void
    {
        // These requests are older than departments: with one, the newer migration would refuse to roll back.
        DB::table('purchase_requests')->whereNotIn('status', ['DRAFT', 'SUBMITTED'])->update(['department_id' => null]);

        // Newest first, as migrate:rollback takes them: every newer migration, then exactly these two.
        $applied = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration');
        $newer = $applied->search(self::MIGRATIONS[0]);
        $this->assertIsInt($newer, 'The approval-level migrations are not applied.');
        $this->assertSame(self::MIGRATIONS, $applied->slice($newer, 2)->values()->all());

        Artisan::call('migrate:rollback', ['--step' => $newer + 2, '--force' => true]);
    }

    private function migrateUp(): void
    {
        Artisan::call('migrate', ['--force' => true]);
    }

    private function hasApprovalLevels(): bool
    {
        return Schema::hasColumns('purchase_requests', self::REQUEST_COLUMNS)
            && Schema::hasColumns('audit_entries', ['approval_level', 'decision_level']);
    }

    private function row(PurchaseRequest $request): array
    {
        return (array) DB::table('purchase_requests')->find($request->id);
    }

    public function test_up_grandfathers_every_forwarded_request_as_one_level_and_leaves_history_untouched(): void
    {
        $draft = $this->requestIn(RequestStatus::Draft);
        $submitted = $this->requestIn(RequestStatus::Submitted);
        $pending = $this->requestIn(RequestStatus::PendingApproval, null, $this->manager);
        $legacy = $this->requestIn(RequestStatus::PendingApproval);
        $approved = $this->requestIn(RequestStatus::Approved, null, $this->manager);
        $rejected = $this->requestIn(RequestStatus::Rejected, null, $this->manager);
        $this->travel(5)->minutes();

        $this->rollBackApprovalLevels();
        $this->assertFalse(Schema::hasColumn('purchase_requests', 'approval_levels'));
        $this->assertFalse(Schema::hasColumn('audit_entries', 'approval_level'));

        // History written under the old schema: a final decision with no level.
        $decision = AuditEntry::query()->insertGetId([
            'purchase_request_id' => $approved->id, 'event' => AuditEvent::Approved->value, 'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'APPROVED', 'actor_id' => $this->manager->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'note' => 'OK',
        ]);
        $before = [
            'requests' => DB::table('purchase_requests')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'audit' => (array) DB::table('audit_entries')->find($decision),
        ];

        $this->migrateUp();
        $this->assertTrue($this->hasApprovalLevels());

        $oneLevel = ['approval_levels' => 1, 'current_approval_level' => 1, 'approval_threshold' => null, 'second_manager_id' => null];
        $none = ['approval_levels' => null, 'current_approval_level' => null, 'approval_threshold' => null, 'second_manager_id' => null];

        foreach ([$pending, $legacy, $approved, $rejected] as $request) {
            $this->assertSame($oneLevel, array_intersect_key($this->row($request), $oneLevel), "request {$request->id}");
        }
        foreach ([$draft, $submitted] as $request) {
            $this->assertSame($none, array_intersect_key($this->row($request), $none), "request {$request->id}");
        }

        // Every other column, updated_at included, is unchanged (department_id, budget_id and approved_before_orders came back with newer migrations).
        $after = DB::table('purchase_requests')->orderBy('id')->get()
            ->map(fn ($row) => array_diff_key((array) $row, array_flip([...self::REQUEST_COLUMNS, 'department_id', 'budget_id', 'approved_before_orders'])))->all();
        $this->assertSame($before['requests'], $after);

        // The old decision is not rewritten: no level stored, and it counts as the level-1 decision.
        $entry = (array) DB::table('audit_entries')->find($decision);
        $this->assertNull($entry['approval_level']);
        $this->assertSame(1, $entry['decision_level']);
        $this->assertSame($before['audit'], array_diff_key($entry, array_flip(['approval_level', 'decision_level'])));
    }

    public function test_down_and_up_again_are_lossless_while_every_request_has_one_level(): void
    {
        $approved = $this->requestIn(RequestStatus::Approved, null, $this->manager);
        AuditEntry::record($approved, AuditEvent::Approved, RequestStatus::PendingApproval, RequestStatus::Approved, $this->manager, 'OK', approvalLevel: 1);

        $this->rollBackApprovalLevels();
        $this->assertFalse(Schema::hasColumn('purchase_requests', 'approval_levels'));

        $this->migrateUp();
        $this->assertSame(1, DB::table('purchase_requests')->where('id', $approved->id)->value('approval_levels'));
        // The stored 1 is gone; NULL means level 1, so the entry is still the level-1 decision.
        $entry = DB::table('audit_entries')->where('purchase_request_id', $approved->id)->first();
        $this->assertNull($entry->approval_level);
        $this->assertSame(1, $entry->decision_level);
    }

    public function test_down_refuses_while_a_first_approval_exists(): void
    {
        $second = $this->manager();
        $request = $this->requestIn(RequestStatus::PendingApproval, null, $this->manager);
        DB::table('purchase_requests')->where('id', $request->id)->update([
            'approval_levels' => 2, 'approval_threshold' => '10000.00', 'second_manager_id' => $second->id,
        ]);
        DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => 'LEVEL_1_APPROVED', 'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'PENDING_APPROVAL', 'actor_id' => $this->manager->id, 'actor_role' => 'MANAGER', 'occurred_at' => now(), 'approval_level' => 1,
        ]);

        try {
            $this->rollBackApprovalLevels();
            $this->fail('The rollback ran.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot roll back: first-approval or level-2 audit entries exist.', $e->getMessage());
        }

        $this->assertTrue($this->hasApprovalLevels());
        $this->assertSame(1, DB::table('audit_entries')->where('event', 'LEVEL_1_APPROVED')->count());
    }

    public function test_down_refuses_while_a_level_2_assignment_exists(): void
    {
        $second = $this->manager();
        $request = $this->requestIn(RequestStatus::PendingApproval, null, $this->manager);
        DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => 'MANAGER_REASSIGNED', 'from_status' => 'PENDING_APPROVAL',
            'to_status' => 'PENDING_APPROVAL', 'actor_id' => $this->procurement()->id, 'actor_role' => 'PROCUREMENT', 'occurred_at' => now(),
            'restricted_details' => json_encode(['reason' => 'On leave']), 'previous_manager_id' => $this->manager->id,
            'assigned_manager_id' => $second->id, 'approval_level' => 2,
        ]);

        $this->expectExceptionMessage('Cannot roll back: first-approval or level-2 audit entries exist.');
        $this->rollBackApprovalLevels();
    }

    public function test_down_refuses_while_a_request_has_a_frozen_threshold(): void
    {
        // One level under a threshold: no audit entry is level 2, but the threshold would be lost.
        $request = $this->requestIn(RequestStatus::PendingApproval, null, $this->manager);
        DB::table('purchase_requests')->where('id', $request->id)->update(['approval_threshold' => '10000.00']);

        try {
            $this->rollBackApprovalLevels();
            $this->fail('The rollback ran.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot roll back: requests with a threshold or a second approval level exist.', $e->getMessage());
        }

        // The audit migration (rolled back first) went; the request columns and their data stayed.
        $this->assertSame('10000.00', DB::table('purchase_requests')->where('id', $request->id)->value('approval_threshold'));
    }
}
