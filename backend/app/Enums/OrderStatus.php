<?php

namespace App\Enums;

/**
 * What is recorded about an order. RECORDED_IN_ERROR is a kept record of an order that was never placed; every
 * other status counts as the request's order (purchase_orders.current_for_request_id). No endpoint
 * writes CANCELLATION_REQUESTED, CANCELLATION_DECLINED, CLOSED or CANCELLED yet.
 */
enum OrderStatus: string
{
    case Issued = 'ISSUED';
    case CorrectionRequested = 'CORRECTION_REQUESTED';
    case CorrectionDeclined = 'CORRECTION_DECLINED';
    case CancellationRequested = 'CANCELLATION_REQUESTED';
    case CancellationDeclined = 'CANCELLATION_DECLINED';
    case Closed = 'CLOSED';
    case Cancelled = 'CANCELLED';
    case RecordedInError = 'RECORDED_IN_ERROR';
}
