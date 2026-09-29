<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Procurement slice, part 1 (ALTER TABLE, no data loss).
 *
 * quotation_revision lives on the request, not on each quotation: forwarding must prove the
 * caller saw the whole current set of quotations, and a delete leaves no quotation row to carry
 * a counter. It is incremented once per successful quotation create/edit/delete, under the
 * request's row lock (app/Actions/*Quotation.php).
 *
 * UNIQUE(id, currency) is the target of the quotations(purchase_request_id, currency) foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->unsignedInteger('quotation_revision')->default(0)->after('status');
            $table->unique(['id', 'currency'], 'purchase_requests_id_currency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropUnique('purchase_requests_id_currency_unique');
            $table->dropColumn('quotation_revision');
        });
    }
};
