<?php

namespace App\Models;

use App\Enums\AuditEvent;
use App\Enums\RequestStatus;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable business audit entry (AC5.4). Rows are only ever inserted, inside the
 * same transaction as the state change they describe (AC5.2).
 */
class AuditEntry extends Model
{
    const CREATED_AT = 'occurred_at';

    const UPDATED_AT = null;

    protected $guarded = ['*'];

    // Staff-only FORWARDED snapshot (AC6.2): never serialised by accident.
    protected $hidden = ['restricted_details'];

    protected function casts(): array
    {
        return [
            'event' => AuditEvent::class,
            'from_status' => RequestStatus::class,
            'to_status' => RequestStatus::class,
            'actor_role' => Role::class,
            'occurred_at' => 'datetime',
            'restricted_details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit entries are immutable.'));
    }

    public static function record(
        PurchaseRequest $request,
        AuditEvent $event,
        ?RequestStatus $from,
        RequestStatus $to,
        User $actor,
        ?string $note = null,
        ?array $restrictedDetails = null,
    ): self {
        $entry = new self;
        $entry->purchase_request_id = $request->id;
        $entry->event = $event;
        $entry->from_status = $from;
        $entry->to_status = $to;
        $entry->actor_id = $actor->id;
        $entry->actor_role = $actor->role;
        $entry->note = $note;
        $entry->restricted_details = $restrictedDetails;
        $entry->save();

        return $entry;
    }

    /** The only columns an Employee response may be built from (AC6.1, AC6.2). */
    public const EMPLOYEE_COLUMNS = ['id', 'purchase_request_id', 'event', 'from_status', 'to_status', 'actor_role', 'occurred_at', 'note'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
