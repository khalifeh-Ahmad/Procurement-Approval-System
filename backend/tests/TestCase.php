<?php

namespace Tests;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function employee(): User
    {
        return User::factory()->employee()->create();
    }

    protected function procurement(): User
    {
        return User::factory()->procurement()->create();
    }

    protected function manager(): User
    {
        return User::factory()->manager()->create();
    }

    /** A draft owned by $owner with the given items ([description, quantity] pairs). */
    protected function draftFor(User $owner, bool $complete = true, array $items = [['Laptop', 2]]): PurchaseRequest
    {
        $factory = PurchaseRequest::factory()->for($owner, 'owner');
        $request = ($complete ? $factory->complete() : $factory)->create();

        foreach ($items as [$description, $quantity]) {
            $request->items()->create(['description' => $description, 'quantity' => $quantity]);
        }

        return $request;
    }

    protected function requestIn(RequestStatus $status, ?User $owner = null): PurchaseRequest
    {
        $request = PurchaseRequest::factory()->complete()->status($status)
            ->for($owner ?? $this->employee(), 'owner')->create();
        $request->items()->create(['description' => 'Laptop', 'quantity' => 2]);

        return $request;
    }

    protected function supplier(string $name = 'Supplier A'): Supplier
    {
        return Supplier::factory()->create(['name' => $name]);
    }

    /**
     * A quotation inserted directly (bypassing the actions and the revision), e.g. to set up a
     * request that has since been forwarded or decided.
     */
    protected function quotationOn(PurchaseRequest $request, Supplier $supplier, string $amount = '3100.00'): Quotation
    {
        $quotation = new Quotation;
        $quotation->forceFill([
            'purchase_request_id' => $request->id,
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'total_amount' => $amount,
            'currency' => $request->currency,
        ])->save();

        return $quotation;
    }

    protected function assertApiError(TestResponse $response, int $status, string $code): TestResponse
    {
        return $response->assertStatus($status)->assertJsonPath('code', $code)->assertJsonMissingPath('data');
    }

    /** Every key at any depth of a decoded JSON document. */
    protected function allKeys(array $json): array
    {
        $keys = [];

        $walk = function (array $node) use (&$walk, &$keys) {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($json);

        return array_values(array_unique($keys));
    }
}
