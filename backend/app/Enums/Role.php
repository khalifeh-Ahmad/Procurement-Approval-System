<?php

namespace App\Enums;

/** One role per user (decision D7). */
enum Role: string
{
    case Employee = 'EMPLOYEE';
    case Procurement = 'PROCUREMENT';
    case Manager = 'MANAGER';

    /** Procurement and Managers ("staff") see every non-draft request (AC6.3). */
    public function isStaff(): bool
    {
        return $this !== self::Employee;
    }
}
