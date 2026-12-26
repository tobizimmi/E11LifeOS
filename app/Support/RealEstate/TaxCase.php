<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * What is special about a property for the tax: inherited or received as a gift (the figures of the one
 * before go on, § 11d EStDV), a remaining life set by an expert, and the sale (§ 23 EStG).
 */
class TaxCase
{
    public const BOUGHT = 'bought';

    public const KINDS = [self::BOUGHT, 'inherited', 'gifted'];

    private const DATES = ['predecessor_bought_on', 'contract_on', 'sold_on', 'sale_contract_on'];

    private const NUMBERS = ['predecessor_cost', 'predecessor_building', 'predecessor_written', 'report_years', 'sale_price', 'sale_costs'];

    /**
     * @param  array<string, mixed>  $values
     */
    private function __construct(private readonly RealEstate $realEstate, private readonly array $values) {}

    public static function of(RealEstate $realEstate): self
    {
        return new self($realEstate, $realEstate->tax_case ?? []);
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [self::BOUGHT => __('Bought'), 'inherited' => __('Received by inheritance'), 'gifted' => __('Received as a gift')];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:1000000000'];
        $free = 'exclude_if:'.$prefix.'kind,'.self::BOUGHT;

        return [
            $prefix.'kind' => ['required', Rule::in(self::KINDS)],
            $prefix.'contract_on' => ['nullable', 'date', 'after:1900-01-01'],
            $prefix.'predecessor_bought_on' => [$free, 'nullable', 'date', 'after:1900-01-01', 'before_or_equal:today'],
            $prefix.'predecessor_cost' => [$free, ...$money],
            $prefix.'predecessor_building' => [$free, 'required', 'numeric', 'min:1', 'max:1000000000'],
            $prefix.'predecessor_written' => [$free, 'nullable', 'numeric', 'min:0', 'lte:'.$prefix.'predecessor_building'],
            $prefix.'report_years' => ['nullable', 'integer', 'min:1', 'max:100'],
            $prefix.'sale_contract_on' => ['nullable', 'date', 'after:1900-01-01', 'before:2100-01-01'],
            $prefix.'sold_on' => ['nullable', 'date', 'after:1900-01-01', 'before:2100-01-01'],
            $prefix.'sale_price' => ['nullable', 'required_with:'.$prefix.'sold_on', 'numeric', 'min:0', 'max:1000000000'],
            $prefix.'sale_costs' => $money,
            $prefix.'own_use' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(string $prefix = ''): array
    {
        return [
            $prefix.'predecessor_building' => __('Value of the building'), $prefix.'predecessor_written' => __('Already depreciated'), $prefix.'predecessor_bought_on' => __('Bought by the one before on'),
            $prefix.'sale_price' => __('Sale price'), $prefix.'sold_on' => __('Handed over on'), $prefix.'report_years' => __('Remaining life'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with {@see rules()}
     */
    public static function save(RealEstate $realEstate, array $data): void
    {
        $values = ['kind' => $data['kind'], 'own_use' => (bool) ($data['own_use'] ?? false)];

        foreach (self::DATES as $key) {
            $values[$key] = ($data[$key] ?? null) ? Carbon::parse($data[$key])->toDateString() : null;
        }

        foreach (self::NUMBERS as $key) {
            $values[$key] = is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        }

        $realEstate->update(['tax_case' => $values]);
    }

    /**
     * All fields, empty ones as null.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_replace(['kind' => self::BOUGHT, 'own_use' => false], array_fill_keys([...self::DATES, ...self::NUMBERS], null), $this->values);
    }

    // ── Inherited or gifted ──────────────────────────────────────────────

    /**
     * Nothing was paid, so the figures of the one before count.
     */
    public function isFree(): bool
    {
        return ($this->values['kind'] ?? self::BOUGHT) !== self::BOUGHT && $this->number('predecessor_building') > 0;
    }

    public function building(): ?float
    {
        return $this->isFree() ? $this->number('predecessor_building') : null;
    }

    /**
     * Depreciated before the property changed hands.
     */
    public function written(): float
    {
        return $this->isFree() ? $this->number('predecessor_written') : 0.0;
    }

    /**
     * Price and closing costs of the last purchase, land included.
     */
    public function cost(): float
    {
        return $this->isFree() ? $this->number('predecessor_cost') : RealEstatePlan::purchase($this->realEstate)['total'];
    }

    /**
     * From when the three years of the 15 % limit run.
     */
    public function limitStart(): ?Carbon
    {
        return ($this->isFree() ? $this->date('predecessor_bought_on') : null) ?? $this->realEstate->purchase_date;
    }

    /**
     * From when the ten years until a sale without tax run: the day of the notary contract.
     */
    public function contractOn(): ?Carbon
    {
        return ($this->isFree() ? $this->date('predecessor_bought_on') : $this->date('contract_on')) ?? $this->realEstate->purchase_date;
    }

    public function reportYears(): ?int
    {
        return ((int) $this->number('report_years')) ?: null;
    }

    // ── Sold ─────────────────────────────────────────────────────────────

    public function soldOn(): ?Carbon
    {
        return $this->date('sold_on');
    }

    public function isSold(): bool
    {
        return $this->soldOn()?->lte(today()) ?? false;
    }

    /**
     * Last day the property belongs to the owner in a year; null when it is no longer theirs.
     */
    public function lastDayIn(int $year): ?Carbon
    {
        $end = Carbon::create($year, 12, 31);
        $sold = $this->soldOn()?->copy()->subDay();

        return match (true) {
            $sold === null || $sold->gt($end) => $end,
            $sold->year < $year => null,
            default => $sold,
        };
    }

    /**
     * Months of a year the property belongs to the owner, both ends count as full months.
     */
    public function monthsIn(int $year): int
    {
        $start = $this->realEstate->purchase_date;
        $end = $this->lastDayIn($year);

        if (! $start || $start->year > $year || $end === null || $end->lt($start)) {
            return 0;
        }

        return $end->month - ($start->year === $year ? $start->month : 1) + 1;
    }

    public function date(string $key): ?Carbon
    {
        return ($this->values[$key] ?? null) ? Carbon::parse($this->values[$key])->startOfDay() : null;
    }

    public function number(string $key): float
    {
        return (float) ($this->values[$key] ?? 0);
    }

    public function ownUse(): bool
    {
        return (bool) ($this->values['own_use'] ?? false);
    }
}
