<?php

namespace App\Support;

use LogicException;

/**
 * How many Manager approvals an amount needs (config procurement.approval_thresholds, a demo policy):
 * two at or above the threshold of its own currency, otherwise one. Amounts are compared as integer
 * cents, never as floats and never across currencies. ForwardRequest freezes the result on the
 * request, so a later config change does not affect a request already forwarded.
 *
 * A missing or malformed threshold throws (500): it must never quietly mean "one approval".
 */
class ApprovalPolicy
{
    /** The threshold as an exact decimal string, e.g. "10000.00". */
    public static function thresholdFor(string $currency): string
    {
        $threshold = config('procurement.approval_thresholds')[$currency] ?? null;

        if (! is_string($threshold) || Money::cents($threshold) === 0) {
            throw new LogicException("No valid approval threshold is configured for $currency.");
        }

        return $threshold;
    }

    /** @return 1|2 */
    public static function levelsFor(string $amount, string $currency): int
    {
        return Money::cents($amount) >= Money::cents(self::thresholdFor($currency)) ? 2 : 1;
    }
}
