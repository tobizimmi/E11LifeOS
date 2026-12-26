<?php

namespace App\Support;

/**
 * Units of form fields ("Purchase price (€)"): shown inside the field (class e11-unit), so the label
 * stays short. Screen readers still hear the unit with the label.
 */
class Unit
{
    /** Last bracket of a label that names a unit. */
    private const PATTERN = '/\s*\((€|%|m²|km|kWh|kcal|g|kg|min|Min\.?)(?:\s?p\.\s?a\.)?(?:, optional)?\)$/u';

    /**
     * The label, escaped, with its unit for screen readers only.
     */
    public static function label(string $label): string
    {
        return (string) preg_replace(self::PATTERN, '<span class="sr-only">$0</span>', e($label));
    }

    /**
     * The unit of a label, null without one.
     */
    public static function of(string $label): ?string
    {
        return preg_match(self::PATTERN, $label, $match) === 1 ? $match[1] : null;
    }
}
