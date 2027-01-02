<?php

namespace App\Exceptions;

use App\Models\PurchaseOrder;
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

    /**
     * Quotations may be changed only while the request is SUBMITTED. PENDING_APPROVAL is
     * QUOTATIONS_LOCKED; APPROVED/REJECTED is REQUEST_FINAL (API contract §4, §8.2).
     */
    public static function quotationsLocked(PurchaseRequest $request): self
    {
        if ($request->status->isFinal()) {
            return self::final($request);
        }

        return new self(
            409,
            'QUOTATIONS_LOCKED',
            'Quotations are locked because the request has been forwarded.',
            ['current_status' => $request->status->value],
        );
    }

    /** Forwarding is allowed only from SUBMITTED: PENDING_APPROVAL is ALREADY_FORWARDED, APPROVED/REJECTED REQUEST_FINAL. */
    public static function notForwardable(PurchaseRequest $request): self
    {
        if ($request->status->isFinal()) {
            return self::final($request);
        }

        return new self(
            409,
            'ALREADY_FORWARDED',
            'This request has already been forwarded.',
            ['current_status' => $request->status->value],
        );
    }

    /** The caller forwarded based on a set of quotations that has since changed (API contract §3.3). */
    public static function quotationsChanged(PurchaseRequest $request): self
    {
        return new self(
            409,
            'QUOTATIONS_CHANGED',
            'Quotations changed; review and retry.',
            ['current_status' => $request->status->value],
        );
    }

    /**
     * A decision is allowed only from PENDING_APPROVAL: APPROVED/REJECTED is ALREADY_DECIDED
     * (API contract §3.4, §8.2), SUBMITTED is NOT_PENDING_APPROVAL. Staff never see drafts (404).
     */
    public static function notDecidable(PurchaseRequest $request): self
    {
        if ($request->status->isFinal()) {
            return new self(
                409,
                'ALREADY_DECIDED',
                'This request has already been decided by another user. Reload to see the outcome.',
                ['current_status' => $request->status->value],
            );
        }

        return new self(
            409,
            'NOT_PENDING_APPROVAL',
            'This request is not awaiting approval.',
            ['current_status' => $request->status->value],
        );
    }

    /**
     * The Manager may be assigned or changed only while PENDING_APPROVAL: SUBMITTED is
     * NOT_PENDING_APPROVAL (the Manager is chosen when forwarding), APPROVED/REJECTED REQUEST_FINAL.
     */
    public static function notAssignable(PurchaseRequest $request): self
    {
        if ($request->status->isFinal()) {
            return self::final($request);
        }

        return new self(
            409,
            'NOT_PENDING_APPROVAL',
            'This request is not awaiting approval.',
            ['current_status' => $request->status->value],
        );
    }

    /** The caller changed the assignment based on a Manager who is no longer the current one. */
    public static function assignmentChanged(PurchaseRequest $request): self
    {
        return new self(
            409,
            'ASSIGNMENT_CHANGED',
            'The assigned Manager has changed; review and retry.',
            ['current_status' => $request->status->value],
        );
    }

    /**
     * The caller acted on an approval level that is no longer the current one: a decision made on a
     * stale screen (or sent twice), or a change of the level-1 Manager after level 1 has approved.
     */
    public static function approvalLevelChanged(PurchaseRequest $request): self
    {
        return new self(
            409,
            'APPROVAL_LEVEL_CHANGED',
            'This request has moved to another approval level; review it before continuing.',
            ['current_status' => $request->status->value, 'current_approval_level' => $request->current_approval_level],
        );
    }

    /** An order can be recorded only for an APPROVED request. REJECTED too, not REQUEST_FINAL: APPROVED is final as well. */
    public static function notApproved(PurchaseRequest $request): self
    {
        return new self(
            409,
            'REQUEST_NOT_APPROVED',
            'An order can be recorded only for an approved request.',
            ['current_status' => $request->status->value],
        );
    }

    /** Approved before orders were recorded here (approved_before_orders): it never gets one. */
    public static function orderNotTracked(PurchaseRequest $request): self
    {
        return new self(
            409,
            'ORDER_NOT_TRACKED',
            'This request was approved before orders were recorded in the system, so no order can be recorded for it.',
            ['current_status' => $request->status->value],
        );
    }

    /** A request has at most one order that counts, whatever that order's status. */
    public static function orderExists(PurchaseRequest $request, PurchaseOrder $order): self
    {
        return new self(
            409,
            'ORDER_EXISTS',
            'An order has already been recorded for this request.',
            ['current_status' => $request->status->value, 'order_status' => $order->status->value],
        );
    }

    /** No order that counts, whatever the request's status: none was recorded, or only ones confirmed as errors. */
    public static function notOrdered(PurchaseRequest $request): self
    {
        return new self(
            409,
            'NOT_ORDERED',
            'No order is recorded for this request.',
            ['current_status' => $request->status->value],
        );
    }

    public static function orderFinal(PurchaseRequest $request, PurchaseOrder $order): self
    {
        return new self(
            409,
            'ORDER_FINAL',
            'This order is already closed or cancelled.',
            ['current_status' => $request->status->value, 'order_status' => $order->status->value],
        );
    }

    /** The same kind of request, a correction or a cancellation, is already pending. The other kind would replace it. */
    public static function orderUnsettled(PurchaseRequest $request, PurchaseOrder $order): self
    {
        return new self(
            409,
            'ORDER_UNSETTLED',
            'A request about this order is not settled yet; review it before continuing.',
            ['current_status' => $request->status->value, 'order_status' => $order->status->value],
        );
    }

    /**
     * The caller acted on an order, a correction or cancellation request, or a list of records confirmed as errors that is no longer
     * the current one. $order is the one that counts, null when there is none.
     */
    public static function orderChanged(PurchaseRequest $request, ?PurchaseOrder $order = null): self
    {
        return new self(
            409,
            'ORDER_CHANGED',
            'The order records of this request have changed; review and retry.',
            ['current_status' => $request->status->value, ...($order === null ? [] : ['order_status' => $order->status->value])],
        );
    }

    public static function final(PurchaseRequest $request): self
    {
        return new self(409, 'REQUEST_FINAL', 'Request is final.', ['current_status' => $request->status->value]);
    }
}
