<?php

namespace App\Support\RealEstate;

/**
 * "What is it?" for an invoice: suggests the tax treatment and, for assets, the useful life
 * (official depreciation tables). The owner can always choose something else.
 */
class InvoiceKinds
{
    /** Net price up to which an item is deducted at once (§ 6 (2) EStG). */
    public const LOW_VALUE_NET = 800;

    /**
     * @return array<string, array{label: string, treatment: string, life: ?int, hint: string}>
     */
    public static function all(): array
    {
        $building = __('Part of the building, counts towards the 15 % limit.');
        $asset = __('An asset of its own with its own depreciation, not part of the 15 % limit.');
        $running = __('Deducted in the year it is paid, not part of the 15 % limit.');
        $kind = fn (string $label, string $treatment, string $hint, ?int $life = null): array => ['label' => $label, 'treatment' => $treatment, 'life' => $life, 'hint' => $hint];

        return [
            'renovation' => $kind(__('Bathroom, electrics, plumbing'), 'maintenance', $building),
            'heating' => $kind(__('Heating'), 'maintenance', $building.' '.__('This includes changing from oil to a heat pump.')),
            'windows' => $kind(__('Windows, doors, roof, façade'), 'maintenance', $building),
            'painting' => $kind(__('Painting and wallpapering'), 'maintenance', $building.' '.__('Cosmetic repairs count as well (Federal Fiscal Court, IX R 25/14).')),
            'floor' => $kind(__('Fitted floors and tiles'), 'maintenance', $building),
            'extension' => $kind(__('Extension, loft conversion, balcony'), 'extension', __('New space that was not there before: depreciated with the building, not part of the 15 % limit.')),
            'service' => $kind(__('Yearly servicing and inspection'), 'immediate', $running),
            'kitchen' => $kind(__('Fitted kitchen'), 'asset', $asset, 10),
            'appliance' => $kind(__('Stove, fridge, washing machine'), 'asset', $asset.' '.__('Up to 800 € net it is deducted at once.'), 10),
            'furniture' => $kind(__('Furniture'), 'asset', $asset.' '.__('Up to 800 € net it is deducted at once.'), 10),
            'outside' => $kind(__('Paving, fence, carport'), 'asset', $asset, 15),
            'financing' => $kind(__('Land charge, valuation for the bank'), 'financing', __('Costs of the loan, deducted in the year they are paid.')),
            'adviser' => $kind(__('Tax adviser, adverts, trips, account fees'), 'other', $running),
        ];
    }

    /**
     * An item up to 800 € net is deducted at once instead of over the years.
     *
     * @return array{treatment: string, life: ?int}
     */
    public static function suggest(string $kind, float $amount): array
    {
        $row = self::all()[$kind] ?? ['treatment' => 'auto', 'life' => null];
        $small = $row['treatment'] === 'asset' && $amount > 0 && self::isLowValue($amount) && in_array($kind, ['appliance', 'furniture'], true);

        return $small ? ['treatment' => 'low_value', 'life' => null] : ['treatment' => $row['treatment'], 'life' => $row['life']];
    }

    public static function isLowValue(float $gross): bool
    {
        return $gross / 1.19 <= self::LOW_VALUE_NET + 0.004;
    }
}
