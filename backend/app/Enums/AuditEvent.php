<?php

namespace App\Enums;

/**
 * Business audit events (AC5.1, D9). The five workflow steps, plus three that do not change the
 * status: the first approval of a two-level request (v2.2, at most once) and the two Manager
 * assignment events (v2), which may repeat.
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

    public function isAssignment(): bool
    {
        return $this === self::ManagerAssigned || $this === self::ManagerReassigned;
    }

    /** Decisions (the first approval included) and assignments belong to one approval level. */
    public function hasApprovalLevel(): bool
    {
        return $this->isAssignment() || in_array($this, [self::Level1Approved, self::Approved, self::Rejected], true);
    }
}
