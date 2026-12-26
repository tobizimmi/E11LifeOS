<?php

namespace App\Support\RealEstate;

/**
 * Typical expenses for a let property and how they count: for the invoice form and the overview of the tax page.
 */
class TaxCatalogue
{
    /** Depreciated on its own, not a treatment of the invoice. */
    public const ITEM = 'item';

    /**
     * @return array<string, array{label: string, hint: string}>
     */
    public static function groups(): array
    {
        return [
            'maintenance' => ['label' => __('Repairs and renewals'), 'hint' => __('Count in the year of payment. In the first three years they count towards the 15 % limit.')],
            'running' => ['label' => __('Work that comes back every year'), 'hint' => __('Counts at once and never towards the 15 % limit.')],
            'improvement' => ['label' => __('Clear upgrade of the building'), 'hint' => __('Depreciated with the building and counts towards the 15 % limit.')],
            'acquisition' => ['label' => __('Something that was not there before'), 'hint' => __('Depreciated with the building, but outside the 15 % limit.')],
            self::ITEM => ['label' => __('Things of their own'), 'hint' => __('Depreciated on their own; up to 800 € without VAT they count at once. Outside the 15 % limit.')],
            'none' => ['label' => __('Does not count for the letting'), 'hint' => ''],
        ];
    }

    /**
     * @return array<string, array{label: string, group: string, years: ?int, why: string}>
     */
    public static function all(): array
    {
        $row = fn (string $label, string $group, string $why = '', ?int $years = null): array => ['label' => $label, 'group' => $group, 'years' => $years, 'why' => $why];

        return [
            'painting' => $row(__('Painting, wallpaper'), 'maintenance', __('Also counts towards the 15 % limit.')),
            'bathroom' => $row(__('Bathroom, plumbing, tiles'), 'maintenance', __('As long as the standard stays about the same.')),
            'heating' => $row(__('New heating, radiators'), 'maintenance', __('Also when a heat pump replaces an old boiler.')),
            'windows' => $row(__('Windows, doors'), 'maintenance'),
            'electrics' => $row(__('Electrics, pipes'), 'maintenance'),
            'floors' => $row(__('Floors that are laid firmly'), 'maintenance'),
            'roof' => $row(__('Roof, facade, insulation'), 'maintenance'),
            'servicing' => $row(__('Heating service, chimney sweep'), 'running'),
            'cleaning' => $row(__('Gutters, smoke detectors, garden care'), 'running'),
            'upgrade' => $row(__('Heating, bathroom, electrics and windows upgraded together'), 'improvement', __('When at least three of these four become clearly better than before.')),
            'extension' => $row(__('Extension, converted attic'), 'acquisition', __('New living space.')),
            'balcony' => $row(__('New balcony, conservatory'), 'acquisition', __('Repairing an existing one is maintenance.')),
            'first_time' => $row(__('First awning, stove or alarm system'), 'acquisition', __('Replacing an existing one is maintenance.')),
            'kitchen' => $row(__('Fitted kitchen'), self::ITEM, __('Cupboards, sink and appliances together.'), 10),
            'appliance' => $row(__('Single appliance, washing machine'), self::ITEM, '', 10),
            'furniture' => $row(__('Furniture'), self::ITEM, __('Built-in cupboards that form a wall belong to the building.'), 13),
            'garden' => $row(__('Garden laid out for the first time'), self::ITEM, __('Renewing an existing garden is maintenance.'), 10),
            'computer' => $row(__('Computer, software for the administration'), self::ITEM, __('Only the part used for the letting.'), 1),
            'solar' => $row(__('Solar power system'), 'none', __('Not part of the letting; small systems are usually free of income tax.')),
            'land' => $row(__('Plot, repayment, private expenses'), 'none'),
        ];
    }

    /**
     * @return array<string, list<array{key: string, label: string, group: string, years: ?int, why: string}>>
     */
    public static function grouped(): array
    {
        $grouped = array_fill_keys(array_keys(self::groups()), []);

        foreach (self::all() as $key => $row) {
            $grouped[$row['group']][] = ['key' => $key] + $row;
        }

        return $grouped;
    }
}
