<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Who set or changed a budget's amount, and why. Append-only, like audit_entries, which cannot hold
 * these: its purchase_request_id is required. previous_amount is NULL on the entry that created the budget.
 *
 * SQL NULL: reason and new_amount are NOT NULL, and previous_amount is compared only behind the
 * IS NULL test, so each CHECK is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained('budgets')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->decimal('previous_amount', 12, 2)->nullable();
            $table->decimal('new_amount', 12, 2);
            $table->text('reason');
            $table->timestamp('occurred_at');
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE budget_changes ADD CONSTRAINT budget_changes_reason CHECK (reason REGEXP '[^[:space:]]')");
            DB::statement('ALTER TABLE budget_changes ADD CONSTRAINT budget_changes_amounts CHECK (previous_amount IS NULL OR previous_amount <> new_amount)');
        }
    }

    public function down(): void
    {
        if (DB::table('budgets')->exists()) {
            throw new RuntimeException('Cannot roll back: budgets exist.');
        }

        Schema::dropIfExists('budget_changes');
    }
};
