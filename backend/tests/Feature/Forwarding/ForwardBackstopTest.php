<?php

namespace Tests\Feature\Forwarding;

use App\Enums\RequestStatus;
use App\Models\PurchaseRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The forwarding constraints on their own. Rows are written with the query builder, bypassing the
 * API and the actions' row lock + checks, so only the database can refuse them.
 *
 * purchase_requests_forwarding_state: DRAFT/SUBMITTED have neither a selection nor a reason;
 * PENDING_APPROVAL/APPROVED/REJECTED have both, with a non-blank reason. The composite FK keeps
 * the selection inside the request's own quotations.
 */
class ForwardBackstopTest extends TestCase
{
    use RefreshDatabase;

    private const FORWARDED = ['PENDING_APPROVAL', 'APPROVED', 'REJECTED'];

    private function quotationId(PurchaseRequest $request): int
    {
        $supplier = $this->supplier();

        return DB::table('quotations')->insertGetId([
            'purchase_request_id' => $request->id,
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'total_amount' => '100.00',
            'currency' => $request->currency,
        ]);
    }

    private function write(PurchaseRequest $request, array $columns): void
    {
        DB::table('purchase_requests')->where('id', $request->id)->update($columns);
    }

    /** MySQL error number of the refused statement. */
    private function refusal(callable $write): int
    {
        try {
            $write();
        } catch (QueryException $e) {
            return $e->errorInfo[1];
        }

        $this->fail('The database accepted the row.');
    }

    private function assertCheckRefuses(PurchaseRequest $request, array $columns, string $case): void
    {
        $before = (array) DB::table('purchase_requests')->find($request->id);

        // 3819: check constraint violated.
        $this->assertSame(3819, $this->refusal(fn () => $this->write($request, $columns)), $case);
        $this->assertSame($before, (array) DB::table('purchase_requests')->find($request->id), "$case: row unchanged");
    }

    // --- The valid workflow -------------------------------------------------------------------

    public function test_database_accepts_the_valid_workflow_shapes(): void
    {
        $request = $this->requestIn(RequestStatus::Submitted);
        $own = $this->quotationId($request);

        // SUBMITTED with neither, as created and submitted.
        $this->assertNull($request->fresh()->selected_quotation_id);

        // Forwarding writes status, selection, reason and the approval level in one statement.
        $this->write($request, [
            'status' => 'PENDING_APPROVAL', 'selected_quotation_id' => $own, 'recommendation_reason' => "Best offer\n",
            'approval_levels' => 1, 'current_approval_level' => 1,
        ]);

        // A decision changes only the status; selection and reason stay.
        foreach (['APPROVED', 'REJECTED'] as $final) {
            $this->write($request, ['status' => $final]);
            $this->assertSame($final, $request->fresh()->status->value);
        }

        // The fixture for forwarded states satisfies the constraint too.
        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $this->assertNotNull($this->requestIn($status)->fresh()->selected_quotation_id);
        }
    }

    // --- Forwarded states must have both ------------------------------------------------------

    public function test_database_refuses_a_forwarded_state_without_selection_or_reason(): void
    {
        foreach (self::FORWARDED as $status) {
            $request = $this->requestIn(RequestStatus::Submitted);
            $own = $this->quotationId($request);

            $this->assertCheckRefuses($request, ['status' => $status], "$status with neither");
            $this->assertCheckRefuses($request, ['status' => $status, 'selected_quotation_id' => $own], "$status without a reason");
            $this->assertCheckRefuses($request, ['status' => $status, 'recommendation_reason' => 'Reason'], "$status without a selection");
        }
    }

    public function test_database_refuses_clearing_the_selection_or_reason_of_a_forwarded_request(): void
    {
        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);

            $this->assertCheckRefuses($request, ['selected_quotation_id' => null], "$status->value: selection cleared");
            $this->assertCheckRefuses($request, ['recommendation_reason' => null], "$status->value: reason cleared");
            $this->assertCheckRefuses($request, ['selected_quotation_id' => null, 'recommendation_reason' => null], "$status->value: both cleared");
        }
    }

    public function test_database_refuses_a_blank_reason(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);

        foreach (['' => 'empty', '   ' => 'spaces', "\t\n \r" => 'tabs and newlines'] as $reason => $case) {
            $this->assertCheckRefuses($request, ['recommendation_reason' => $reason], "blank reason: $case");
        }
    }

    // --- Earlier states must have neither -----------------------------------------------------

    public function test_database_refuses_a_selection_or_reason_before_forwarding(): void
    {
        foreach ([RequestStatus::Draft, RequestStatus::Submitted] as $status) {
            $request = $this->requestIn($status);
            $own = $this->quotationId($request);

            $this->assertCheckRefuses($request, ['selected_quotation_id' => $own, 'recommendation_reason' => 'Reason'], "$status->value with both");
            $this->assertCheckRefuses($request, ['selected_quotation_id' => $own], "$status->value with a selection");
            $this->assertCheckRefuses($request, ['recommendation_reason' => 'Reason'], "$status->value with a reason");
        }
    }

    public function test_database_refuses_a_forwarded_request_whose_status_goes_back_with_its_selection(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);

        // The selection and reason cannot stay behind on a SUBMITTED (or DRAFT) row.
        $this->assertCheckRefuses($request, ['status' => 'SUBMITTED'], 'back to SUBMITTED');
        $this->assertCheckRefuses($request, ['status' => 'DRAFT'], 'back to DRAFT');
    }

    // --- The selected quotation belongs to the request (composite FK) -------------------------

    public function test_database_refuses_selecting_another_requests_quotation(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);
        $foreign = $this->quotationId($this->requestIn(RequestStatus::Submitted));

        // 1452: no quotations row with (id, purchase_request_id) = (foreign, request).
        $this->assertSame(1452, $this->refusal(fn () => $this->write($request, ['selected_quotation_id' => $foreign])));
        $this->assertSame(1452, $this->refusal(fn () => $this->write($request, ['selected_quotation_id' => 999999])));
    }

    public function test_database_refuses_deleting_or_moving_the_selected_quotation(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);
        $selected = $request->selected_quotation_id;
        $other = $this->requestIn(RequestStatus::Submitted);

        // 1451: the selection still references the row.
        $this->assertSame(1451, $this->refusal(fn () => DB::table('quotations')->where('id', $selected)->delete()));
        $this->assertSame(1451, $this->refusal(
            fn () => DB::table('quotations')->where('id', $selected)->update(['purchase_request_id' => $other->id])
        ));
    }

    // --- The FORWARDED audit snapshot ---------------------------------------------------------

    public function test_database_requires_a_snapshot_on_forwarded_entries_only(): void
    {
        $request = $this->requestIn(RequestStatus::PendingApproval);
        $actor = $this->procurement();
        $entry = fn (string $event, ?string $details) => fn () => DB::table('audit_entries')->insert([
            'purchase_request_id' => $request->id, 'event' => $event, 'from_status' => 'SUBMITTED',
            'to_status' => 'PENDING_APPROVAL', 'actor_id' => $actor->id, 'actor_role' => 'PROCUREMENT',
            'occurred_at' => now(), 'restricted_details' => $details,
        ]);

        $this->assertSame(3819, $this->refusal($entry('FORWARDED', null)));
        $this->assertSame(3819, $this->refusal($entry('SUBMITTED', '{"supplier_name": "Leak"}')));

        $entry('FORWARDED', '{"supplier_name": "Supplier A"}')();
        $this->assertDatabaseCount('audit_entries', 1);
    }
}
