<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Slice 1 columns only. The next slices add, in new migrations (ALTER TABLE, no data loss):
 *   - quotation_revision, selected_quotation_id, recommendation_reason (Procurement slice)
 *   - UNIQUE(id, currency) as the target of the quotations(request_id, currency) composite FK
 *   - decision_note (Manager slice)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            // Requests are never deleted (D10), so owners cannot be deleted from under them.
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // Nullable: a DRAFT may be empty. Completeness is enforced at submit.
            $table->string('title', 200)->nullable();
            $table->text('justification')->nullable();
            $table->char('currency', 3)->nullable();
            $table->enum('status', ['DRAFT', 'SUBMITTED', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED'])
                ->default('DRAFT');
            $table->timestamps();

            $table->index(['owner_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_requests');
    }
};
