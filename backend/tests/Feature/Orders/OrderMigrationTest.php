<?php

namespace Tests\Feature\Orders;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The three order migrations against existing data, rolled back and migrated up again. DDL commits implicitly in
 * MySQL, so the data is committed (DatabaseTruncation, not RefreshDatabase) and tearDown restores the full
 * schema and empties the tables for the tests after this one.
 */
class OrderMigrationTest extends TestCase
{
    use BuildsOrders, DatabaseTruncation;

    /** Newest first. */
    private const MIGRATIONS = [
        '2026_12_29_100200_add_order_events_to_audit_entries_table',
        '2026_12_29_100100_create_purchase_orders_tables',
        '2026_12_29_100000_add_approved_before_orders_to_purchase_requests_table',
    ];

    /** Created the audit CHECKs that the newest of them replaces. */
    private const AUDIT_CHECKS = '2026_12_14_100100_add_approval_levels_to_audit_entries_table';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->createPeople();
    }

    protected function tearDown(): void
    {
        // Whatever the test did, leave every migration applied and no committed rows behind.
        Artisan::call('migrate', ['--force' => true]);
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** Every newer migration, then $migration; returns their names, newest first. */
    private function rollBack(string $migration): array
    {
        $applied = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->pluck('migration');
        $newer = $applied->search($migration);
        $this->assertIsInt($newer, "$migration is not applied.");

        Artisan::call('migrate:rollback', ['--step' => $newer + 1, '--force' => true]);

        return $applied->take($newer + 1)->all();
    }

    private function rollBackOrders(): void
    {
        $this->assertSame(self::MIGRATIONS, array_slice($this->rollBack(self::MIGRATIONS[2]), -3));
    }

    private function migrateUp(): void
    {
        Artisan::call('migrate', ['--force' => true]);
    }

    /** @return array<string, string> the tables as MySQL describes them, without the row counter */
    private function schema(array $tables = ['purchase_requests', 'quotations', 'audit_entries']): array
    {
        return array_combine($tables, array_map(
            fn (string $table) => preg_replace('/ AUTO_INCREMENT=\d+/', '', ((array) DB::selectOne("show create table $table"))['Create Table']),
            $tables,
        ));
    }

    private function rows(string $table, array $without = []): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn (object $row) => array_diff_key((array) $row, array_flip($without)))->all();
    }

    private function marker(PurchaseRequest $request): int
    {
        return DB::table('purchase_requests')->where('id', $request->id)->value('approved_before_orders');
    }

    public function test_up_marks_every_approved_request_and_changes_nothing_else(): void
    {
        $old = $this->approved();
        $pending = $this->oneLevel();
        $requests = [];
        foreach (RequestStatus::cases() as $status) {
            $requests[$status->value] = $this->requestIn($status, $this->owner, in_array($status, [RequestStatus::Draft, RequestStatus::Submitted], true) ? null : $this->alpha);
        }
        $this->rollBackOrders();
        $before = [$this->rows('purchase_requests'), $this->rows('audit_entries')];
        $this->travelTo('2026-12-15 10:00:00');

        $this->migrateUp();

        $this->assertSame(
            ['DRAFT' => 0, 'SUBMITTED' => 0, 'PENDING_APPROVAL' => 0, 'APPROVED' => 1, 'REJECTED' => 0],
            array_map($this->marker(...), $requests),
        );
        $this->assertSame([1, 0], [$this->marker($old), $this->marker($pending)]);
        $this->assertSame($before, [$this->rows('purchase_requests', ['approved_before_orders']), $this->rows('audit_entries')], 'updated_at included');
        $this->assertSame([[], []], [$this->rows('purchase_orders'), $this->rows('purchase_order_items')]);

        // The old approval is complete, so only the marker keeps it from getting an order.
        $detail = $this->detail($this->procurement, $old);
        $this->assertSame([true, null, []], [$detail['approved_before_orders'], $detail['order'], $detail['allowed_actions']]);
        $stored = $this->everything();
        $this->assertSame(['current_status' => 'APPROVED'], $this->assertApiError($this->record($old), 409, 'ORDER_NOT_TRACKED')->json('details'));
        $this->assertSame($stored, $this->everything(), 'Nothing stored');

        // One that was pending then, and is approved afterwards, can be ordered.
        $this->approve($this->alpha, $pending, 1)->assertOk();
        $this->assertSame(0, $this->marker($pending));
        $this->assertSame(['issue_order'], $this->detail($this->procurement, $pending)['allowed_actions']);
        $this->record($pending)->assertCreated();
    }

    public function test_down_and_up_again_restore_the_schema_and_mark_what_is_approved_then(): void
    {
        $tables = ['purchase_requests', 'quotations', 'audit_entries', 'purchase_orders', 'purchase_order_items'];
        $approved = $this->approved();
        $this->assertSame(0, $this->marker($approved), 'Approved after the migration');
        $schema = $this->schema($tables);
        $rows = $this->rows('purchase_requests', ['approved_before_orders']);

        $this->rollBackOrders();
        $this->assertSame([false, false], [Schema::hasTable('purchase_orders'), Schema::hasTable('purchase_order_items')]);
        $this->assertStringNotContainsStringIgnoringCase('order', implode($this->schema()), 'No column, key, check or event is left behind');
        $this->assertSame($rows, $this->rows('purchase_requests'));

        $this->travelTo('2026-12-15 10:00:00');
        $this->migrateUp();
        $this->assertSame($schema, $this->schema($tables));
        $this->assertSame($rows, $this->rows('purchase_requests', ['approved_before_orders']));
        $this->assertSame(1, $this->marker($approved));
    }

    public function test_down_restores_the_previous_schema_exactly(): void
    {
        $this->rollBackOrders();
        $restored = $this->schema();

        // The same schema, built by the migrations before these three alone.
        foreach (array_reverse($this->rollBack(self::AUDIT_CHECKS)) as $older) {
            Artisan::call('migrate', ['--path' => "database/migrations/$older.php", '--force' => true]);
        }

        $this->assertSame($this->schema(), $restored);
    }

    public function test_down_refuses_and_changes_nothing_once_an_order_event_exists(): void
    {
        $request = $this->approved();
        $order = $this->record($request)->assertCreated()->json('data.order.id');

        // Also after that order was confirmed as an error: its history stays.
        foreach (['ISSUED', 'RECORDED_IN_ERROR'] as $status) {
            $this->setOrderStatus($order, $status);
            $before = [$this->schema(['purchase_requests', 'quotations', 'audit_entries', 'purchase_orders', 'purchase_order_items']), $this->everything(), $this->rows('migrations')];

            try {
                $this->rollBackOrders();
                $this->fail("The rollback ran with an order $status.");
            } catch (RuntimeException $e) {
                $this->assertSame('Cannot roll back: order audit entries exist.', $e->getMessage());
            }

            $this->assertSame($before, [$this->schema(['purchase_requests', 'quotations', 'audit_entries', 'purchase_orders', 'purchase_order_items']), $this->everything(), $this->rows('migrations')]);
        }
    }
}
