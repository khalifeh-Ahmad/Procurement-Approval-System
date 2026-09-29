<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Supplier quotations for a SUBMITTED request. Edits and deletes are not business-audited
 * (API contract §7); each one increments purchase_requests.quotation_revision instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_request_id');
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            // Snapshot of the supplier's name when it was chosen for this quotation.
            $table->string('supplier_name', 200);
            $table->decimal('total_amount', 12, 2);
            $table->char('currency', 3);
            $table->timestamps();

            // Database backstop for "quotation currency = request currency": the pair must exist
            // on purchase_requests (UNIQUE(id, currency)). It also covers the request foreign key.
            $table->foreign(['purchase_request_id', 'currency'], 'quotations_request_currency_foreign')
                ->references(['id', 'currency'])->on('purchase_requests')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE quotations ADD CONSTRAINT quotations_total_amount_positive CHECK (total_amount > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quotations');
    }
};
