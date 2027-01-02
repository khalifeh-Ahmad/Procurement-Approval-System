<?php

namespace Tests\Feature\Orders;

use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ApprovalLevels\BuildsApprovals;

/**
 * What the order tests share. Requests are approved, orders recorded, corrected and cancelled through the API.
 * CLOSED, which no action gives yet, is set directly in the database.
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

    /** Approved by Alpha at level 1 and Beta at level 2: EUR 18400.55. */
    protected function approvedTwice(): PurchaseRequest
    {
        $request = $this->atLevel2();
        $this->approve($this->beta, $request, 2)->assertOk();

        return $request->refresh();
    }

    protected function record(PurchaseRequest $request, array $overrides = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->procurement)
            ->postJson("/api/requests/{$request->id}/order", array_merge(['placed_on' => now()->utc()->toDateString(), 'previous_order_id' => null], $overrides));
    }

    /** Records the order, which must succeed; returns its id. */
    protected function recorded(PurchaseRequest $request, ?int $previous = null): int
    {
        return $this->record($request, ['previous_order_id' => $previous])->assertCreated()->json('data.order.id');
    }

    /**
     * POST …/order/$path. Asking is 'correction' or 'cancellation', the kind itself; the answers are
     * 'correction/withdraw', 'correction/decline' and 'correction/confirm', and the same for a cancellation.
     */
    protected function about(User $as, PurchaseRequest|int $request, string $path, array $body): TestResponse
    {
        $id = $request instanceof PurchaseRequest ? $request->id : $request;

        return $this->actingAs($as)->postJson("/api/requests/$id/order/$path", $body);
    }

    /** A complete body for $path. Asking replaces request $asked; an answer names it. */
    protected function bodyFor(string $path, int $order, ?int $asked): array
    {
        [$kind, $answer] = [...explode('/', $path), null];

        return match ($answer) {
            null => ['order_id' => $order, 'replaces_request_id' => $asked, 'reason' => 'Secret reason'],
            'confirm' => ["{$kind}_request_id" => $asked],
            default => ["{$kind}_request_id" => $asked, 'reason' => 'Secret reason'],
        };
    }

    /** Procurement asks for a correction or cancellation of this order, and gets it; returns the id of the entry that asks. */
    protected function ask(string $kind, PurchaseRequest $request, int $order, ?int $replaces = null): int
    {
        $this->about($this->procurement, $request, $kind, $this->bodyFor($kind, $order, $replaces))->assertOk();

        return DB::table('audit_entries')->where('purchase_request_id', $request->id)->max('id');
    }

    /** The answer to that request, which must succeed. */
    protected function answer(User $as, PurchaseRequest $request, string $path, int $asked): TestResponse
    {
        return $this->about($as, $request, $path, $this->bodyFor($path, 0, $asked))->assertOk();
    }

    /** Recorded and confirmed as an error by Alpha; returns the order's id and that of the request to correct it. */
    protected function wrongRecord(PurchaseRequest $request): array
    {
        $order = $this->record($request)->assertCreated()->json('data.order.id');
        $asked = $this->ask('correction', $request, $order);
        $this->answer($this->alpha, $request, 'correction/confirm', $asked);

        return [$order, $asked];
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
