<?php

namespace App\Enums;

/**
 * Business audit events (AC5.1, D9). The five workflow steps, plus the two Manager assignment
 * events (v2), which do not change the status and may repeat.
 */
enum AuditEvent: string
{
    case Created = 'CREATED';
    case Submitted = 'SUBMITTED';
    case Forwarded = 'FORWARDED';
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
}
