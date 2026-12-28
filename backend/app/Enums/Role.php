<?php

namespace App\Enums;

/** One role per user (decision D7). */
enum Role: string
{
    case Employee = 'EMPLOYEE';
    case Procurement = 'PROCUREMENT';
    case Manager = 'MANAGER';
    case Finance = 'FINANCE';

    /**
     * Procurement and Managers ("staff") see every non-draft request (AC6.3). A list, not "anyone but an
     * Employee": Finance, or any role added later, must not see requests by default.
     */
    public function isStaff(): bool
    {
        return in_array($this, [self::Procurement, self::Manager], true);
    }
}
