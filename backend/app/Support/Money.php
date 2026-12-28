<?php

namespace App\Support;

use LogicException;

/** Amounts are compared and subtracted as integer cents, never as floats and never across currencies. */
class Money
{
    /**
     * Money is a decimal string (API contract §1, "2950.00"); JSON numbers are refused so no
     * float ever carries an amount. At most 10 integer digits and 2 decimals, so it fits
     * DECIMAL(12,2); no signs, exponents or thousands separators. `numeric` makes `gt:0`
     * compare the value, not the string length.
     */
    public const INPUT_RULES = ['string', 'numeric', 'regex:/^\d{1,10}(\.\d{1,2})?$/', 'gt:0'];

    /** @return array<string, string> validation messages for INPUT_RULES on $field */
    public static function inputMessages(string $field, string $label): array
    {
        return [
            "$field.string" => "The $label must be a decimal string, for example \"2950.00\".",
            "$field.regex" => "The $label must be a positive decimal with at most 2 decimal places.",
            "$field.gt" => "The $label must be greater than zero.",
        ];
    }

    /** Validated input with two decimals: "50000" and "50000.0" become "50000.00". */
    public static function normalise(string $input): string
    {
        [$whole, $decimals] = [...explode('.', $input), ''];

        return $whole.'.'.str_pad($decimals, 2, '0');
    }

    /** "10000.00" -> 1000000. DECIMAL(12,2) amounts are far below the integer limit. */
    public static function cents(string $decimal): int
    {
        if (preg_match('/^\d+\.\d{2}$/D', $decimal) !== 1) {
            throw new LogicException("\"$decimal\" is not an amount with two decimals.");
        }

        return (int) str_replace('.', '', $decimal);
    }

    /** 1000000 -> "10000.00". For amounts that cannot be negative. */
    public static function fromCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
