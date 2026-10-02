<?php

namespace Tests\Feature\Currencies;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_role_reads_the_fixed_currency_list(): void
    {
        foreach ([$this->employee(), $this->procurement(), $this->manager()] as $user) {
            $this->actingAs($user)
                ->getJson('/api/currencies')
                ->assertOk()
                ->assertExactJson(['data' => ['EUR', 'USD', 'GBP']]);
        }
    }

    public function test_a_guest_gets_401(): void
    {
        $this->assertApiError($this->getJson('/api/currencies'), 401, 'UNAUTHENTICATED');
    }
}
