<?php

namespace App\Exceptions;

use App\Models\PurchaseRequest;

/**
 * 409: the input is fine, but the request's current state forbids the action.
 * Retrying the same call will not help; the client should reload.
 */
class RequestStateConflict extends ApiException
{
    public static function notDraft(PurchaseRequest $request, string $message): self
    {
        return new self(
            409,
            'REQUEST_NOT_DRAFT',
            $request->status->isFinal() ? 'Request is final.' : $message,
            ['current_status' => $request->status->value],
        );
    }
}
