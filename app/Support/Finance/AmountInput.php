<?php

namespace App\Support\Finance;

/**
 * Amounts as people type them: "1.234,50 €", "1.000" and "12,5 %" as well as "1234.50".
 */
class AmountInput
{
    /**
     * The number as the validator expects it ("1234.50"); anything else is returned as typed, so the rule can refuse it.
     *
     * @param  bool  $grouped  "1.000" means one thousand; false for rates, where "3.125" has three decimals
     */
    public static function normalise(string $value, bool $grouped = true): string
    {
        $value = str_replace([' ', "\u{00A0}", '€', '%'], '', trim($value));

        // With a decimal comma, or grouped in threes, dots separate the thousands.
        if (str_contains($value, ',') || ($grouped && preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $value))) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        }

        return $value;
    }

    /**
     * For an input field: decimal comma, no thousands separator, no trailing zeros.
     */
    public static function format(float $value, int $decimals = 2): string
    {
        return rtrim(rtrim(number_format($value, $decimals, ',', ''), '0'), ',');
    }
}
