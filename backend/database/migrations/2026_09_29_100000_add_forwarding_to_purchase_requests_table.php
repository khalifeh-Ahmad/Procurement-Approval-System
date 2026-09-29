<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Forwarding slice (ALTER TABLE, no data loss): the selected quotation and the recommendation reason.
 *
 * "The selected quotation belongs to this request" is enforced by a composite foreign key
 * (selected_quotation_id, id) -> quotations(id, purchase_request_id). A plain FK on
 * selected_quotation_id alone would accept another request's quotation. NULL (not forwarded yet)
 * skips the check.
 *
 * Tradeoff: purchase_requests and quotations now reference each other (a cycle).
 *   - Neither table can be dropped while the other's FK exists, so down() removes this FK first;
 *     migrate:fresh is unaffected (it drops all tables with FK checks disabled).
 *   - The selected quotation cannot be deleted (RESTRICT). The actions refuse it earlier anyway
 *     (409 QUOTATIONS_LOCKED once forwarded); the FK is the backstop.
 *   - MySQL adds a foreign key with FK checks on using the COPY algorithm: the table is rebuilt
 *     and writes wait meanwhile. Negligible at MVP size; plan a window for a large table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            // Target of the composite FK below (id alone is already unique; the pair is what is referenced).
            $table->unique(['id', 'purchase_request_id'], 'quotations_id_request_unique');
        });

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('selected_quotation_id')->nullable()->after('quotation_revision');
            // Staff-only (AC6.2). Never in any Employee response.
            $table->text('recommendation_reason')->nullable()->after('selected_quotation_id');

            $table->foreign(['selected_quotation_id', 'id'], 'purchase_requests_selected_quotation_foreign')
                ->references(['id', 'purchase_request_id'])->on('quotations')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        // Selection and reason are written together, and only by forwarding. Superseded by the
        // two-way purchase_requests_forwarding_state CHECK (2026_09_29_100200).
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_forwarding_consistent CHECK (
                    (selected_quotation_id IS NULL AND recommendation_reason IS NULL)
                    OR (selected_quotation_id IS NOT NULL AND recommendation_reason IS NOT NULL
                        AND status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED'))
                )
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE purchase_requests DROP CHECK purchase_requests_forwarding_consistent');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropForeign('purchase_requests_selected_quotation_foreign');
            $table->dropIndex('purchase_requests_selected_quotation_foreign');
            $table->dropColumn(['selected_quotation_id', 'recommendation_reason']);
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropUnique('quotations_id_request_unique');
        });
    }
};
