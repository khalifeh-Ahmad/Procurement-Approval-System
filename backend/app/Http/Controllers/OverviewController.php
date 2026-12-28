<?php

namespace App\Http\Controllers;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Http\Resources\Concerns\FormatsDates;
use App\Models\AuditEntry;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The staff dashboard (API contract §2.6), read-only. Every figure covers the caller's visible
 * requests (no drafts, not even as a count), so it agrees with the request list; only
 * needs_action is personal. Aggregates use toBase(): SUM stays a decimal string, and no enum cast
 * runs on grouped rows.
 */
class OverviewController extends Controller
{
    use FormatsDates;

    private const NEEDS_ACTION_LIMIT = 6;

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse(['data' => [
            'status_counts' => $this->statusCounts($user),
            'unassigned_pending' => PurchaseRequest::query()->visibleTo($user)
                ->where('status', RequestStatus::PendingApproval->value)
                ->whereNull('assigned_manager_id')
                ->count(),
            'monthly' => $this->monthly($user),
            'approved_value' => $this->approvedValue($user),
            'needs_action' => $this->needsAction($user),
        ]]);
    }

    /** @return array<string, int> */
    private function statusCounts(User $user): array
    {
        $counts = PurchaseRequest::query()->visibleTo($user)->toBase()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'SUBMITTED' => $counts->get('SUBMITTED', 0),
            'PENDING_APPROVAL' => $counts->get('PENDING_APPROVAL', 0),
            'APPROVED' => $counts->get('APPROVED', 0),
            'REJECTED' => $counts->get('REJECTED', 0),
        ];
    }

    /** The last 12 UTC months, oldest first, the current one included; empty months are zeros. */
    private function monthly(User $user): array
    {
        // startOfMonth first: subtracting months from the 31st would overflow into the next month.
        $start = now()->startOfMonth()->subMonths(11);

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $start->copy()->addMonths($i)->format('Y-m');
            $months[$month] = ['month' => $month, 'submitted' => 0, 'approved' => 0, 'rejected' => 0];
        }

        $rows = AuditEntry::query()->toBase()
            ->selectRaw("DATE_FORMAT(occurred_at, '%Y-%m') AS month, event, COUNT(*) AS total")
            ->whereIn('event', [AuditEvent::Submitted->value, AuditEvent::Approved->value, AuditEvent::Rejected->value])
            ->where('occurred_at', '>=', $start)
            // An entry written after now() was read (month rollover) has no bucket.
            ->where('occurred_at', '<', $start->copy()->addMonths(12))
            ->whereIn('purchase_request_id', PurchaseRequest::query()->visibleTo($user)->select('id'))
            ->groupBy('month', 'event')
            ->get();

        foreach ($rows as $row) {
            $months[$row->month][strtolower($row->event)] = $row->total;
        }

        return array_values($months);
    }

    /** All time, one total per currency: amounts are never converted or added across currencies. */
    private function approvedValue(User $user): array
    {
        return PurchaseRequest::query()->visibleTo($user)->toBase()
            ->join('quotations', 'quotations.id', '=', 'purchase_requests.selected_quotation_id')
            ->where('status', RequestStatus::Approved->value)
            ->selectRaw('quotations.currency, SUM(quotations.total_amount) AS total_amount')
            ->groupBy('quotations.currency')
            ->orderBy('quotations.currency')
            ->get()
            ->map(fn (object $row) => ['currency' => $row->currency, 'total_amount' => $row->total_amount])
            ->all();
    }

    /** Procurement: every SUBMITTED request. Manager: the requests awaiting their decision now. */
    private function needsAction(User $user): array
    {
        $isManager = $user->role === Role::Manager;

        $query = PurchaseRequest::query()->visibleTo($user);
        $isManager
            ? $query->actionableFor($user)
            : $query->where('status', RequestStatus::Submitted->value);

        $total = $query->count();

        // The event that began the current wait. A Manager at level 2 waits since the first approval.
        $waitingSince = $isManager
            ? DB::raw(sprintf(
                "CASE WHEN purchase_requests.current_approval_level = 2 THEN '%s' ELSE '%s' END",
                AuditEvent::Level1Approved->value,
                AuditEvent::Forwarded->value,
            ))
            : AuditEvent::Submitted->value;

        // A subselect, not a join, so it can never drop a request that `total` counts. At most one
        // entry matches: UNIQUE(purchase_request_id, step), and for the first approval
        // UNIQUE(purchase_request_id, decision_level).
        $items = $query
            ->select(['id', 'title', 'status', 'owner_id', 'currency', 'selected_quotation_id', 'current_approval_level'])
            ->addSelect(['waiting_since' => AuditEntry::query()
                ->select('occurred_at')
                ->whereColumn('purchase_request_id', 'purchase_requests.id')
                ->where('event', $waitingSince)])
            ->withCasts(['waiting_since' => 'datetime'])
            ->with(['owner:id,name', 'selectedQuotation:id,total_amount'])
            ->orderBy('waiting_since')
            ->orderBy('id')
            ->limit(self::NEEDS_ACTION_LIMIT)
            ->get()
            ->map(fn (PurchaseRequest $item) => [
                'id' => $item->id,
                'title' => $item->title,
                'status' => $item->status->value,
                'owner' => ['id' => $item->owner->id, 'name' => $item->owner->name],
                'currency' => $item->currency,
                'selected_amount' => $item->selectedQuotation?->total_amount,
                'waiting_since' => $this->iso($item->waiting_since),
                // Null for Procurement: a SUBMITTED request has no approval level yet.
                'approval_level' => $item->current_approval_level,
            ])
            ->all();

        return ['total' => $total, 'items' => $items];
    }
}
