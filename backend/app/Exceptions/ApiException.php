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
}
