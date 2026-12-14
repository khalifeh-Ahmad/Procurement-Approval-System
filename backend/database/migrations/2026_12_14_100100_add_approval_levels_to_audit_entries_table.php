<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Approval levels in the audit log (schema only; the two-level workflow comes later).
 *
 *   LEVEL_1_APPROVED  the level-1 approval of a two-level request. Not final: PENDING_APPROVAL ->
 *                     PENDING_APPROVAL, by a MANAGER, optional (Employee-visible) comment, no
 *                     restricted details, approval_level 1, step NULL.
 *   approval_level    which level an entry belongs to: on LEVEL_1_APPROVED, APPROVED, REJECTED and
 *                     the assignment events. Written as 1 from this migration on; NULL on entries
 *                     written before it, which means level 1 (every earlier request had one level).
 *                     Audit rows are immutable, so they are never backfilled.
 *
 * The one final decision is unchanged: APPROVED or REJECTED, step 3, UNIQUE(purchase_request_id,
 * step). The step expression is not altered; LEVEL_1_APPROVED falls through its CASE to NULL.
 * New: decision_level = the level of a decision entry (NULL for other events), with
 * UNIQUE(purchase_request_id, decision_level): at most one decision per level, so never two
 * LEVEL_1_APPROVED, nor a LEVEL_1_APPROVED and a level-1 final decision on one request.
 *
 * Not enforced here (needs the request row): that a level-2 decision follows a LEVEL_1_APPROVED, and
 * that the actor is that level's Manager. The actions check those under the request row lock; the
 * request's own CHECK (purchase_requests_approval_state) refuses APPROVED before the last level.
 *
 * SQL NULL: event, to_status and actor_role are NOT NULL, IS [NOT] NULL is never UNKNOWN, and every
 * comparison on a nullable column sits behind an IS NOT NULL guard, so each CHECK is TRUE or FALSE.
 */
return new class extends Migration
{
    private const EVENTS_BEFORE = "'CREATED','SUBMITTED','FORWARDED','APPROVED','REJECTED','MANAGER_ASSIGNED','MANAGER_REASSIGNED'";

    public function up(): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE audit_entries MODIFY event ENUM('.self::EVENTS_BEFORE.",'LEVEL_1_APPROVED') NOT NULL");

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->unsignedTinyInteger('approval_level')->nullable()->after('assigned_manager_id');

            $table->unsignedTinyInteger('decision_level')->nullable()->storedAs(
                "CASE WHEN event IN ('LEVEL_1_APPROVED', 'APPROVED', 'REJECTED') THEN COALESCE(approval_level, 1) END"
            );
            $table->unique(['purchase_request_id', 'decision_level']);
        });

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_step_shape');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_step_shape CHECK (
                (step IS NULL) = (event IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED', 'LEVEL_1_APPROVED'))
            )
            SQL);

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_decision_shape');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_decision_shape CHECK (
                event NOT IN ('LEVEL_1_APPROVED', 'APPROVED', 'REJECTED')
                OR
                (from_status IS NOT NULL
                    AND from_status = 'PENDING_APPROVAL'
                    AND actor_role = 'MANAGER'
                    AND ((event = 'LEVEL_1_APPROVED' AND to_status = 'PENDING_APPROVAL')
                        OR (event = 'APPROVED' AND to_status = 'APPROVED')
                        OR (event = 'REJECTED' AND to_status = 'REJECTED'
                            AND note IS NOT NULL
                            AND note REGEXP '[^[:space:]]')))
            )
            SQL);

        // LEVEL_1_APPROVED has no restricted details and no Managers: the unchanged
        // audit_entries_restricted_details_shape and audit_entries_assignment_shape already say so.
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_approval_level_shape CHECK (
                (approval_level IS NULL OR approval_level IN (1, 2))
                AND (approval_level IS NULL
                    OR event IN ('LEVEL_1_APPROVED', 'APPROVED', 'REJECTED', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'))
                AND (event <> 'LEVEL_1_APPROVED' OR (approval_level IS NOT NULL AND approval_level = 1))
                AND (event <> 'MANAGER_ASSIGNED' OR approval_level IS NULL OR approval_level = 1)
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Audit entries are immutable: never delete history to roll back a schema change. A level-1
        // value loses nothing (NULL means level 1); a first approval or a level-2 entry would.
        $irreversible = DB::table('audit_entries')
            ->where(fn ($query) => $query->where('event', 'LEVEL_1_APPROVED')->orWhere('approval_level', 2))
            ->exists();

        if ($irreversible) {
            throw new RuntimeException('Cannot roll back: first-approval or level-2 audit entries exist.');
        }

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_approval_level_shape');

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_decision_shape');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_decision_shape CHECK (
                event NOT IN ('APPROVED', 'REJECTED')
                OR
                (from_status IS NOT NULL
                    AND from_status = 'PENDING_APPROVAL'
                    AND actor_role = 'MANAGER'
                    AND ((event = 'APPROVED' AND to_status = 'APPROVED')
                        OR (event = 'REJECTED' AND to_status = 'REJECTED'
                            AND note IS NOT NULL
                            AND note REGEXP '[^[:space:]]')))
            )
            SQL);

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_step_shape');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_step_shape CHECK (
                (step IS NULL) = (event IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'))
            )
            SQL);

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropUnique(['purchase_request_id', 'decision_level']);
            $table->dropColumn('decision_level');
            $table->dropColumn('approval_level');
        });

        DB::statement('ALTER TABLE audit_entries MODIFY event ENUM('.self::EVENTS_BEFORE.') NOT NULL');
    }
};
