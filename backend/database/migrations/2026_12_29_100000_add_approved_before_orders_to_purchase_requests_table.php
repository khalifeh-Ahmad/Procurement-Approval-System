<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Requests approved before orders were recorded in the system. Nobody knows which of them were bought, so they
 * stay outside: no order can be recorded for them (RecordOrder -> 409 ORDER_NOT_TRACKED).
 *
 * Marks every request that is APPROVED now. No order or audit entry is created, and updated_at is not changed:
 * the owner sees that time. No application code sets the marker, so a request approved later never has it.
 *
 * This comes before the order tables on purpose: if marking fails, there is no table to store an order in.
 *
 * Deployment: this migration, the two after it and the application code go together (in maintenance mode), so
 * that no request is approved between the marking and the endpoint that reads the marker.
 *
 * Rolling back forgets which requests were marked; migrating up again marks every request APPROVED at that
 * moment. The newest of the three migrations refuses to roll back once an order event exists.
 *
 * SQL NULL: approved_before_orders and status are NOT NULL, so the CHECK is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            // Staff-only: it would tell an Employee whether an order can be recorded. Never in any Employee response.
            $table->boolean('approved_before_orders')->default(false)->after('second_manager_id');
        });

        DB::table('purchase_requests')->where('status', 'APPROVED')->update(['approved_before_orders' => true]);

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_approved_before_orders CHECK (
                    approved_before_orders = 0 OR status = 'APPROVED'
                )
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_approved_before_orders');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropColumn('approved_before_orders');
        });
    }
};
