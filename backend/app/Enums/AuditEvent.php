<?php

namespace App\Enums;

/**
 * Business audit events (AC5.1, D9). The five workflow steps, plus those that do not change the
 * status: the first approval of a two-level request (v2.2, at most once), the two Manager
 * assignment events (v2), which may repeat, and the ten order events (v2.6), of which
 * ORDER_CLOSED is not written yet.
 */
enum AuditEvent: string
{
    case Created = 'CREATED';
    case Submitted = 'SUBMITTED';
    case Forwarded = 'FORWARDED';
    // Level 1 of a two-level request approved: not final, the request now awaits level 2.
    case Level1Approved = 'LEVEL_1_APPROVED';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    // A legacy request (forwarded before assignment existed) gets its first Manager.
    case ManagerAssigned = 'MANAGER_ASSIGNED';
    // The current Manager is replaced by another one.
    case ManagerReassigned = 'MANAGER_REASSIGNED';
    // Procurement recorded an order as placed with the supplier.
    case OrderIssued = 'ORDER_ISSUED';
    // Procurement says it was never placed. Withdrawn: it was, and still stands. Declined: not settled.
    case OrderCorrectionRequested = 'ORDER_CORRECTION_REQUESTED';
    case OrderCorrectionWithdrawn = 'ORDER_CORRECTION_WITHDRAWN';
    case OrderCorrectionDeclined = 'ORDER_CORRECTION_DECLINED';
    // The Manager who gave the final approval confirmed that it was never placed.
    case OrderRecordedInError = 'ORDER_RECORDED_IN_ERROR';
    // Procurement says it was cancelled with the supplier. Withdrawn: it still stands. Declined: not settled.
    case OrderCancellationRequested = 'ORDER_CANCELLATION_REQUESTED';
    case OrderCancellationWithdrawn = 'ORDER_CANCELLATION_WITHDRAWN';
    case OrderCancellationDeclined = 'ORDER_CANCELLATION_DECLINED';
    // The Manager who gave the final approval confirmed that it was cancelled.
    case OrderCancelled = 'ORDER_CANCELLED';
    case OrderClosed = 'ORDER_CLOSED';

    /**
     * The only events an Employee may see. A list, not "all but some": an event that is not on it stays hidden,
     * also one added later. The two assignment events reach them as one generic entry (EmployeeHistoryEntry).
     */
    public const VISIBLE_TO_EMPLOYEE = [
        self::Created, self::Submitted, self::Forwarded, self::Level1Approved, self::Approved, self::Rejected,
        self::ManagerAssigned, self::ManagerReassigned,
        self::OrderIssued, self::OrderRecordedInError, self::OrderClosed, self::OrderCancelled,
    ];

    public function isAssignment(): bool
    {
        return $this === self::ManagerAssigned || $this === self::ManagerReassigned;
    }

    public function isOrder(): bool
    {
        return str_starts_with($this->value, 'ORDER_');
    }

    /** Decisions (the first approval included) and assignments belong to one approval level. */
    public function hasApprovalLevel(): bool
    {
        return $this->isAssignment() || in_array($this, [self::Level1Approved, self::Approved, self::Rejected], true);
    }
}
