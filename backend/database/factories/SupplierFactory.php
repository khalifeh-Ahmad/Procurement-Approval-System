<?php

namespace Database\Factories;

use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/** Test fixtures only: fictional suppliers. @extends Factory<Supplier> */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    public function definition(): array
    {
        return [
            'name' => 'Supplier '.fake()->unique()->lexify('????'),
            'contact_details' => null,
        ];
    }
}
