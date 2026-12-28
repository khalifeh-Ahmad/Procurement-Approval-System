<?php

namespace App\Models;

use App\Support\Money;
use Database\Factories\BudgetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What one department may use in one calendar year (UTC) and one currency. Created and changed only
 * through CreateBudget and ChangeBudgetAmount, which also write its budget_changes entry.
 */
class Budget extends Model
{
    /** @use HasFactory<BudgetFactory> */
    use HasFactory;

    // Nothing is mass-assignable: the actions set every column explicitly.
    protected $guarded = ['*'];

    protected $attributes = ['reserved_amount' => '0.00', 'approved_amount' => '0.00'];

    protected function casts(): array
    {
        return [
            'budget_year' => 'integer',
            // Money is a decimal string ("50000.00"), never a float.
            'amount' => 'decimal:2',
            'reserved_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Oldest first. Not named changes(): Eloquent already uses $changes for a model's own changed attributes. */
    public function budgetChanges(): HasMany
    {
        return $this->hasMany(BudgetChange::class)->orderBy('id');
    }

    /** Reserved plus approved, in cents: the amount can never go below it. */
    public function centsInUse(): int
    {
        return Money::cents($this->reserved_amount) + Money::cents($this->approved_amount);
    }

    /** What new requests could still reserve. Never negative (budgets_amounts). */
    public function availableAmount(): string
    {
        return Money::fromCents(Money::cents($this->amount) - $this->centsInUse());
    }

    /** Non-numeric ids are a 404 (MySQL would otherwise compare '5abc' as 5). */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return ctype_digit((string) $value) ? static::query()->whereKey((int) $value)->first() : null;
    }
}
