<?php

namespace Tests\Feature\Orders;

use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ApprovalLevels\BuildsApprovals;

/**
 * What the order tests share. Requests are approved and orders recorded through the API. Order statuses that no
 * endpoint writes yet are set directly in the database.
 */
trait BuildsOrders
{
    use BuildsApprovals;

    /** Approved now by Alpha, at its only level: EUR 2950.00, two lines. */
    protected function approved(): PurchaseRequest
    {
        $request = $this->quoted('2950.00');
        $request->items()->create(['description' => 'Docking station', 'quantity' => 5]);
        $this->forward($request, null)->assertOk();
        $this->approve($this->alpha, $request, 1)->assertOk();

        return $request->refresh();
    }

    protected function record(PurchaseRequest $request, array $overrides = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->procurement)
            ->postJson("/api/requests/{$request->id}/order", array_merge(['placed_on' => now()->utc()->toDateString(), 'previous_order_id' => null], $overrides));
    }

    /** An order of the selected quotation inserted directly, without lines or an audit entry; returns its id. */
    protected function insertOrder(PurchaseRequest $request, array $overrides = []): int
    {
        $quotation = Quotation::query()->findOrFail($overrides['quotation_id'] ?? $request->selected_quotation_id);

        return DB::table('purchase_orders')->insertGetId(array_merge([
            'purchase_request_id' => $request->id,
            'quotation_id' => $quotation->id,
            'supplier_id' => $quotation->supplier_id,
            'supplier_name' => $quotation->supplier_name,
            'currency' => $quotation->currency,
            'total_amount' => $quotation->total_amount,
            'placed_on' => '2026-12-10',
            'status' => 'ISSUED',
        ], $overrides));
    }

    protected function setOrderStatus(int $order, string $status): void
    {
        DB::table('purchase_orders')->where('id', $order)->update(['status' => $status]);
    }

    /** Every row an order could touch, for "nothing was stored" assertions. */
    protected function everything(): array
    {
        $tables = ['purchase_requests', 'requested_items', 'quotations', 'budgets', 'budget_changes', 'purchase_orders', 'purchase_order_items', 'audit_entries'];

        return array_combine($tables, array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(), $tables,
        ));
    }
}
