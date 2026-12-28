<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The budget a request was forwarded against. It holds the amount of the selected quotation: reserved while
 * PENDING_APPROVAL, approved once APPROVED, neither once REJECTED.
 *
 * The composite foreign key (budget_id, department_id, currency) -> budgets(id, department_id, currency)
 * makes MySQL refuse a budget of another department or currency. It is skipped while any of the three is
 * NULL, so the CHECK allows a budget only together with a department and a currency.
 *
 * No backfill: requests already forwarded or decided keep budget_id NULL, which means outside budget
 * control. No row, and no updated_at, is changed.
 *
 * Rolling back refuses once a request has a budget: which budget holds its amount would be lost.
 *
 * Deployment: like the department on requests, this migration and the application code go together (in
 * maintenance mode). From then on a forward is refused until Finance has created the budget it needs.
 *
 * Not enforced here (needs another table): that reserved_amount and approved_amount equal the sums over the
 * requests, and that a newly forwarded request has a budget. BudgetReservation and ForwardRequest see to it.
 *
 * SQL NULL: status is NOT NULL and the IS [NOT] NULL tests are never UNKNOWN, so each branch is TRUE
 * or FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            // Target of the composite FK below (id alone is already unique; the three together are what is referenced).
            $table->unique(['id', 'department_id', 'currency'], 'budgets_id_department_currency_unique');
        });

        Schema::table('purchase_requests', function (Blueprint $table) {
            // Staff-only, like department_id. Never in any Employee response.
            $table->unsignedBigInteger('budget_id')->nullable()->after('department_id');

            $table->foreign(['budget_id', 'department_id', 'currency'], 'purchase_requests_budget_foreign')
                ->references(['id', 'department_id', 'currency'])->on('budgets')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        $this->replaceCheck(<<<'SQL'
            (status = 'DRAFT' AND department_id IS NULL AND budget_id IS NULL)
            OR
            (status = 'SUBMITTED' AND department_id IS NOT NULL AND budget_id IS NULL)
            OR
            (status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')
                AND (budget_id IS NULL OR (department_id IS NOT NULL AND currency IS NOT NULL)))
            SQL);
    }

    public function down(): void
    {
        if (DB::table('purchase_requests')->whereNotNull('budget_id')->exists()) {
            throw new RuntimeException('Cannot roll back: requests with a budget exist.');
        }

        // As 2026_12_28_100200 created it.
        $this->replaceCheck(<<<'SQL'
            (status = 'DRAFT' AND department_id IS NULL)
            OR
            (status = 'SUBMITTED' AND department_id IS NOT NULL)
            OR
            status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')
            SQL);

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropForeign('purchase_requests_budget_foreign');
            $table->dropIndex('purchase_requests_budget_foreign');
            $table->dropColumn('budget_id');
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->dropUnique('budgets_id_department_currency_unique');
        });
    }

    /** In one statement, so there is always a rule. */
    private function replaceCheck(string $rule): void
    {
        // Enforced by MySQL >= 8.0.16. SQLite is not a supported test target.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchase_requests DROP CHECK purchase_requests_department_state, ADD CONSTRAINT purchase_requests_department_state CHECK ($rule)");
        }
    }
};
