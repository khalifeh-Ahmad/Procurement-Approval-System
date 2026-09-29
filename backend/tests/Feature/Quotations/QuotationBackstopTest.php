<?php

namespace Tests\Feature\Quotations;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The quotations constraints on their own. Rows are written with the query builder, bypassing
 * the API and the actions, so only the database can refuse them.
 */
class QuotationBackstopTest extends TestCase
{
    use RefreshDatabase;

    private function insert(PurchaseRequest $request, array $overrides = []): void
    {
        $supplier = $this->supplier();

        DB::table('quotations')->insert(array_merge([
            'purchase_request_id' => $request->id,
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'total_amount' => '100.00',
            'currency' => $request->currency,
        ], $overrides));
    }

    public function test_database_accepts_a_valid_row(): void
    {
        $this->insert($this->requestIn(RequestStatus::Submitted));

        $this->assertDatabaseCount('quotations', 1);
    }

    public function test_database_refuses_a_currency_other_than_the_requests(): void
    {
        $this->expectException(QueryException::class);
        $this->insert($this->requestIn(RequestStatus::Submitted), ['currency' => 'USD']);
    }

    public function test_database_refuses_changing_the_request_currency_under_existing_quotations(): void
    {
        $request = $this->requestIn(RequestStatus::Submitted);
        $this->insert($request);

        $this->expectException(QueryException::class);
        DB::table('purchase_requests')->where('id', $request->id)->update(['currency' => 'USD']);
    }

    public function test_database_refuses_zero_and_negative_amounts(): void
    {
        $request = $this->requestIn(RequestStatus::Submitted);

        foreach (['0.00', '-1.00'] as $amount) {
            try {
                $this->insert($request, ['total_amount' => $amount]);
                $this->fail("Amount $amount should be refused.");
            } catch (QueryException) {
            }
        }

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_database_refuses_deleting_a_supplier_that_has_quotations(): void
    {
        $this->insert($this->requestIn(RequestStatus::Submitted));

        $this->expectException(QueryException::class);
        DB::table('suppliers')->delete();
    }
}
