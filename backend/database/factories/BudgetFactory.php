<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixtures only: a budget without its budget_changes entry (CreateBudget writes both).
 *
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    protected $model = Budget::class;

    public function definition(): array
    {
        return [
            'department_id' => Department::factory(),
            'budget_year' => now()->utc()->year,
            'currency' => 'EUR',
            'amount' => '50000.00',
        ];
    }
}
