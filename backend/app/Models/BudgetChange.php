<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable record of a budget's creation or a change of its amount. Rows are only ever inserted, inside
 * the same transaction as the amount they describe.
 */
class BudgetChange extends Model
{
    const CREATED_AT = 'occurred_at';

    const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'previous_amount' => 'decimal:2',
            'new_amount' => 'decimal:2',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Budget changes are immutable.'));
        static::deleting(fn () => throw new LogicException('Budget changes are immutable.'));
    }

    /** $previousAmount is null when the budget was just created. */
    public static function record(Budget $budget, ?string $previousAmount, User $actor, string $reason): self
    {
        $change = new self;
        $change->budget_id = $budget->id;
        $change->actor_id = $actor->id;
        $change->previous_amount = $previousAmount;
        $change->new_amount = $budget->amount;
        $change->reason = $reason;
        $change->save();

        return $change;
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
