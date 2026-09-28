<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/** A 422 whose code is more specific than VALIDATION_FAILED, e.g. SUBMISSION_INCOMPLETE. */
class CodedValidationException extends ValidationException
{
    public string $errorCode = 'VALIDATION_FAILED';

    public string $summary = 'The given data was invalid.';

    /** @param  array<string, string|array<int, string>>  $messages */
    public static function make(string $errorCode, string $summary, array $messages): self
    {
        $exception = static::withMessages($messages);
        $exception->errorCode = $errorCode;
        $exception->summary = $summary;

        return $exception;
    }
}
