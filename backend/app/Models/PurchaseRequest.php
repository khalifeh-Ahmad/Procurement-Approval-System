<?php

namespace App\Models;

use App\Enums\AuditEvent;
use App\Enums\OrderStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use Database\Factories\PurchaseRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PurchaseRequest extends Model
{
    /** @use HasFactory<PurchaseRequestFactory> */
    use HasFactory;

    // Nothing is mass-assignable: the domain actions set every column explicitly.
    protected $guarded = ['*'];

    // Staff-only department, budget, forwarding, assignment, approval-level and order data (AC6.2): never serialised by accident.
    // (The number of levels would tell an Employee that the amount is above the threshold.)
    protected $hidden = [
        'department_id', 'budget_id', 'selected_quotation_id', 'recommendation_reason', 'assigned_manager_id',
        'approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id',
        'approved_before_orders',
    ];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'budget_id' => 'integer',
            'status' => RequestStatus::class,
            'quotation_revision' => 'integer',
            'selected_quotation_id' => 'integer',
            'assigned_manager_id' => 'integer',
            'approval_levels' => 'integer',
            'current_approval_level' => 'integer',
            'approval_threshold' => 'decimal:2',
            'second_manager_id' => 'integer',
            'approved_before_orders' => 'boolean',
        ];
    }

    /**
     * The only columns Employee reads select (AC6.2): never the department, the budget, the
     * selection, the recommendation reason, the assigned Manager or the order marker.
     * With Model::shouldBeStrict, touching any other attribute on an Employee read throws.
     */
    public const EMPLOYEE_COLUMNS = ['id', 'owner_id', 'title', 'justification', 'currency', 'status', 'created_at', 'updated_at'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * The owner's department when the request was submitted (staff-only); it stays when the owner moves.
     * NULL on a DRAFT, and on requests forwarded before departments existed.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * The budget the request was forwarded against (staff-only), of the forwarding date's UTC year. NULL before
     * forwarding, and on requests forwarded before budgets were used.
     */
    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    /**
     * The level-1 Manager (staff-only): the current one, or once level 1 has approved, the one who
     * approved. NULL before forwarding, and on legacy requests.
     */
    public function assignedManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_manager_id');
    }

    /** The level-2 Manager (staff-only). NULL unless the request needs two approvals. */
    public function secondManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_manager_id');
    }

    /** Staff-only data, like quotations(). NULL before forwarding. */
    public function selectedQuotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'selected_quotation_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RequestedItem::class)->orderBy('id');
    }

    /** Staff-only data: employee code paths never load this relation (AC6.2). */
    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class)->orderBy('id');
    }

    /**
     * The order that counts (staff-only), in any status but RECORDED_IN_ERROR; at most one (unique key). Read through
     * the generated column, so records confirmed as errors are never taken for it.
     */
    public function order(): HasOne
    {
        return $this->hasOne(PurchaseOrder::class, 'current_for_request_id');
    }

    /** Kept records of orders that were never placed (staff-only), newest first. */
    public function ordersRecordedInError(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class)->where('status', OrderStatus::RecordedInError)->orderByDesc('id');
    }

    public function auditEntries(): HasMany
    {
        return $this->hasMany(AuditEntry::class)->orderBy('id');
    }

    /**
     * The entry (staff-only) that asked for the correction or cancellation that is pending or was declined, of the kind
     * the order's status names; null when the order has none.
     */
    public function currentOrderRequest(): ?AuditEntry
    {
        $asked = match ($this->order?->status) {
            OrderStatus::CorrectionRequested, OrderStatus::CorrectionDeclined => AuditEvent::OrderCorrectionRequested,
            OrderStatus::CancellationRequested, OrderStatus::CancellationDeclined => AuditEvent::OrderCancellationRequested,
            default => null,
        };

        return $asked === null ? null : $this->auditEntries->last(fn (AuditEntry $entry) => $entry->event === $asked
            && $entry->restricted_details['order_id'] === $this->order->id);
    }

    /**
     * The single visibility rule (AC6.1, AC6.3, N1, N6):
     * an Employee sees only their own requests (drafts included);
     * Procurement and Managers see every request that is not a DRAFT;
     * any other role (Finance) sees none, even if a route forgets its role gate.
     * Visibility is not permission: only the Manager of the current level may decide (DecideRequest).
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->role->isStaff()) {
            $query->where('status', '!=', RequestStatus::Draft->value);
        } elseif ($user->role === Role::Employee) {
            $query->where('owner_id', $user->id);
        } else {
            $query->whereRaw('1 = 0');
        }
    }

    /**
     * The Manager of the current approval level: the only one who may decide while the request is
     * PENDING_APPROVAL. NULL on a legacy request without a Manager. scopeActionableFor() is the same
     * rule as a query; change them together. Once APPROVED, it is the Manager who gave the final approval
     * and alone declines or confirms a request about the order (AnswerAboutOrder); StaffRequestDetail names them as
     * confirming_manager by the same rule.
     */
    public function currentApproverId(): ?int
    {
        return $this->current_approval_level === 2 ? $this->second_manager_id : $this->assigned_manager_id;
    }

    /** Requests awaiting this Manager's decision now: PENDING_APPROVAL, and currentApproverId() is theirs. */
    public function scopeActionableFor(Builder $query, User $manager): void
    {
        $query->where('status', RequestStatus::PendingApproval->value)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('current_approval_level', 1)->where('assigned_manager_id', $manager->id))
                ->orWhere(fn (Builder $query) => $query->where('current_approval_level', 2)->where('second_manager_id', $manager->id)));
    }

    /**
     * {purchaseRequest} route parameters resolve only within the caller's visibility,
     * so a request the caller may not see is indistinguishable from one that does not exist (404).
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $user = request()->user();

        if ($user === null || ! ctype_digit((string) $value)) {
            return null;
        }

        return static::query()
            ->visibleTo($user)
            ->when(! $user->role->isStaff(), fn ($query) => $query->select(self::EMPLOYEE_COLUMNS))
            ->whereKey((int) $value)
            ->first();
    }

    /**
     * Scoped child bindings ({quotation}): only this request's quotations resolve, so a quotation
     * of another request is a 404. Non-numeric ids are a 404 too.
     */
    public function resolveChildRouteBinding($childType, $value, $field): ?Model
    {
        return ctype_digit((string) $value) ? parent::resolveChildRouteBinding($childType, (int) $value, $field) : null;
    }
}
