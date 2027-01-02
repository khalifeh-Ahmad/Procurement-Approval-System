<?php

namespace Tests;

use App\Enums\RequestStatus;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\User;
use App\Support\TestDatabaseGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait (RefreshDatabase, DatabaseTruncation) migrates or truncates: the whole
     * suite refuses to start unless it is connected to procurement_test as procurement_test.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        TestDatabaseGuard::assertSafe();
    }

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

    protected function finance(): User
    {
        return User::factory()->finance()->create();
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

    /**
     * A request in $status, created directly (bypassing the actions and the audit log). A request
     * past SUBMITTED gets what the database requires of it (purchase_requests_forwarding_state):
     * one quotation, selected, with a recommendation reason, written together as ForwardRequest does.
     * $assignedManager is the current Manager; without one, a request past SUBMITTED is a legacy
     * request (forwarded before assignment existed). A request past SUBMITTED has no budget, like one
     * forwarded before budgets were used.
     */
    protected function requestIn(RequestStatus $status, ?User $owner = null, ?User $assignedManager = null): PurchaseRequest
    {
        $forwarded = in_array($status, [RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected], true);

        $request = PurchaseRequest::factory()->complete()->status($forwarded ? RequestStatus::Submitted : $status)
            ->for($owner ?? $this->employee(), 'owner')->create();
        $request->items()->create(['description' => 'Laptop', 'quantity' => 2]);

        if ($forwarded) {
            $selected = $this->quotationOn($request, $this->supplier('Fixture Supplier'));
            $request->forceFill([
                'status' => $status,
                'selected_quotation_id' => $selected->id,
                'recommendation_reason' => 'Fixture recommendation',
                'assigned_manager_id' => $assignedManager?->id,
                'approval_levels' => 1,
                'current_approval_level' => 1,
            ])->save();
        }

        return $request;
    }

    /**
     * What forwarding $request needs: a budget of its department, the current UTC year and its currency. An
     * existing one is returned as it is; otherwise it is the largest possible, unless $amount is given.
     */
    protected function budgetFor(PurchaseRequest $request, string $amount = '9999999999.99'): Budget
    {
        $year = now()->utc()->year;

        return Budget::query()->of($request->department_id, $year, $request->currency)->first()
            ?? Budget::factory()->create(['department_id' => $request->department_id, 'budget_year' => $year, 'currency' => $request->currency, 'amount' => $amount])->refresh();
    }

    /**
     * The totals of every budget are the selected quotations of the requests that use it: pending ones reserved, approved
     * ones approved, except those whose order is CANCELLED. An order in any other status takes nothing out.
     */
    protected function assertBudgetsMatchTheirRequests(): void
    {
        $notCancelled = "not exists (select 1 from purchase_orders o where o.purchase_request_id = r.id and o.status = 'CANCELLED')";
        $sum = fn (string $status, string $and = '1 = 1') => "coalesce((select sum(q.total_amount) from purchase_requests r join quotations q on q.id = r.selected_quotation_id where r.budget_id = budgets.id and r.status = '$status' and $and), 0.00)";
        $budgets = DB::table('budgets')->selectRaw("id, reserved_amount, approved_amount, {$sum('PENDING_APPROVAL')} as pending, {$sum('APPROVED', $notCancelled)} as approved")->get();

        $this->assertNotEmpty($budgets);
        foreach ($budgets as $budget) {
            $this->assertSame([$budget->pending, $budget->approved], [$budget->reserved_amount, $budget->approved_amount], "budget $budget->id: reserved, approved");
        }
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
