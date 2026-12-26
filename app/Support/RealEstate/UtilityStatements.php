<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateMeter;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUtilityStatement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The yearly utility statement (Nebenkostenabrechnung): every cost by its key, consumption from the
 * meters, the landlord's part of the CO₂ costs and the labour costs for the tenants' tax return.
 */
class UtilityStatements
{
    // ── Form ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'period_start' => ['required', 'date'],
            $prefix.'period_end' => ['required', 'date', 'after:'.$prefix.'period_start'],
            $prefix.'total_area' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            $prefix.'total_units' => ['nullable', 'integer', 'min:1', 'max:1000'],
            $prefix.'notes' => ['nullable', 'string', 'max:5000'],
            $prefix.'costs' => ['present', 'array', 'max:40'],
            $prefix.'costs.*.type' => ['required', Rule::in(array_keys(RealEstateUtilityStatement::costTypes()))],
            $prefix.'costs.*.label' => ['required', 'string', 'max:255'],
            $prefix.'costs.*.amount' => ['required', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'costs.*.key' => ['required', Rule::in(RealEstateUtilityStatement::KEYS)],
            $prefix.'costs.*.meter' => ['nullable', Rule::in(RealEstateMeter::KINDS)],
            $prefix.'costs.*.consumption_share' => ['nullable', 'integer', 'min:1', 'max:100'],
            $prefix.'costs.*.labor' => ['nullable', 'numeric', 'min:0', 'lte:'.$prefix.'costs.*.amount'],
            $prefix.'costs.*.labor_kind' => ['nullable', Rule::in(RealEstateUtilityStatement::LABOR_KINDS)],
            $prefix.'co2' => ['nullable', 'array'],
            $prefix.'co2.none' => ['boolean'],
            $prefix.'co2.costs' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'co2.emissions' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            $prefix.'co2.residential' => ['boolean'],
            $prefix.'co2.restriction' => ['nullable', Rule::in(Co2Split::RESTRICTIONS)],
        ];
    }

    /**
     * Saves the statement of a year. Older app versions do not know the CO₂ costs, meters and labour
     * costs: what they leave out stays as it is.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(RealEstate $realEstate, int $year, array $data): RealEstateUtilityStatement
    {
        $statement = RealEstateUtilityStatement::firstOrNew(['real_estate_id' => $realEstate->id, 'year' => $year]);
        $known = collect($statement->costs ?? []);
        $costs = array_map(function (array $cost) use ($known): array {
            $label = trim($cost['label']);
            $old = $known->first(fn (array $row) => ($row['type'] ?? '') === $cost['type'] && ($row['label'] ?? '') === $label) ?? [];
            $defaults = RealEstateUtilityStatement::rowDefaults($cost['type']);
            $labor = array_key_exists('labor', $cost) ? $cost['labor'] : min((float) ($old['labor'] ?? 0), (float) $cost['amount']);

            return [
                'type' => $cost['type'], 'label' => $label, 'amount' => round((float) $cost['amount'], 2), 'key' => $cost['key'],
                'meter' => ($cost['meter'] ?? '') ?: ($old['meter'] ?? $defaults['meter']),
                'consumption_share' => (int) (($cost['consumption_share'] ?? '') ?: ($old['consumption_share'] ?? $defaults['consumption_share'])),
                'labor' => round((float) $labor, 2) ?: null,
                'labor_kind' => (array_key_exists('labor_kind', $cost) ? $cost['labor_kind'] : ($old['labor_kind'] ?? '')) ?: ($defaults['labor_kind'] ?: 'craftsman'),
            ];
        }, array_values($data['costs']));

        $statement->fill([
            'period_start' => $data['period_start'], 'period_end' => $data['period_end'],
            'total_area' => ($data['total_area'] ?? null) ?: null, 'total_units' => ($data['total_units'] ?? null) ?: null,
            'notes' => ($data['notes'] ?? null) ?: null, 'costs' => $costs,
        ]);

        if (array_key_exists('co2', $data)) {
            $statement->co2 = $data['co2'] === null ? null : [
                'none' => (bool) ($data['co2']['none'] ?? false),
                'costs' => round((float) ($data['co2']['costs'] ?? 0), 2),
                'emissions' => round((float) ($data['co2']['emissions'] ?? 0), 1),
                'residential' => (bool) ($data['co2']['residential'] ?? true),
                'restriction' => ($data['co2']['restriction'] ?? null) ?: 'none',
            ];
        }

        $statement->save();

        // Corrected after it was sent: from now on the new numbers count.
        if ($statement->sent_on !== null) {
            self::freeze($statement);
        }

        return $statement;
    }

    public static function toggleSent(RealEstateUtilityStatement $statement): void
    {
        if ($statement->sent_on !== null) {
            $statement->update(['sent_on' => null, 'sent_result' => null]);

            return;
        }

        self::freeze($statement);
        $statement->update(['sent_on' => today()]);
    }

    private static function freeze(RealEstateUtilityStatement $statement): void
    {
        $statement->sent_result = null;
        $result = self::calculate($statement);
        $result['tenants'] = array_map(fn (array $row) => ['tenant' => $row['tenant']->id] + $row, $result['tenants']);
        $statement->update(['sent_result' => $result]);
    }

    /**
     * The rows a new statement starts with: the running costs the tenants pay, otherwise the usual types.
     *
     * @return list<array{type: string, label: string, amount: float, key: string, meter: string, consumption_share: int, labor: ?float, labor_kind: string}>
     */
    public static function startRows(RealEstate $realEstate, int $year): array
    {
        $rows = self::fromRunningCosts($realEstate, Carbon::create($year, 1, 1), Carbon::create($year, 12, 31));

        return $rows !== [] ? $rows : array_map(fn (string $type) => self::row($type), ['property_tax', 'water', 'street_cleaning', 'insurance']);
    }

    /**
     * @return array{type: string, label: string, amount: float, key: string, meter: string, consumption_share: int, labor: ?float, labor_kind: string}
     */
    public static function row(string $type, ?string $label = null, float $amount = 0): array
    {
        $kind = RealEstateUtilityStatement::costTypes()[$type];

        return ['type' => $type, 'label' => $label ?? $kind['label'], 'amount' => $amount, 'key' => $kind['key'], 'labor' => null] + RealEstateUtilityStatement::rowDefaults($type);
    }

    /**
     * What was paid in the period for costs the tenants bear.
     *
     * @return list<array{type: string, label: string, amount: float, key: string, meter: string, consumption_share: int, labor: ?float, labor_kind: string}>
     */
    public static function fromRunningCosts(RealEstate $realEstate, Carbon $start, Carbon $end): array
    {
        $rows = [];
        $types = RealEstateUtilityStatement::costTypes();

        foreach ($realEstate->costs()->where('recoverable', true)->get() as $cost) {
            $amount = $cost->amount * collect(RunningCosts::dueMonths($realEstate, $cost, $start, $end))->filter(fn (Carbon $month) => $cost->isRecoverableOn($month->copy()->endOfMonth()))->count();

            if ($amount > 0 && isset($types[$cost->type])) {
                $rows[] = self::row($cost->type, $cost->label, round($amount, 2));
            }
        }

        return $rows;
    }

    /**
     * Puts the running costs into the rows of a form: empty or equally named rows get the amount.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $taken
     * @return list<array<string, mixed>>
     */
    public static function merge(array $rows, array $taken): array
    {
        foreach ($taken as $row) {
            $index = collect($rows)->search(fn (array $existing) => $existing['type'] === $row['type'] && (mb_strtolower(trim((string) $existing['label'])) === mb_strtolower($row['label']) || in_array($existing['amount'], ['', null, 0, 0.0], true)));

            if ($index === false) {
                $rows[] = $row;
            } else {
                $rows[$index]['amount'] = $row['amount'];
                $rows[$index]['label'] = $row['label'];
            }
        }

        return $rows;
    }

    // ── What may be passed on ────────────────────────────────────────────

    /**
     * Notes on costs the tenants must not or only partly pay (BetrKV).
     *
     * @param  list<array<string, mixed>>  $costs
     * @return list<string>
     */
    public static function hints(array $costs, Carbon $start): array
    {
        $hints = [];

        foreach ($costs as $cost) {
            if ((float) ($cost['amount'] ?? 0) <= 0) {
                continue;
            }

            $label = (string) ($cost['label'] ?? '');
            $name = ['cost' => $label];

            if (($cost['type'] ?? '') === 'cable' || preg_match('/kabel(tv|fernseh|anschluss|gebühr)/iu', $label)) {
                $hints[] = $start->gte('2024-07-01')
                    ? __(':cost: Fees for cable TV can no longer be passed on since 1 July 2024, only the power and upkeep of an antenna.', $name)
                    : __(':cost: Fees for cable TV can only be passed on until 30 June 2024.', $name);
            } elseif (preg_match('/verwalt|kontoführ|bankgeb|porto|rechtsschutz|mietausfall|steuerberat/iu', $label)) {
                $hints[] = __(':cost: This is administration, you bear it yourself (§ 1 BetrKV).', $name);
            } elseif (preg_match('/reparatur|instandhalt|instandsetz|rücklage|erneuer|sanier|austausch/iu', $label)) {
                $hints[] = __(':cost: Repairs and reserves are yours, only regular care and checks can be passed on (§ 1 BetrKV).', $name);
            } elseif (($cost['type'] ?? '') === 'caretaker' || ($cost['type'] ?? '') === 'elevator') {
                $hints[] = __(':cost: Take out the part for repairs and administration first.', $name);
            } elseif (($cost['type'] ?? '') === 'other') {
                $hints[] = __(':cost: “Other operating costs” have to be named in the lease one by one.', $name);
            }
        }

        return array_values(array_unique($hints));
    }

    /**
     * The five steps to a finished statement with what is done so far.
     *
     * @return list<array{key: string, title: string, text: string, done: bool, current: bool}>
     */
    public static function steps(?RealEstateUtilityStatement $statement): array
    {
        $costs = collect($statement->costs ?? [])->filter(fn (array $cost): bool => (float) ($cost['amount'] ?? 0) > 0);
        $heated = $costs->contains('type', 'heating');
        $step = fn (string $key, string $title, string $text, bool $done): array => ['key' => $key, 'title' => $title, 'text' => $text, 'done' => $done];

        $steps = [
            $step('period', __('Period and area'), __('At most twelve months, usually the calendar year.'), $statement !== null),
            $step('costs', __('Costs'), __('Take over the running costs and add the bills of the year.'), $costs->isNotEmpty()),
            $step('heating', __('Heating and CO₂'), __('CO₂ costs and emissions are on the bill of the supplier.'), $costs->isNotEmpty() && (! $heated || $statement->co2 !== null)),
            $step('check', __('Check the result'), __('Compare with last year. What stays with you is vacancy.'), $statement?->sent_on !== null || ($costs->isNotEmpty() && self::calculate($statement)['warnings'] === [])),
            $step('send', __('Send it'), __('It has to arrive within twelve months after the period.'), $statement?->sent_on !== null),
        ];
        $current = array_search(false, array_column($steps, 'done'), true);

        return array_map(fn (array $row, int $index): array => $row + ['current' => $index === $current], $steps, array_keys($steps));
    }

    // ── Calculation ──────────────────────────────────────────────────────

    /**
     * The statement per tenant: the share of every cost by its key, the advance payments of the period
     * and the balance (positive = the tenant pays extra, negative = refund).
     *
     * @return array{period_days: int, total: float, landlord: float, co2: ?array<string, mixed>, warnings: list<string>, tenants: list<array{tenant: RealEstateTenant, days: int, lines: list<array<string, mixed>>, costs: float, advances: float, balance: float, labor: array{service: float, craftsman: float}, labor_lines: list<array{label: string, kind: string, total: float, amount: float}>, co2: ?float, suggested_advance: ?float}>}
     */
    public static function calculate(RealEstateUtilityStatement $statement, ?Collection $tenants = null): array
    {
        $tenants ??= $statement->realEstate->tenants()->get();

        if ($statement->sent_on !== null && is_array($statement->sent_result)) {
            $byId = $tenants->keyBy('id');
            $rows = array_filter($statement->sent_result['tenants'], fn (array $row) => $byId->has($row['tenant']));

            // Stored as JSON, whole amounts come back without decimals.
            $rows = array_map(fn (array $row) => ['tenant' => $byId[$row['tenant']], 'costs' => (float) $row['costs'], 'advances' => (float) $row['advances'], 'balance' => (float) $row['balance']] + $row, $rows);

            return ['tenants' => array_values($rows), 'total' => (float) $statement->sent_result['total'], 'landlord' => (float) $statement->sent_result['landlord']] + $statement->sent_result;
        }

        $start = $statement->period_start;
        $end = $statement->period_end;
        $periodDays = (int) $start->diffInDays($end) + 1;
        $tenants = $tenants->filter(fn (RealEstateTenant $tenant) => $tenant->daysIn($start, $end) > 0)->values();
        // Empty flats count too. Statements sent before results were kept stay without them.
        $units = $statement->sent_on === null ? $statement->realEstate->units()->where('kind', '!=', RealEstateUnit::PARKING)->get() : new Collection;
        $unitArea = $units->isNotEmpty() && $units->every(fn (RealEstateUnit $unit) => (float) $unit->area > 0) ? (float) $units->sum('area') : 0;
        $totalArea = (float) ($statement->total_area ?: $statement->realEstate->living_area ?: $unitArea ?: $tenants->sum('area'));
        $totalUnits = max(1, (int) ($statement->total_units ?: $units->count() ?: $tenants->pluck('unit')->filter()->unique()->count() ?: 1));
        $personDays = (float) $tenants->sum(fn (RealEstateTenant $tenant) => $tenant->persons * $tenant->daysIn($start, $end));
        $costs = collect($statement->costs ?? [])->map(function (array $cost): array {
            $type = (string) ($cost['type'] ?? 'other');
            $defaults = RealEstateUtilityStatement::rowDefaults($type);

            return [
                'type' => $type, 'label' => (string) ($cost['label'] ?? ''), 'total' => round((float) ($cost['amount'] ?? 0), 2),
                'key' => in_array($cost['key'] ?? '', RealEstateUtilityStatement::KEYS, true) ? $cost['key'] : 'area',
                'meter' => $cost['meter'] ?? $defaults['meter'], 'percent' => (int) ($cost['consumption_share'] ?? $defaults['consumption_share']),
                'labor' => (float) ($cost['labor'] ?? 0), 'labor_kind' => ($cost['labor_kind'] ?? '') === 'service' ? 'service' : 'craftsman',
            ];
        });

        // The meters are only needed for costs by consumption. Without readings the area decides.
        $warnings = [];
        $use = [];
        $byMeter = $costs->filter(fn (array $cost) => $cost['key'] === 'consumption' && $cost['total'] > 0);

        if ($byMeter->isNotEmpty()) {
            $meters = $statement->realEstate->meters()->with('readings')->get();

            foreach ($byMeter->pluck('meter')->unique() as $kind) {
                $use[$kind] = self::consumption($meters, $kind, $units, $tenants, $start, $end);
                $labels = $byMeter->where('meter', $kind)->pluck('label')->implode(', ');

                if ($use[$kind]['missing'] !== []) {
                    $warnings[] = __(':costs: split by living area, because readings are missing (:where).', ['costs' => $labels, 'where' => implode(', ', $use[$kind]['missing'])]);
                } elseif ($use[$kind]['estimated'] !== []) {
                    $warnings[] = __(':costs: no reading near the change of tenant. The use was split by days (:where).', ['costs' => $labels, 'where' => implode(', ', $use[$kind]['estimated'])]);
                }
            }
        }

        $heating = $costs->where('type', 'heating')->where('total', '>', 0);
        $co2 = null;

        if ($heating->isNotEmpty() && ! ($statement->co2['none'] ?? false)) {
            $co2 = is_array($statement->co2) ? Co2Split::calculate($statement->co2, $totalArea, $periodDays) : null;

            if ($co2 === null) {
                $warnings[] = __('The CO₂ costs of the heating are missing. Without them tenants may cut the heating costs by 3 % (§ 7 CO2KostAufG).');
            }
        }

        if ($heating->contains(fn (array $cost) => $cost['key'] !== 'consumption' || ($use[$cost['meter']]['missing'] ?? []) !== []) && $units->count() > 2) {
            $warnings[] = __('Heating is usually billed by consumption, at least half of it. Otherwise tenants may cut their part by 15 % (§ 12 HeizkostenV).');
        }

        $rows = [];

        foreach ($tenants as $tenant) {
            $days = $tenant->daysIn($start, $end);
            $time = $days / $periodDays;
            $area = (float) ($tenant->area ?: ($totalArea / $totalUnits));
            $shares = [
                'area' => $totalArea > 0 ? $area / $totalArea * $time : 0,
                'persons' => $personDays > 0 ? $tenant->persons * $days / $personDays : 0,
                'units' => $time / $totalUnits,
            ];
            $labor = ['service' => 0.0, 'craftsman' => 0.0];
            $laborLines = $lines = [];

            foreach ($costs as $cost) {
                $key = $cost['key'];
                $meter = null;

                if ($key === 'consumption') {
                    $measured = $use[$cost['meter']] ?? null;

                    if ($measured && $measured['missing'] === [] && $measured['total'] > 0) {
                        $value = $measured['tenants'][$tenant->id];
                        $share = $value / $measured['total'] * $cost['percent'] / 100 + $shares['area'] * (1 - $cost['percent'] / 100);
                        $meter = ['value' => $value, 'total' => $measured['total'], 'measure' => RealEstateMeter::kindLabels()[$cost['meter']]['unit'], 'percent' => $cost['percent']];
                    } else {
                        $key = 'area';
                        $share = $shares['area'];
                    }
                } else {
                    $share = $shares[$key];
                }

                $lines[] = ['label' => $cost['label'], 'key' => $key, 'total' => $cost['total'], 'share' => round($share * 100, 2), 'amount' => round($cost['total'] * $share, 2), 'type' => $cost['type'], 'meter' => $meter];

                if ($cost['labor'] > 0 && $cost['total'] > 0) {
                    $part = round($cost['labor'] * $share, 2);
                    $labor[$cost['labor_kind']] += $part;
                    $laborLines[] = ['label' => $cost['label'], 'kind' => $cost['labor_kind'], 'total' => $cost['labor'], 'amount' => $part];
                }
            }

            $tenantCo2 = null;

            // The CO₂ costs follow the heating costs (§ 7 Abs. 1); the landlord's part comes off again.
            if ($co2 !== null) {
                $heated = collect($lines)->where('type', 'heating');
                $share = (float) $heated->sum('amount') / (float) $heated->sum('total');
                $tenantCo2 = round($co2['tenants'] * $share, 2);

                if ($co2['landlord'] > 0) {
                    $lines[] = ['label' => __('CO₂ costs the landlord bears'), 'key' => 'heating', 'total' => -$co2['landlord'], 'share' => round($share * 100, 2), 'amount' => -round($co2['landlord'] * $share, 2), 'type' => 'co2', 'meter' => null];
                }
            }

            $sum = round((float) collect($lines)->sum('amount'), 2);
            $advances = self::advancesIn($tenant, $start, $end);
            $monthly = $days > 0 ? $sum / $days * 365 / 12 : 0;

            $rows[] = [
                'tenant' => $tenant, 'days' => $days, 'lines' => $lines, 'costs' => $sum, 'advances' => $advances, 'balance' => round($sum - $advances, 2),
                'labor' => array_map(fn (float $part) => round($part, 2), $labor), 'labor_lines' => $laborLines, 'co2' => $tenantCo2,
                // An adequate new advance payment (§ 560 Abs. 4 BGB), for those who still live there.
                'suggested_advance' => $monthly > 0 && $tenant->move_out_on === null ? (float) ceil($monthly) : null,
            ];
        }

        $total = round((float) $costs->sum('total'), 2);

        return [
            'period_days' => $periodDays,
            'total' => $total,
            'tenants' => $rows,
            // Vacancy and not allocated parts stay with the landlord.
            'landlord' => round($total - collect($rows)->sum('costs'), 2),
            'co2' => $co2,
            'warnings' => $warnings,
        ];
    }

    /**
     * The suggested advance payments with costs that will certainly rise. Each tenant bears the same part of
     * them as of this statement; a flat extra without a reason is not allowed (BGH VIII ZR 294/10).
     *
     * @param  array<string, mixed>  $result  {@see calculate()}
     * @return array<string, mixed>
     */
    public static function withExpected(array $result, float $more): array
    {
        if ($more <= 0 || $result['total'] <= 0) {
            return $result;
        }

        $result['tenants'] = array_map(fn (array $row): array => ['suggested_advance' => $row['suggested_advance'] === null ? null : (float) ceil($row['suggested_advance'] + $more * max(0, $row['costs']) / $result['total'] / 12 * $result['period_days'] / max(1, $row['days']))] + $row, $result['tenants']);

        return $result;
    }

    /**
     * What every tenant and all flats together used of one kind. Hot water is water as well.
     *
     * @param  Collection<int, RealEstateMeter>  $meters
     * @param  Collection<int, RealEstateUnit>  $units
     * @param  Collection<int, RealEstateTenant>  $tenants
     * @return array{total: float, tenants: array<int, float>, missing: list<string>, estimated: list<string>}
     */
    private static function consumption(Collection $meters, string $kind, Collection $units, Collection $tenants, Carbon $start, Carbon $end): array
    {
        $meters = $meters->whereIn('kind', $kind === 'water' ? ['water', 'hot_water'] : [$kind]);
        $total = 0.0;
        $missing = $estimated = $values = [];

        foreach ($units as $unit) {
            $used = Metering::used($meters->where('unit_id', $unit->id), $start, $end);
            $used === null ? $missing[] = $unit->name : $total += $used['value'];
        }

        // Not every flat has a meter: then the main meter of the house is the whole.
        if ($missing !== [] || $units->isEmpty()) {
            $house = Metering::used($meters->whereNull('unit_id'), $start, $end);
            $total = $house ? max($house['value'], $total) : 0.0;
            $missing = $house ? [] : ($missing ?: [__('main meter')]);
        }

        foreach ($tenants as $tenant) {
            $used = $tenant->unit_id === null ? null : Metering::used($meters->where('unit_id', $tenant->unit_id), $start->copy()->max($tenant->move_in_on), $end->copy()->min($tenant->move_out_on ?? $end));

            if ($used === null) {
                $missing[] = $tenant->unit ?: $tenant->name;

                continue;
            }

            $values[$tenant->id] = $used['value'];

            if ($used['estimated']) {
                $estimated[] = $tenant->name;
            }
        }

        if ($missing === [] && $total <= 0) {
            $missing[] = __('no consumption');
        }

        return ['total' => round($total, 3), 'tenants' => $values, 'missing' => array_values(array_unique($missing)), 'estimated' => $estimated];
    }

    /**
     * Advance payments for utilities owed in the period (pro rata for partial months).
     */
    private static function advancesIn(RealEstateTenant $tenant, Carbon $start, Carbon $end): float
    {
        $sum = 0.0;

        for ($month = $start->copy()->startOfMonth(); $month->lte($end); $month->addMonth()) {
            $from = $month->copy()->max($start);
            $to = $month->copy()->endOfMonth()->min($end);
            $days = $tenant->daysIn($from, $to);
            $sum += $tenant->rentOn($from)['advance'] * $days / $month->daysInMonth;
        }

        return round($sum, 2);
    }
}
