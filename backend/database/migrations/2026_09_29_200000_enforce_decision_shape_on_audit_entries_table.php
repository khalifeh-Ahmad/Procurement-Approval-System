<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Manager decision slice. The final-decision backstop itself is UNIQUE(purchase_request_id, step)
 * (APPROVED and REJECTED share step 3), so a request holds at most one decision. This CHECK adds
 * the shape of that one entry:
 *   APPROVED  -> from PENDING_APPROVAL to APPROVED, by a MANAGER (the comment may be null)
 *   REJECTED  -> from PENDING_APPROVAL to REJECTED, by a MANAGER, with a non-blank note (the reason)
 * Other events are not constrained here.
 *
 * SQL NULL: MySQL rejects a row only when a CHECK evaluates to FALSE; UNKNOWN (NULL) passes.
 *   - event, to_status and actor_role are NOT NULL, so comparisons on them are TRUE or FALSE;
 *   - from_status is nullable: `from_status IS NOT NULL AND ...` keeps a NULL from being UNKNOWN;
 *   - the note REGEXP sits behind `note IS NOT NULL AND`, and FALSE AND NULL is FALSE.
 *
 * It does not check the request itself (a CHECK cannot read purchase_requests): that the request
 * was PENDING_APPROVAL and now holds the same final status relies on the row lock in DecideRequest.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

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
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE audit_entries DROP CHECK audit_entries_decision_shape');
    }
};
