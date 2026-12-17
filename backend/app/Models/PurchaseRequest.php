<?php

namespace App\Models;

use App\Enums\RequestStatus;
use Database\Factories\PurchaseRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseRequest extends Model
{
    /** @use HasFactory<PurchaseRequestFactory> */
    use HasFactory;

    // Nothing is mass-assignable: the domain actions set every column explicitly.
    protected $guarded = ['*'];

    // Staff-only forwarding, assignment and approval-level data (AC6.2): never serialised by accident.
    // (The number of levels would tell an Employee that the amount is above the threshold.)
    protected $hidden = [
        'selected_quotation_id', 'recommendation_reason', 'assigned_manager_id',
        'approval_levels', 'current_approval_level', 'approval_threshold', 'second_manager_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => RequestStatus::class,
            'quotation_revision' => 'integer',
            'selected_quotation_id' => 'integer',
            'assigned_manager_id' => 'integer',
            'approval_levels' => 'integer',
            'current_approval_level' => 'integer',
            'approval_threshold' => 'decimal:2',
            'second_manager_id' => 'integer',
        ];
    }

    /**
     * The only columns Employee reads select (AC6.2): never the selection, the recommendation reason
     * or the assigned Manager.
     * With Model::shouldBeStrict, touching any other attribute on an Employee read throws.
     */
    public const EMPLOYEE_COLUMNS = ['id', 'owner_id', 'title', 'justification', 'currency', 'status', 'created_at', 'updated_at'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** The current responsible Manager (staff-only). NULL before forwarding, and on legacy requests. */
    public function assignedManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_manager_id');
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

    public function auditEntries(): HasMany
    {
        return $this->hasMany(AuditEntry::class)->orderBy('id');
    }

    /**
     * The single visibility rule (AC6.1, AC6.3, N1, N6):
     * an Employee sees only their own requests (drafts included);
     * Procurement and Managers see every request that is not a DRAFT.
     * Visibility is not permission: only the assigned Manager may decide (DecideRequest).
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->role->isStaff()) {
            $query->where('status', '!=', RequestStatus::Draft->value);
        } else {
            $query->where('owner_id', $user->id);
        }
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
