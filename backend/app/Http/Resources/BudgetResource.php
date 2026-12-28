<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\Budget;
use App\Models\BudgetChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A budget as Finance gets it. The detail also has its changes, oldest first. @mixin Budget */
class BudgetResource extends JsonResource
{
    use FormatsDates;

    public static function detail(Budget $budget): self
    {
        return new self($budget->load(['department', 'budgetChanges.actor']));
    }

    /** What the staff request detail shows of its budget too. */
    public static function figures(Budget $budget): array
    {
        return [
            'id' => $budget->id,
            'department' => ['id' => $budget->department->id, 'name' => $budget->department->name],
            'year' => $budget->budget_year,
            'currency' => $budget->currency,
            'amount' => $budget->amount,
            'reserved_amount' => $budget->reserved_amount,
            'approved_amount' => $budget->approved_amount,
            'available_amount' => $budget->availableAmount(),
        ];
    }

    public function toArray(Request $request): array
    {
        return [
            ...self::figures($this->resource),
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
            'changes' => $this->whenLoaded('budgetChanges', fn () => $this->budgetChanges->map(fn (BudgetChange $change) => [
                'previous_amount' => $change->previous_amount,
                'new_amount' => $change->new_amount,
                'reason' => $change->reason,
                'changed_by' => ['id' => $change->actor->id, 'name' => $change->actor->name],
                'occurred_at' => $this->iso($change->occurred_at),
            ])->all()),
        ];
    }
}
