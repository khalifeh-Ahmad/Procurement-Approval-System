<?php

namespace App\Exceptions;

use RuntimeException;

/** An expected, client-facing failure with a stable machine-readable code. */
class ApiException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function forbiddenRole(): self
    {
        return new self(403, 'FORBIDDEN_ROLE', 'Your role cannot perform this action.');
    }

    /**
     * A Manager may see every non-draft request but decide only those whose current approval level is
     * theirs. Unlike FORBIDDEN_ROLE, this is decided under the request row lock, after the state checks.
     */
    public static function notAssignedManager(): self
    {
        return new self(403, 'NOT_ASSIGNED_MANAGER', 'Only the Manager assigned to this request can decide it.');
    }

    /** The same code for a correction or cancellation of an order, also decided under the lock. Its own message: a level-1 Manager is assigned too. */
    public static function notFinalApprover(): self
    {
        return new self(403, 'NOT_ASSIGNED_MANAGER', 'Only the Manager who gave the final approval can confirm or decline this.');
    }
}
