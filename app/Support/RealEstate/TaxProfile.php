<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The special cases of a property for the tax: notary contract, inheritance or gift, new building,
 * monument, furniture bought with it and the sale. Stored in real_estates.tax_profile; the day the
 * property was handed over to a buyer has its own column.
 */
class TaxProfile
{
    public const PURCHASE = 'purchase';

    public const INHERITANCE = 'inheritance';

    public const GIFT = 'gift';

    public const MONUMENT = 'monument';

    public const REDEVELOPMENT = 'redevelopment';

    private const DATES = ['contract_on', 'previous_bought_on', 'completed_on', 'sale_contract_on'];

    private const AMOUNTS = ['depreciation_rate', 'previous_base', 'special_area', 'monument_amount', 'inventory_amount', 'sale_price', 'sale_costs'];

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(private readonly array $data) {}

    public static function for(RealEstate $realEstate): self
    {
        return new self($realEstate->tax_profile ?? []);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $date = ['nullable', 'date', 'after:1900-01-01', 'before:2100-01-01'];
        $amount = ['nullable', 'numeric', 'min:0', 'max:100000000'];

        return [
            $prefix.'acquired_by' => ['nullable', Rule::in([self::PURCHASE, self::INHERITANCE, self::GIFT])],
            $prefix.'contract_on' => $date,
            $prefix.'depreciation_rate' => ['nullable', 'numeric', 'min:0.5', 'max:20'],
            $prefix.'previous_bought_on' => $date,
            $prefix.'previous_base' => $amount,
            $prefix.'completed_on' => $date,
            $prefix.'degressive' => ['nullable', 'boolean'],
            $prefix.'special_7b' => ['nullable', 'boolean'],
            $prefix.'special_area' => ['nullable', 'required_if_accepted:'.$prefix.'special_7b', 'numeric', 'min:1', 'max:100000'],
            $prefix.'monument' => ['nullable', Rule::in([self::MONUMENT, self::REDEVELOPMENT])],
            $prefix.'monument_year' => ['nullable', 'required_with:'.$prefix.'monument', 'integer', 'min:1990', 'max:2100'],
            $prefix.'monument_amount' => ['nullable', 'required_with:'.$prefix.'monument', 'numeric', 'min:0', 'max:100000000'],
            $prefix.'inventory_amount' => $amount,
            $prefix.'inventory_life' => ['nullable', 'integer', 'min:1', 'max:50'],
            $prefix.'reference' => ['nullable', 'string', 'max:50'],
            $prefix.'sold_on' => $date,
            $prefix.'sale_contract_on' => ['nullable', 'required_with:'.$prefix.'sold_on', ...array_slice($date, 1)],
            $prefix.'sale_price' => ['nullable', 'required_with:'.$prefix.'sold_on', ...array_slice($amount, 1)],
            $prefix.'sale_costs' => $amount,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributeNames(string $prefix = ''): array
    {
        $labels = [
            'contract_on' => __('Notary contract of the purchase'), 'depreciation_rate' => __('Depreciation rate (%)'), 'previous_bought_on' => __('Bought by the previous owner on'),
            'previous_base' => __('Depreciation base of the previous owner'), 'completed_on' => __('Completed on'), 'special_area' => __('Living area of the new building'),
            'monument' => __('Kind of protection'), 'monument_year' => __('Year the work was finished'), 'monument_amount' => __('Certified amount'), 'inventory_amount' => __('Furniture and kitchen in the purchase price'),
            'inventory_life' => __('Useful life (years)'), 'reference' => __('Reference of the property tax notice'), 'sold_on' => __('Handed over to the buyer on'),
            'sale_contract_on' => __('Notary contract of the sale'), 'sale_price' => __('Sale price'), 'sale_costs' => __('Costs of the sale'),
        ];

        return array_combine(array_map(fn (string $key) => $prefix.$key, array_keys($labels)), array_values($labels));
    }

    /**
     * @param  array<string, mixed>  $data  validated; what is left out stays as it is
     */
    public static function save(RealEstate $realEstate, array $data): void
    {
        $data = array_map(fn (mixed $value) => $value === '' ? null : $value, $data);

        if (array_key_exists('sold_on', $data)) {
            $realEstate->sold_on = $data['sold_on'];
            unset($data['sold_on']);
        }

        $profile = array_merge($realEstate->tax_profile ?? [], array_intersect_key($data, self::rules()));
        // Without protection or special depreciation their figures mean nothing.
        $drop = array_filter([
            'monument_year' => empty($profile['monument']), 'monument_amount' => empty($profile['monument']), 'special_area' => empty($profile['special_7b']),
            'previous_bought_on' => ($profile['acquired_by'] ?? null) === null || $profile['acquired_by'] === self::PURCHASE,
            'previous_base' => ($profile['acquired_by'] ?? null) === null || $profile['acquired_by'] === self::PURCHASE,
        ]);
        $realEstate->tax_profile = array_filter(array_diff_key($profile, $drop), fn (mixed $value) => $value !== null && $value !== false) ?: null;
        $realEstate->save();
    }

    /**
     * Everything for a form or the app, empty fields as null.
     *
     * @return array<string, mixed>
     */
    public static function toArray(RealEstate $realEstate): array
    {
        $profile = self::for($realEstate);
        $values = [];

        foreach (array_keys(self::rules()) as $key) {
            $values[$key] = match (true) {
                $key === 'sold_on' => $realEstate->sold_on?->toDateString(),
                in_array($key, self::DATES, true) => $profile->date($key)?->toDateString(),
                in_array($key, self::AMOUNTS, true) => isset($profile->data[$key]) ? $profile->amount($key) : null,
                in_array($key, ['degressive', 'special_7b'], true) => $profile->is($key),
                in_array($key, ['monument_year', 'inventory_life'], true) => $profile->number($key),
                default => $profile->text($key),
            };
        }

        $values['acquired_by'] ??= self::PURCHASE;

        return $values;
    }

    public function date(string $key): ?Carbon
    {
        return isset($this->data[$key]) ? Carbon::parse((string) $this->data[$key])->startOfDay() : null;
    }

    public function amount(string $key): float
    {
        return (float) ($this->data[$key] ?? 0);
    }

    public function number(string $key): ?int
    {
        return isset($this->data[$key]) ? (int) $this->data[$key] : null;
    }

    public function text(string $key): ?string
    {
        return isset($this->data[$key]) ? (string) $this->data[$key] : null;
    }

    public function is(string $key): bool
    {
        return (bool) ($this->data[$key] ?? false);
    }

    /**
     * Inherited or received as a gift: the previous owner's figures go on.
     */
    public function isTakenOver(): bool
    {
        return in_array($this->text('acquired_by'), [self::INHERITANCE, self::GIFT], true);
    }
}
