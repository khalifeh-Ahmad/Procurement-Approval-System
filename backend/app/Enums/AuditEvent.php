<?php

namespace App\Enums;

/** The only five business audit events (AC5.1, D9). */
enum AuditEvent: string
{
    case Created = 'CREATED';
    case Submitted = 'SUBMITTED';
    case Forwarded = 'FORWARDED';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
}
