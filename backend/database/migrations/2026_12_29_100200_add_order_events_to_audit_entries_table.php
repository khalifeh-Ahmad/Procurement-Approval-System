<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Ten audit events for orders. The request stays APPROVED, so each goes from APPROVED to APPROVED. Only
 * ORDER_ISSUED is written so far.
 *
 * Each has restricted_details (staff-only) with a numeric order_id. Six state a non-blank reason there, and six
 * name the entry they answer: correction_request_id or cancellation_request_id. note is NULL, because the
 * Employee sees it and a reason may name the supplier.
 *
 * step: ORDER_CLOSED and ORDER_CANCELLED share step 4, so UNIQUE(purchase_request_id, step) allows one ending.
 * The other eight fall through the CASE to NULL and may repeat, like the Manager assignment events.
 *
 * up() and down() are one ALTER TABLE each: a CHECK is replaced without a moment without a rule, and a failure
 * leaves the table as it was. Changing a stored generated column rebuilds the table.
 *
 * Deployment: with the two migrations before it (in maintenance mode).
 *
 * Not enforced here (needs another table or row): that order_id and the linked entry are the right ones, that the
 * order's status agrees with its entries, and that the Manager gave the final approval. The actions see to it.
 *
 * SQL NULL: MySQL rejects a row only when a CHECK is FALSE. event, to_status and actor_role are NOT NULL,
 * IS [NOT] NULL is never UNKNOWN, and every comparison on a nullable value (a missing JSON path is NULL too)
 * sits behind an IS NOT NULL guard, so each CHECK is TRUE or FALSE.
 */
return new class extends Migration
{
    private const EVENTS_BEFORE = "'CREATED','SUBMITTED','FORWARDED','APPROVED','REJECTED','MANAGER_ASSIGNED','MANAGER_REASSIGNED','LEVEL_1_APPROVED'";

    private const STEPS_BEFORE = "WHEN 'CREATED' THEN 0 WHEN 'SUBMITTED' THEN 1 WHEN 'FORWARDED' THEN 2 WHEN 'APPROVED' THEN 3 WHEN 'REJECTED' THEN 3";

    public function up(): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $events = self::EVENTS_BEFORE;
        $steps = self::STEPS_BEFORE;

        DB::statement(<<<SQL
            ALTER TABLE audit_entries
                MODIFY event ENUM($events,
                    'ORDER_ISSUED',
                    'ORDER_CORRECTION_REQUESTED', 'ORDER_CORRECTION_WITHDRAWN', 'ORDER_CORRECTION_DECLINED', 'ORDER_RECORDED_IN_ERROR',
                    'ORDER_CANCELLATION_REQUESTED', 'ORDER_CANCELLATION_WITHDRAWN', 'ORDER_CANCELLATION_DECLINED', 'ORDER_CANCELLED',
                    'ORDER_CLOSED') NOT NULL,
                MODIFY step TINYINT UNSIGNED GENERATED ALWAYS AS (
                    CASE event $steps WHEN 'ORDER_CLOSED' THEN 4 WHEN 'ORDER_CANCELLED' THEN 4 END
                ) STORED,
                DROP CHECK audit_entries_step_shape,
                ADD CONSTRAINT audit_entries_step_shape CHECK (
                    (step IS NULL) = (event IN (
                        'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED', 'LEVEL_1_APPROVED',
                        'ORDER_ISSUED',
                        'ORDER_CORRECTION_REQUESTED', 'ORDER_CORRECTION_WITHDRAWN', 'ORDER_CORRECTION_DECLINED', 'ORDER_RECORDED_IN_ERROR',
                        'ORDER_CANCELLATION_REQUESTED', 'ORDER_CANCELLATION_WITHDRAWN', 'ORDER_CANCELLATION_DECLINED'))
                ),
                DROP CHECK audit_entries_restricted_details_shape,
                ADD CONSTRAINT audit_entries_restricted_details_shape CHECK (
                    (event IN ('FORWARDED', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED') OR event LIKE 'ORDER\_%') = (restricted_details IS NOT NULL)
                ),
                ADD CONSTRAINT audit_entries_order_shape CHECK (
                    event NOT LIKE 'ORDER\_%'
                    OR
                    (from_status IS NOT NULL
                        AND from_status = 'APPROVED'
                        AND to_status = 'APPROVED'
                        AND note IS NULL
                        AND restricted_details IS NOT NULL
                        AND actor_role = IF(event IN ('ORDER_CORRECTION_DECLINED', 'ORDER_RECORDED_IN_ERROR', 'ORDER_CANCELLATION_DECLINED', 'ORDER_CANCELLED'),
                            'MANAGER', 'PROCUREMENT')
                        AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.order_id')) IS NOT NULL
                        AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.order_id')) IN ('INTEGER', 'UNSIGNED INTEGER')
                        AND (event IN ('ORDER_ISSUED', 'ORDER_RECORDED_IN_ERROR', 'ORDER_CANCELLED', 'ORDER_CLOSED')
                            OR (JSON_TYPE(JSON_EXTRACT(restricted_details, '$.reason')) IS NOT NULL
                                AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.reason')) = 'STRING'
                                AND JSON_UNQUOTE(JSON_EXTRACT(restricted_details, '$.reason')) REGEXP '[^[:space:]]'))
                        AND (event NOT IN ('ORDER_CORRECTION_WITHDRAWN', 'ORDER_CORRECTION_DECLINED', 'ORDER_RECORDED_IN_ERROR')
                            OR (JSON_TYPE(JSON_EXTRACT(restricted_details, '$.correction_request_id')) IS NOT NULL
                                AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.correction_request_id')) IN ('INTEGER', 'UNSIGNED INTEGER')))
                        AND (event NOT IN ('ORDER_CANCELLATION_WITHDRAWN', 'ORDER_CANCELLATION_DECLINED', 'ORDER_CANCELLED')
                            OR (JSON_TYPE(JSON_EXTRACT(restricted_details, '$.cancellation_request_id')) IS NOT NULL
                                AND JSON_TYPE(JSON_EXTRACT(restricted_details, '$.cancellation_request_id')) IN ('INTEGER', 'UNSIGNED INTEGER'))))
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Audit entries are immutable: never delete history to roll back a schema change.
        if (DB::table('audit_entries')->whereLike('event', 'ORDER\_%')->exists()) {
            throw new RuntimeException('Cannot roll back: order audit entries exist.');
        }

        $events = self::EVENTS_BEFORE;
        $steps = self::STEPS_BEFORE;

        DB::statement(<<<SQL
            ALTER TABLE audit_entries
                DROP CHECK audit_entries_order_shape,
                DROP CHECK audit_entries_restricted_details_shape,
                ADD CONSTRAINT audit_entries_restricted_details_shape CHECK (
                    (event IN ('FORWARDED', 'MANAGER_ASSIGNED', 'MANAGER_REASSIGNED')) = (restricted_details IS NOT NULL)
                ),
                DROP CHECK audit_entries_step_shape,
                ADD CONSTRAINT audit_entries_step_shape CHECK (
                    (step IS NULL) = (event IN ('MANAGER_ASSIGNED', 'MANAGER_REASSIGNED', 'LEVEL_1_APPROVED'))
                ),
                MODIFY step TINYINT UNSIGNED GENERATED ALWAYS AS (CASE event $steps END) STORED,
                MODIFY event ENUM($events) NOT NULL
            SQL);
    }
};
