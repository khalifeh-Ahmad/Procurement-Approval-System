<?php

namespace App\Support;

use App\Exceptions\CodedValidationException;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Models\Quotation;

/**
 * The only code that changes a budget's reserved_amount and approved_amount. Each method runs inside the
 * caller's transaction, after the request lock (and the quotation locks when forwarding), and locks the
 * budget last: the caller must not lock another request or budget after it. That order is what keeps two
 * requests of one department from deadlocking.
 */
class BudgetReservation
{
    /**
     * Reserves the whole selected amount in the budget of the request's department, the current UTC year and
     * the quotation's currency, and returns that budget; or refuses (422) and changes nothing.
     */
    public static function reserve(PurchaseRequest $request, Quotation $selected): Budget
    {
        $year = now()->utc()->year;
        $department = $request->department->name;

        // A locking read, so the figures are the latest committed ones whatever this transaction's read snapshot is.
        $budget = Budget::query()->of($request->department_id, $year, $selected->currency)->lockForUpdate()->first();

        if ($budget === null) {
            throw CodedValidationException::make('NO_BUDGET', 'There is no budget for this request.', [
                'selected_quotation_id' => ["$department has no $selected->currency budget for $year."],
            ]);
        }

        if (! $budget->fits($selected->total_amount)) {
            throw CodedValidationException::make('BUDGET_EXCEEDED', 'The selected quotation is more than the available budget.', [
                'selected_quotation_id' => ["$selected->currency $selected->total_amount is more than the $budget->currency {$budget->availableAmount()} available to $department in $year."],
            ]);
        }

        $budget->reserved_amount = Money::fromCents(Money::cents($budget->reserved_amount) + Money::cents($selected->total_amount));
        $budget->save();

        return $budget;
    }

    /** A rejection, at any level: the whole reservation is available again. */
    public static function release(PurchaseRequest $request): void
    {
        self::settle($request, approved: false);
    }

    /** The final approval: the amount moves from reserved to approved, so what is available does not change. */
    public static function approve(PurchaseRequest $request): void
    {
        self::settle($request, approved: true);
    }

    /**
     * A confirmed cancellation of the order: the whole approved amount is available again. Returns that amount, or null
     * without a budget. reserved_amount stays as it is: what is reserved there belongs to other requests.
     */
    public static function releaseApproved(PurchaseRequest $request): ?string
    {
        if ($request->budget_id === null) {
            return null;
        }

        $amount = $request->selectedQuotation()->firstOrFail()->total_amount;
        $budget = Budget::query()->whereKey($request->budget_id)->lockForUpdate()->firstOrFail();

        $budget->approved_amount = Money::fromCents(Money::cents($budget->approved_amount) - Money::cents($amount));
        $budget->save();

        return $amount;
    }

    private static function settle(PurchaseRequest $request, bool $approved): void
    {
        // Forwarded before budgets were used: nothing was reserved.
        if ($request->budget_id === null) {
            return;
        }

        // What was reserved: a selected quotation cannot change after forwarding.
        $amount = Money::cents($request->selectedQuotation()->firstOrFail()->total_amount);
        $budget = Budget::query()->whereKey($request->budget_id)->lockForUpdate()->firstOrFail();

        $budget->reserved_amount = Money::fromCents(Money::cents($budget->reserved_amount) - $amount);
        if ($approved) {
            $budget->approved_amount = Money::fromCents(Money::cents($budget->approved_amount) + $amount);
        }
        $budget->save();
    }
}
