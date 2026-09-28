<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every API error in one envelope (API contract §4):
 *   { "code", "message", "errors"? (422 only), "details"? (409 only) }
 *
 * Laravel converts exceptions before this runs: ModelNotFound -> 404,
 * AuthorizationException -> 403, TokenMismatch -> 419 (kept as Laravel's standard status).
 */
class ApiErrorRenderer
{
    private const HTTP_CODES = [
        400 => ['BAD_REQUEST', 'Bad request.'],
        403 => ['FORBIDDEN_ROLE', 'Your role cannot perform this action.'],
        404 => ['NOT_FOUND', 'Not found.'],
        405 => ['METHOD_NOT_ALLOWED', 'Method not allowed.'],
        419 => ['CSRF_TOKEN_MISMATCH', 'CSRF token mismatch. Fetch /sanctum/csrf-cookie and retry.'],
        429 => ['TOO_MANY_ATTEMPTS', 'Too many attempts. Please wait and try again.'],
    ];

    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*', 'sanctum/*') && ! $request->expectsJson()) {
            return null;
        }

        return match (true) {
            $e instanceof ApiException => $this->json($e->status, $e->errorCode, $e->getMessage(), details: $e->details),
            $e instanceof AuthenticationException => $this->json(401, 'UNAUTHENTICATED', 'Unauthenticated.'),
            $e instanceof ValidationException => $this->json(
                422,
                $e instanceof CodedValidationException ? $e->errorCode : 'VALIDATION_FAILED',
                $e instanceof CodedValidationException ? $e->summary : 'The given data was invalid.',
                errors: $e->errors(),
            ),
            $e instanceof HttpExceptionInterface && isset(self::HTTP_CODES[$e->getStatusCode()]) => $this->json(
                $e->getStatusCode(),
                self::HTTP_CODES[$e->getStatusCode()][0],
                // Fixed messages: never echo framework text such as "No query results for model [...]".
                self::HTTP_CODES[$e->getStatusCode()][1],
                headers: $e->getHeaders(),
            ),
            default => null, // 500s keep Laravel's default rendering (debug detail only when APP_DEBUG).
        };
    }

    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    private function json(int $status, string $code, string $message, array $errors = [], array $details = [], array $headers = []): JsonResponse
    {
        $body = ['code' => $code, 'message' => $message];

        if ($status === 422) {
            $body['errors'] = $errors;
        }

        if ($status === 409) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $status, $headers);
    }
}
