<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\Budget;
use App\Models\BudgetChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A budget, returned to Finance only. The detail also has its changes, oldest first. @mixin Budget */
class BudgetResource extends JsonResource
{
    use FormatsDates;

    public static function detail(Budget $budget): self
    {
        return new self($budget->load(['department', 'budgetChanges.actor']));
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'department' => ['id' => $this->department->id, 'name' => $this->department->name],
            'year' => $this->budget_year,
            'currency' => $this->currency,
            'amount' => $this->amount,
            'reserved_amount' => $this->reserved_amount,
            'approved_amount' => $this->approved_amount,
            'available_amount' => $this->availableAmount(),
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
