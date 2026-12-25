<?php

namespace App\Support\Tax;

use App\Models\TaxReturn;
use App\Models\User;
use App\Support\Finance\AmountInput;

/**
 * What the member enters into the tax return, for the web page and the mobile app.
 */
class TaxReturnInput
{
    public const STATES = ['BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen', 'HH' => 'Hamburg', 'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen', 'NW' => 'Nordrhein-Westfalen', 'RP' => 'Rheinland-Pfalz', 'SL' => 'Saarland', 'SN' => 'Sachsen', 'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen'];

    /** Personal entries the official forms need. */
    private const NEEDED = ['name', 'birth', 'tax_id', 'street', 'city', 'iban'];

    /** Only these figures may be below zero. */
    private const SIGNED = ['g.profit', 'pay.other_income'];

    /**
     * Last year's return is the interesting one until the running year is over.
     */
    public static function year(int $wanted): int
    {
        $current = (int) now()->year;

        return $wanted >= 2024 && $wanted <= $current ? $wanted : max(2024, $current - 1);
    }

    /**
     * The saved personal data, completed by empty entries and the name of the account.
     *
     * @return array<string, mixed>
     */
    public static function person(User $user, TaxReturn $return): array
    {
        [$first, $name] = str_contains($user->name, ' ') ? [str($user->name)->beforeLast(' ')->toString(), str($user->name)->afterLast(' ')->toString()] : [$user->name, ''];

        return ($return->person ?? []) + [
            'first' => $first, 'name' => $name, 'birth' => '', 'tax_id' => '', 'tax_number' => '', 'office' => '', 'job' => '', 'religion' => 'VD', 'state' => '',
            'street' => '', 'zip' => '', 'city' => '', 'phone' => '', 'iban' => '', 'workplace' => '', 'commute' => 'car', 'family_office' => '',
            'joint' => false, 'single_parent' => false, 'kap' => false, 'married' => '', 'classes' => '',
            'b_first' => '', 'b_name' => '', 'b_birth' => '', 'b_tax_id' => '', 'b_job' => '', 'b_religion' => 'VD', 'b_workplace' => '',
            'children' => [],
        ];
    }

    /**
     * How many personal entries the forms still miss.
     */
    public static function missing(TaxReturn $return): int
    {
        return count(array_filter(self::NEEDED, fn (string $key): bool => blank($return->personal($key))));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = 'person.'): array
    {
        $rules = [
            'first' => ['nullable', 'string', 'max:80'], 'name' => ['nullable', 'string', 'max:80'], 'birth' => ['nullable', 'date', 'before:today'],
            'tax_id' => ['nullable', 'regex:/^[\d ]{11,14}$/'], 'tax_number' => ['nullable', 'string', 'max:20'], 'office' => ['nullable', 'string', 'max:80'],
            'job' => ['nullable', 'string', 'max:80'], 'religion' => ['nullable', 'string', 'max:3'], 'state' => ['nullable', 'string', 'max:2'],
            'street' => ['nullable', 'string', 'max:120'], 'zip' => ['nullable', 'string', 'max:10'], 'city' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:30'], 'iban' => ['nullable', 'string', 'max:42'], 'workplace' => ['nullable', 'string', 'max:120'],
            'commute' => ['nullable', 'in:car,other'], 'family_office' => ['nullable', 'string', 'max:80'], 'joint' => ['boolean'], 'single_parent' => ['boolean'],
            'kap' => ['boolean'], 'married' => ['nullable', 'date'], 'classes' => ['nullable', 'in:,3/5,4/4'],
            'b_first' => ['nullable', 'string', 'max:80'], 'b_name' => ['nullable', 'string', 'max:80'], 'b_birth' => ['nullable', 'date', 'before:today'],
            'b_tax_id' => ['nullable', 'regex:/^[\d ]{11,14}$/'], 'b_job' => ['nullable', 'string', 'max:80'], 'b_religion' => ['nullable', 'string', 'max:3'], 'b_workplace' => ['nullable', 'string', 'max:120'],
            'children' => ['array', 'max:12'], 'children.*.first' => ['nullable', 'string', 'max:80'], 'children.*.name' => ['nullable', 'string', 'max:80'],
            'children.*.birth' => ['nullable', 'date', 'before_or_equal:today'], 'children.*.id' => ['nullable', 'regex:/^[\d ]{11,14}$/'],
        ];

        return array_combine(array_map(fn (string $key): string => $prefix.$key, array_keys($rules)), $rules);
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(string $prefix = 'person.'): array
    {
        return [
            $prefix.'tax_id' => __('Tax ID'), $prefix.'b_tax_id' => __('Tax ID'), $prefix.'birth' => __('Date of birth'), $prefix.'b_birth' => __('Date of birth'),
            $prefix.'children.*.id' => __('Tax ID'), $prefix.'children.*.birth' => __('Date of birth'),
        ];
    }

    /**
     * Saves the member's own figure for a field; empty takes the collected one again. False: no amount.
     */
    public static function setEntry(TaxReturn $return, string $key, string $value): bool
    {
        $entries = $return->entries ?? [];
        $value = trim(str_replace(['€', ' '], '', $value));

        if ($value === '') {
            unset($entries[$key]);
        } else {
            $negative = str_starts_with($value, '-');
            $number = AmountInput::normalise(ltrim($value, '-'));

            if (! is_numeric($number) || (float) $number > 100000000 || ($negative && ! in_array($key, self::SIGNED, true) && ! str_ends_with($key, '.utilities_settled'))) {
                return false;
            }

            $entries[$key] = round((float) $number * ($negative ? -1 : 1), 2);
        }

        $return->update(['entries' => $entries]);

        return true;
    }

    /**
     * The figures without those of one child. They belong to the position of the child: later ones move up.
     *
     * @param  array<string, float|string>  $entries
     * @return array<string, float|string>
     */
    public static function withoutChild(array $entries, int $index): array
    {
        $kept = [];

        foreach ($entries as $key => $value) {
            if (preg_match('/^kind\.(\d+)\.(.+)$/', $key, $match)) {
                $number = (int) $match[1];

                if ($number === $index + 1) {
                    continue;
                }

                $key = 'kind.'.($number > $index + 1 ? $number - 1 : $number).'.'.$match[2];
            }

            $kept[$key] = $value;
        }

        return $kept;
    }
}
