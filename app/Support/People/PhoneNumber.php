<?php

namespace App\Support\People;

/**
 * Phone numbers as people write them, made comparable: "0171 / 123 45 67" and "+49 (0)171 1234567"
 * are the same line. A caller is recognised by the digits with the country code.
 */
class PhoneNumber
{
    /** Country code of numbers that are written without one. */
    private const HOME = '49';

    /**
     * Digits with the country code, "491711234567"; null when it is not a full number.
     */
    public static function digits(?string $number): ?string
    {
        $number = str_replace('(0)', '', trim((string) $number));
        // An extension after the number is not part of what a phone shows.
        $number = (string) preg_replace('/\s*(?:ext\.?|durchwahl|app\.?)\s*\d+$/i', '', $number);
        $international = str_starts_with($number, '+');
        $digits = (string) preg_replace('/\D/', '', $number);

        if (! $international) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } elseif (str_starts_with($digits, '0')) {
                $digits = self::HOME.substr($digits, 1);
            } else {
                // Without area code nobody can tell whose number it is.
                return null;
            }
        }

        return preg_match('/^[1-9]\d{6,14}$/', $digits) === 1 ? $digits : null;
    }

    public static function same(?string $one, ?string $other): bool
    {
        $digits = self::digits($one);

        return $digits !== null && $digits === self::digits($other);
    }
}
