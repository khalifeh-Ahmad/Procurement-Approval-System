<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Approval levels (schema only; the two-level workflow comes later). Set when Procurement forwards:
 *   approval_levels         1 or 2: how many Manager approvals the request needs. Frozen at forwarding.
 *   current_approval_level  the level awaiting (or that gave) the decision: 1..approval_levels.
 *   approval_threshold      the threshold (in the request's own currency, never converted) that
 *                           decided approval_levels, frozen at forwarding. NULL = no threshold
 *                           policy applied: the request was forwarded under the one-level rule
 *                           (before this migration, or before the threshold policy shipped).
 *                           Such a request is grandfathered: it is, and stays, one level.
 *   second_manager_id       the level-2 Manager; set exactly when approval_levels = 2.
 *
 * Backfill: every forwarded request becomes one level, level 1, no threshold (grandfathered).
 * DRAFT and SUBMITTED requests are untouched. updated_at is not changed: nothing a user did.
 *
 * Deployment: the application code that writes these columns and this migration go together (run
 * it in maintenance mode). Code that forwards without them is refused by the CHECK below.
 *
 * Not enforced here (needs another table): that approval_levels matches the selected quotation
 * amount against the threshold, and that second_manager_id is a MANAGER. The actions check those
 * under the request row lock.
 *
 * SQL NULL: status and the IS [NOT] NULL tests are never UNKNOWN, and every comparison on a nullable
 * column sits behind an IS NOT NULL guard, so each branch is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->unsignedTinyInteger('approval_levels')->nullable()->after('assigned_manager_id');
            $table->unsignedTinyInteger('current_approval_level')->nullable()->after('approval_levels');
            $table->decimal('approval_threshold', 12, 2)->nullable()->after('current_approval_level');
            $table->foreignId('second_manager_id')->nullable()->after('approval_threshold')
                ->constrained('users')->restrictOnDelete();
            // The level-2 Manager's inbox, like (assigned_manager_id, status) for level 1.
            $table->index(['second_manager_id', 'status']);
        });

        DB::table('purchase_requests')
            ->whereIn('status', ['PENDING_APPROVAL', 'APPROVED', 'REJECTED'])
            ->update(['approval_levels' => 1, 'current_approval_level' => 1]);

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_approval_state CHECK (
                    (status IN ('DRAFT', 'SUBMITTED')
                        AND approval_levels IS NULL
                        AND current_approval_level IS NULL
                        AND approval_threshold IS NULL
                        AND second_manager_id IS NULL)
                    OR
                    (status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')
                        AND approval_levels IS NOT NULL
                        AND current_approval_level IS NOT NULL
                        AND (approval_threshold IS NULL OR approval_threshold > 0)
                        AND (status <> 'APPROVED' OR current_approval_level = approval_levels)
                        AND (
                            (approval_levels = 1
                                AND current_approval_level = 1
                                AND second_manager_id IS NULL)
                            OR
                            (approval_levels = 2
                                AND current_approval_level IN (1, 2)
                                AND approval_threshold IS NOT NULL
                                AND assigned_manager_id IS NOT NULL
                                AND second_manager_id IS NOT NULL
                                AND second_manager_id <> assigned_manager_id)))
                )
                SQL);
        }
    }

    public function down(): void
    {
        // A two-level request, or a frozen threshold, is history the old schema cannot hold. One-level
        // grandfathered rows lose nothing: up() derives the same values again.
        $irreversible = DB::table('purchase_requests')
            ->where(fn ($query) => $query->where('approval_levels', '<>', 1)
                ->orWhereNotNull('approval_threshold')
                ->orWhereNotNull('second_manager_id'))
            ->exists();

        if ($irreversible) {
            throw new RuntimeException('Cannot roll back: requests with a threshold or a second approval level exist.');
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_approval_state');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            // The FK uses the composite index as its index: drop the FK first.
            $table->dropForeign(['second_manager_id']);
            $table->dropIndex(['second_manager_id', 'status']);
            $table->dropColumn(['second_manager_id', 'approval_threshold', 'current_approval_level', 'approval_levels']);
        });
    }
};
