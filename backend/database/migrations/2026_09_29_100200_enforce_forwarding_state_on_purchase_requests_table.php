<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Replaces the one-way forwarding CHECK with one that enforces both directions:
 *   DRAFT, SUBMITTED                      -> no selected quotation and no recommendation reason
 *   PENDING_APPROVAL, APPROVED, REJECTED  -> a selected quotation and a non-blank reason
 *
 * SQL NULL: MySQL rejects a row only when a CHECK evaluates to FALSE; UNKNOWN (NULL) passes.
 * So no branch may ever evaluate to NULL for a forbidden row:
 *   - status is NOT NULL, so `status IN (...)` is always TRUE or FALSE;
 *   - IS NULL / IS NOT NULL are never NULL;
 *   - the REGEXP (NULL for a NULL reason) sits behind `recommendation_reason IS NOT NULL AND`,
 *     and FALSE AND NULL is FALSE.
 * Each branch, and so the whole OR, is therefore always TRUE or FALSE.
 *
 * "Non-blank" = contains a non-whitespace character ([[:space:]] includes tabs and newlines),
 * matching the API's trimming of the reason. The composite FK (previous migration) still ensures
 * the selected quotation belongs to the request.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_forwarding_consistent');
        DB::statement(<<<'SQL'
            ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_forwarding_state CHECK (
                (status IN ('DRAFT', 'SUBMITTED')
                    AND selected_quotation_id IS NULL
                    AND recommendation_reason IS NULL)
                OR
                (status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')
                    AND selected_quotation_id IS NOT NULL
                    AND recommendation_reason IS NOT NULL
                    AND recommendation_reason REGEXP '[^[:space:]]')
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_forwarding_state');
        DB::statement(<<<'SQL'
            ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_forwarding_consistent CHECK (
                (selected_quotation_id IS NULL AND recommendation_reason IS NULL)
                OR (selected_quotation_id IS NOT NULL AND recommendation_reason IS NOT NULL
                    AND status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED'))
            )
            SQL);
    }
};
