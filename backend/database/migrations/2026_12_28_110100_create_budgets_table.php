<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One budget per department, calendar year (UTC) and currency. Currencies are never added or converted.
 *
 *   amount           the limit Finance set
 *   reserved_amount  selected quotations of requests waiting for a Manager
 *   approved_amount  selected quotations of approved requests: permission to buy, not money paid
 *
 * Only App\Support\BudgetReservation writes the last two, when a request is forwarded or decided.
 *
 * SQL NULL: every column in the CHECK is NOT NULL, so it is TRUE or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->unsignedSmallInteger('budget_year');
            $table->char('currency', 3);
            $table->decimal('amount', 12, 2);
            $table->decimal('reserved_amount', 12, 2)->default(0);
            $table->decimal('approved_amount', 12, 2)->default(0);
            $table->timestamps();

            // Decides duplicates, also between two concurrent creates (CreateBudget -> 409 BUDGET_EXISTS).
            $table->unique(['department_id', 'budget_year', 'currency']);
        });

        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE budgets ADD CONSTRAINT budgets_amounts CHECK (
                    amount > 0
                    AND reserved_amount >= 0
                    AND approved_amount >= 0
                    AND reserved_amount + approved_amount <= amount
                )
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('budgets')->exists()) {
            throw new RuntimeException('Cannot roll back: budgets exist.');
        }

        Schema::dropIfExists('budgets');
    }
};
