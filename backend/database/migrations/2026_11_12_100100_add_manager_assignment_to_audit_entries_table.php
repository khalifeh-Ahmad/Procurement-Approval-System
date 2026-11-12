<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Two audit events for a change of the request's current Manager (Procurement only, while
 * PENDING_APPROVAL, with a required internal reason). The server picks the event from the current
 * value under the request row lock:
 *   MANAGER_ASSIGNED    current Manager was NULL (a request forwarded before assignment existed)
 *                       previous_manager_id NULL,     assigned_manager_id NOT NULL; at most once
 *   MANAGER_REASSIGNED  current Manager was set
 *                       previous_manager_id NOT NULL, assigned_manager_id NOT NULL, the two differ
 * Both: PENDING_APPROVAL -> PENDING_APPROVAL, actor_role PROCUREMENT, note NULL (note is
 * Employee-visible), restricted_details = {"reason": <non-blank string>} (staff-only; the Employee
 * path never selects it, nor the two Manager columns).
 *
 * Existing guarantees are unchanged:
 *   - step: the generated CASE has no ELSE, so both new events get step NULL. A UNIQUE index allows
 *     any number of NULLs, so UNIQUE(purchase_request_id, step) still allows one CREATED, one
 *     SUBMITTED, one FORWARDED and one decision, and the new events may repeat. A new CHECK makes
 *     a NULL step legal only for these two events.
 *   - FORWARDED still requires its snapshot; APPROVED/REJECTED keep audit_entries_decision_shape.
 * History order stays by id (insertion order under the request row lock).
 *
 * SQL NULL: MySQL rejects a row only when a CHECK is FALSE. Every term below is TRUE or FALSE:
 * event/actor_role/to_status are NOT NULL, IS [NOT] NULL is never UNKNOWN, and every comparison on a
 * nullable value sits behind an IS NOT NULL guard (FALSE AND UNKNOWN is FALSE).
 */
return new class extends Migration
{
    private const EVENTS_BEFORE = "'CREATED','SUBMITTED','FORWARDED','APPROVED','REJECTED'";

    public function up(): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE audit_entries MODIFY event ENUM('.self::EVENTS_BEFORE.",'MANAGER_ASSIGNED','MANAGER_REASSIGNED') NOT NULL");

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->foreignId('previous_manager_id')->nullable()->after('restricted_details')
                ->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_manager_id')->nullable()->after('previous_manager_id')
                ->constrained('users')->restrictOnDelete();

            // At most one MANAGER_ASSIGNED per request: 1 for that event, NULL (not unique) otherwise.
            $table->unsignedTinyInteger('first_assignment')->nullable()
                ->storedAs("CASE WHEN event = 'MANAGER_ASSIGNED' THEN 1 END");
            $table->unique(['purchase_request_id', 'first_assignment']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_step_shape CHECK (
                (step IS NULL) = (event IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'))
            )
            SQL);

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_restricted_details_forwarded_only');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_restricted_details_shape CHECK (
                (event IN ('FORWARDED', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED')) = (restricted_details IS NOT NULL)
            )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_assignment_shape CHECK (
                (event IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED')) = (assigned_manager_id IS NOT NULL)
                AND (event = 'MANAGER_REASSIGNED') = (previous_manager_id IS NOT NULL)
                AND (previous_manager_id IS NULL OR previous_manager_id <> assigned_manager_id)
                AND (
                    event NOT IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED')
                    OR (from_status IS NOT NULL
                        AND from_status = 'PENDING_APPROVAL'
                        AND to_status = 'PENDING_APPROVAL'
                        AND actor_role = 'PROCUREMENT'
                        AND note IS NULL
                        AND restricted_details IS NOT NULL
                        AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.reason')) IS NOT NULL
                        AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.reason')) = 'STRING'
                        AND JSON_UNQUOTE(JSON_EXTRACT(restricted_details, '$.reason')) REGEXP '[^[:space:]]')
                )
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Audit entries are immutable: never delete history to roll back a schema change.
        if (DB::table('audit_entries')->whereIn('event', ['MANAGER_ASSIGNED', 'MANAGER_REASSIGNED'])->exists()) {
            throw new RuntimeException('Cannot roll back: Manager assignment audit entries exist.');
        }

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_assignment_shape');
        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_restricted_details_shape');
        DB::statement(<<<'SQL'
            ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_restricted_details_forwarded_only
            CHECK ((event = 'FORWARDED') = (restricted_details IS NOT NULL))
            SQL);
        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_step_shape');

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropUnique(['purchase_request_id', 'first_assignment']);
            $table->dropColumn('first_assignment');
            $table->dropForeign(['assigned_manager_id']);
            $table->dropForeign(['previous_manager_id']);
            $table->dropColumn(['assigned_manager_id', 'previous_manager_id']);
        });

        DB::statement('ALTER TABLE audit_entries MODIFY event ENUM('.self::EVENTS_BEFORE.') NOT NULL');
    }
};
