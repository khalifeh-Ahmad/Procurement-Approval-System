<?php

namespace Tests\Feature\Departments;

use App\Enums\RequestStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The three department migrations against existing data: rolled back to the schema before them, then
 * migrated up again. DDL commits implicitly in MySQL, so the data is committed (DatabaseTruncation, not
 * RefreshDatabase) and tearDown restores the full schema and empties the tables for the tests after this one.
 */
class DepartmentMigrationTest extends TestCase
{
    use DatabaseTruncation;

    /** Newest first. */
    private const MIGRATIONS = [
        '2026_12_28_100200_add_department_to_purchase_requests_table',
        '2026_12_28_100100_add_department_to_users_table',
        '2026_12_28_100000_create_departments_table',
    ];

    protected function tearDown(): void
    {
        // Whatever the test did, leave every migration applied and no committed rows behind.
        Artisan::call('migrate', ['--force' => true]);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** Every newer migration, then exactly these three. */
    private function rollBackDepartments(): void
    {
        $applied = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration');
        $newer = $applied->search(self::MIGRATIONS[0]);
        $this->assertIsInt($newer, 'The department migrations are not applied.');
        $this->assertSame(self::MIGRATIONS, $applied->slice($newer, 3)->values()->all());

        Artisan::call('migrate:rollback', ['--step' => $newer + 3, '--force' => true]);
    }

    private function hasDepartments(): bool
    {
        return Schema::hasTable('departments') && Schema::hasColumn('users', 'department_id')
            && Schema::hasColumn('purchase_requests', 'department_id');
    }

    /** @return array<int, array<string, mixed>> every row by id, without department_id, and what newer migrations add */
    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->keyBy('id')
            ->map(fn ($row) => array_diff_key((array) $row, ['department_id' => 0, 'budget_id' => 0, 'approved_before_orders' => 0]))->all();
    }

    public function test_up_puts_employees_in_general_and_only_submitted_requests_get_a_department(): void
    {
        $procurement = $this->procurement();
        $manager = $this->manager();
        $requests = [];
        foreach (RequestStatus::cases() as $status) {
            $requests[$status->value] = $this->requestIn($status);
        }
        DB::table('purchase_requests')->whereNotIn('status', ['DRAFT', 'SUBMITTED'])->update(['department_id' => null]);

        $this->rollBackDepartments();
        $this->assertFalse(Schema::hasTable('departments'));
        $this->assertFalse(Schema::hasColumn('users', 'department_id'));
        $this->assertFalse(Schema::hasColumn('purchase_requests', 'department_id'));
        $before = [$this->rows('users'), $this->rows('purchase_requests')];

        $this->travel(5)->minutes();
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue($this->hasDepartments());

        $general = DB::table('departments')->sole();
        $this->assertSame('General', $general->name);
        $this->assertSame([$general->id], DB::table('users')->where('role', 'EMPLOYEE')->distinct()->pluck('department_id')->all());
        foreach ([$procurement, $manager] as $staff) {
            $this->assertNull(DB::table('users')->where('id', $staff->id)->value('department_id'));
        }

        $departments = array_map(fn ($request) => DB::table('purchase_requests')->where('id', $request->id)->value('department_id'), $requests);
        $this->assertSame(
            ['DRAFT' => null, 'SUBMITTED' => $general->id, 'PENDING_APPROVAL' => null, 'APPROVED' => null, 'REJECTED' => null],
            $departments,
        );

        // Every other column, updated_at included, is unchanged.
        $this->assertSame($before, [$this->rows('users'), $this->rows('purchase_requests')]);
    }

    public function test_up_creates_no_department_when_there_is_no_employee(): void
    {
        User::factory()->manager()->create();

        $this->rollBackDepartments();
        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue($this->hasDepartments());
        $this->assertSame(0, DB::table('departments')->count());
    }

    public function test_down_refuses_while_a_request_past_submitted_has_a_department(): void
    {
        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);
            $department = DB::table('purchase_requests')->where('id', $request->id)->value('department_id');
            $this->assertNotNull($department);

            try {
                $this->rollBackDepartments();
                $this->fail("The rollback ran with a department on $status->value.");
            } catch (RuntimeException $e) {
                $this->assertSame('Cannot roll back: forwarded or decided requests with a department exist.', $e->getMessage());
            }

            $this->assertTrue($this->hasDepartments());
            $this->assertSame($department, DB::table('purchase_requests')->where('id', $request->id)->value('department_id'));
            Artisan::call('migrate', ['--force' => true]); // any newer migration that did roll back
            DB::table('purchase_requests')->where('id', $request->id)->update(['department_id' => null]);
        }
    }
}
