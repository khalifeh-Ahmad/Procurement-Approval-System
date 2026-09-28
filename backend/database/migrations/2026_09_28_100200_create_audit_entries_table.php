<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Business audit log: only CREATED, SUBMITTED, FORWARDED, APPROVED, REJECTED (AC5.1).
 * The Procurement slice adds restricted_details (JSON, FORWARDED snapshot) in a new migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $statuses = ['DRAFT', 'SUBMITTED', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED'];

        Schema::create('audit_entries', function (Blueprint $table) use ($statuses) {
            $table->id();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->restrictOnDelete();
            $table->enum('event', ['CREATED', 'SUBMITTED', 'FORWARDED', 'APPROVED', 'REJECTED']);
            $table->enum('from_status', $statuses)->nullable();
            $table->enum('to_status', $statuses);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            // Snapshot of the actor's role at the time of the event.
            $table->enum('actor_role', ['EMPLOYEE', 'PROCUREMENT', 'MANAGER']);
            // Employee-safe text only (rejection reason / approval comment in later slices).
            $table->text('note')->nullable();
            $table->timestamp('occurred_at');

            // Workflow position derived from the event, never written by the application.
            // APPROVED and REJECTED share step 3: they are the two mutually exclusive final decisions.
            $table->unsignedTinyInteger('step')->storedAs(
                "CASE event WHEN 'CREATED' THEN 0 WHEN 'SUBMITTED' THEN 1 WHEN 'FORWARDED' THEN 2"
                ." WHEN 'APPROVED' THEN 3 WHEN 'REJECTED' THEN 3 END"
            );

            // Database backstop (the row lock + state check in app/Actions is the primary guard):
            // at most one entry per step per request, so no event can repeat and a request
            // cannot have both an APPROVED and a REJECTED entry.
            $table->unique(['purchase_request_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
    }
};
