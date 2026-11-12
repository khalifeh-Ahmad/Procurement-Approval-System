<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Manager assignment: the request's CURRENT responsible Manager. Set when Procurement forwards, and
 * changed only by the audited assign/reassign action. The decision is allowed only to this Manager.
 * (What was chosen at forwarding time is kept separately, in the FORWARDED entry's snapshot.)
 *
 * Additive and safe on existing data: the column starts NULL for every row.
 *   - DRAFT, SUBMITTED                    -> never assigned (CHECK below)
 *   - PENDING_APPROVAL, APPROVED, REJECTED -> may be NULL: requests forwarded before this slice have
 *     no Manager, and nobody may be assigned to them silently. A legacy PENDING_APPROVAL request
 *     cannot be decided until Procurement assigns a Manager explicitly (audited MANAGER_ASSIGNED).
 *
 * The database cannot check that the user has the MANAGER role (another table): the actions check
 * it under the request row lock.
 *
 * SQL NULL: status is NOT NULL and IS NULL is never UNKNOWN, so the CHECK is always TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->foreignId('assigned_manager_id')->nullable()->after('recommendation_reason')
                ->constrained('users')->restrictOnDelete();
            // The Manager inbox: "assigned to me, pending approval".
            $table->index(['assigned_manager_id', 'status']);
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_assignment_state CHECK (
                    status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED') OR assigned_manager_id IS NULL
                )
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_assignment_state');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            // The FK uses the composite index as its index: drop the FK first.
            $table->dropForeign(['assigned_manager_id']);
            $table->dropIndex(['assigned_manager_id', 'status']);
            $table->dropColumn('assigned_manager_id');
        });
    }
};
