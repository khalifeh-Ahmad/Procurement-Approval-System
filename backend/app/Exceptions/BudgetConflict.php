<?php

namespace App\Exceptions;

use App\Models\Budget;

/** 409: the input is fine, but the budgets as they are now forbid it. The client should reload. */
class BudgetConflict extends ApiException
{
    /** The department already has a budget for that year and currency. */
    public static function exists(int $budgetId): self
    {
        return new self(
            409,
            'BUDGET_EXISTS',
            'This department already has a budget for that year and currency.',
            ['budget_id' => $budgetId],
        );
    }

    /** The caller changed the amount based on one that is no longer the current one. */
    public static function amountChanged(Budget $budget): self
    {
        return new self(
            409,
            'BUDGET_CHANGED',
            'The budget amount has changed; review and retry.',
            ['current_amount' => $budget->amount],
        );
    }
}
