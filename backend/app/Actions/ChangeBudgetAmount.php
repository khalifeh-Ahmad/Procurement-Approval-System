<?php

namespace App\Actions;

use App\Exceptions\BudgetConflict;
use App\Exceptions\CodedValidationException;
use App\Models\Budget;
use App\Models\BudgetChange;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Finance changes the amount of a budget, whatever its year. One transaction:
 *   lock the budget -> expected amount (409) -> not below what is reserved or approved (422)
 *   -> really a change (422) -> store the amount -> budget_changes entry -> commit.
 */
class ChangeBudgetAmount
{
    /** @param  array{amount: string, expected_amount: string, reason: string}  $data */
    public function handle(Budget $budget, User $actor, array $data): Budget
    {
        return DB::transaction(function () use ($budget, $actor, $data) {
            $locked = Budget::query()->whereKey($budget->id)->lockForUpdate()->firstOrFail();

            $previous = $locked->amount;
            $new = Money::normalise($data['amount']);

            if (Money::cents(Money::normalise($data['expected_amount'])) !== Money::cents($previous)) {
                throw BudgetConflict::amountChanged($locked);
            }

            if (Money::cents($new) < $locked->centsInUse()) {
                $inUse = $locked->currency.' '.Money::fromCents($locked->centsInUse());

                throw $this->refused("The amount cannot be below $inUse, which is already reserved or approved.");
            }

            if (Money::cents($new) === Money::cents($previous)) {
                throw $this->refused("The amount is already $locked->currency $previous.");
            }

            $locked->amount = $new;
            $locked->save();

            BudgetChange::record($locked, $previous, $actor, $data['reason']);

            return $locked;
        });
    }

    private function refused(string $message): CodedValidationException
    {
        return CodedValidationException::make('VALIDATION_FAILED', 'The given data was invalid.', ['amount' => [$message]]);
    }
}
