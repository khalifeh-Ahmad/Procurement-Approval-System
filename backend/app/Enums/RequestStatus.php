<?php

namespace App\Enums;

/** The five workflow states. There are no backward transitions. */
enum RequestStatus: string
{
    case Draft = 'DRAFT';
    case Submitted = 'SUBMITTED';
    case PendingApproval = 'PENDING_APPROVAL';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';

    public function isFinal(): bool
    {
        return $this === self::Approved || $this === self::Rejected;
    }
}
