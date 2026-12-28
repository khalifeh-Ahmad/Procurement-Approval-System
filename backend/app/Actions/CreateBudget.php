<?php

namespace App\Actions;

use App\Exceptions\BudgetConflict;
use App\Models\Budget;
use App\Models\BudgetChange;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Finance creates the budget of a department, year and currency, with its first budget_changes entry.
 * The unique key decides duplicates, not a query before the insert: a concurrent create waits for the
 * other one's transaction, and is then refused in the same way (409).
 */
class CreateBudget
{
    /** @param  array{department_id: int, year: int, currency: string, amount: string, reason: string}  $data */
    public function handle(User $actor, array $data): Budget
    {
        try {
            return DB::transaction(function () use ($actor, $data) {
                $budget = new Budget;
                $budget->department_id = (int) $data['department_id'];
                $budget->budget_year = (int) $data['year'];
                $budget->currency = $data['currency'];
                $budget->amount = Money::normalise($data['amount']);
                $budget->save();

                BudgetChange::record($budget, null, $actor, $data['reason']);

                return $budget;
            });
        } catch (UniqueConstraintViolationException) {
            // Read after the rollback, so it sees the budget the other transaction committed.
            throw BudgetConflict::exists(Budget::query()
                ->where('department_id', $data['department_id'])
                ->where('budget_year', $data['year'])
                ->where('currency', $data['currency'])
                ->valueOrFail('id'));
        }
    }
}
