<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Orders that Procurement has placed with the supplier of an APPROVED request, and their lines: an exact copy of
 * the selected quotation and the requested items. Who recorded an order, and when, is in the audit log.
 *
 *   status                  RECORDED_IN_ERROR: the order was never placed. The row is kept, but does not count.
 *                           All eight are listed now; only ISSUED is written so far.
 *   current_for_request_id  the request, or NULL when the order does not count. UNIQUE allows many NULLs, so a
 *                           request has at most one order that counts, and any number recorded in error.
 *   received_quantity       NULL until the order is closed.
 *
 * Two composite foreign keys, each with a new unique key as its target:
 *   (purchase_request_id, quotation_id) -> purchase_requests(id, selected_quotation_id): only the selected quotation.
 *   (quotation_id, supplier_id, currency, total_amount) -> quotations: supplier, currency and amount cannot differ
 *   from that quotation, and it cannot be changed afterwards.
 * Neither is ever skipped: all their columns are NOT NULL.
 *
 * Deployment: with the migration before it (in maintenance mode). MySQL cannot undo table changes, so the
 * refusal to roll back is in the migration after this one: without its audit events no order can be recorded.
 *
 * Not enforced here (needs another table): that the request is APPROVED and not marked approved_before_orders,
 * that supplier_name and the lines equal their source, that a line's item is one of the same request, and the
 * rules for placed_on. RecordOrder checks or copies these under the request row lock.
 *
 * SQL NULL: quantity is NOT NULL, and received_quantity is compared only behind the IS NULL test, so the CHECK
 * is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Targets of the composite FKs below (id alone is already unique; the columns together are what is referenced).
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->unique(['id', 'selected_quotation_id'], 'purchase_requests_id_selected_quotation_unique');
        });
        Schema::table('quotations', function (Blueprint $table) {
            $table->unique(['id', 'supplier_id', 'currency', 'total_amount'], 'quotations_id_terms_unique');
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_request_id');
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_name', 200);
            $table->char('currency', 3);
            $table->decimal('total_amount', 12, 2);
            // The day Procurement says it placed the order (UTC).
            $table->date('placed_on');
            $table->enum('status', [
                'ISSUED', 'CORRECTION_REQUESTED', 'CORRECTION_DECLINED', 'CANCELLATION_REQUESTED', 'CANCELLATION_DECLINED',
                'CLOSED', 'CANCELLED', 'RECORDED_IN_ERROR',
            ]);
            $table->unsignedBigInteger('current_for_request_id')->nullable()
                ->storedAs("CASE WHEN status <> 'RECORDED_IN_ERROR' THEN purchase_request_id END")->unique();

            $table->foreign(['purchase_request_id', 'quotation_id'], 'purchase_orders_selected_quotation_foreign')
                ->references(['id', 'selected_quotation_id'])->on('purchase_requests')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['quotation_id', 'supplier_id', 'currency', 'total_amount'], 'purchase_orders_terms_foreign')
                ->references(['id', 'supplier_id', 'currency', 'total_amount'])->on('quotations')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('requested_item_id')->constrained('requested_items')->restrictOnDelete()->restrictOnUpdate();
            $table->string('description', 500);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('received_quantity')->nullable();

            $table->unique(['purchase_order_id', 'requested_item_id'], 'purchase_order_items_order_item_unique');
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_quantities CHECK (
                    quantity >= 1 AND (received_quantity IS NULL OR received_quantity <= quantity)
                )
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropUnique('quotations_id_terms_unique');
        });
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropUnique('purchase_requests_id_selected_quotation_unique');
        });
    }
};
