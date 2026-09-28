<?php

namespace Database\Factories;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixtures only. Production code creates and changes requests exclusively through
 * the domain actions (which also write audit entries); factories bypass them on purpose.
 *
 * @extends Factory<PurchaseRequest>
 */
class PurchaseRequestFactory extends Factory
{
    protected $model = PurchaseRequest::class;

    public function definition(): array
    {
        return [
            'owner_id' => User::factory()->employee(),
            'title' => null,
            'justification' => null,
            'currency' => null,
            'status' => RequestStatus::Draft,
        ];
    }

    public function complete(): static
    {
        return $this->state([
            'title' => 'Laptops for new hires',
            'justification' => 'Two developers start next month.',
            'currency' => 'EUR',
        ]);
    }

    public function status(RequestStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
