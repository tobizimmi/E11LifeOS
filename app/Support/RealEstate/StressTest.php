<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\Finance\NetWorth;
use Illuminate\Support\Collection;

/**
 * What happens to the money when several things go wrong at once: dearer follow-up loans, an empty flat
 * and a big repair. All owned properties of a member together, month by month over two years.
 */
class StressTest
{
    public const MONTHS = 24;

    private const DEFAULT_REPAIR = 10000.0;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'funds' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            $prefix.'extra' => ['nullable', 'numeric', 'min:-1000000', 'max:1000000'],
            $prefix.'rate' => ['required', 'numeric', 'min:0', 'max:20'],
            $prefix.'vacant_months' => ['required', 'integer', 'min:0', 'max:'.self::MONTHS],
            $prefix.'repair' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /**
     * Saved entries; funds and repair are null while the app's own figure counts.
     *
     * @return array{funds: ?float, extra: float, rate: float, vacant_months: int, repair: ?float}
     */
    public static function inputs(User $user): array
    {
        $saved = $user->estate_stress ?? [];

        return [
            'funds' => isset($saved['funds']) ? (float) $saved['funds'] : null, 'extra' => (float) ($saved['extra'] ?? 0), 'rate' => (float) ($saved['rate'] ?? 6), 'vacant_months' => (int) ($saved['vacant_months'] ?? 6),
            'repair' => isset($saved['repair']) ? (float) $saved['repair'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with {@see rules()}
     */
    public static function save(User $user, array $data): void
    {
        $number = fn (string $key): ?float => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        $user->update(['estate_stress' => ['funds' => $number('funds'), 'extra' => $number('extra') ?? 0.0, 'rate' => (float) $data['rate'], 'vacant_months' => (int) $data['vacant_months'], 'repair' => $number('repair')]]);
    }

    /**
     * Null while nothing is owned.
     *
     * @return array{inputs: array<string, mixed>, funds: float, funds_known: bool, monthly: float, repair: float, repair_for: ?string, vacant: ?string, vacant_rent: float, loans: list<array{lender: string, estate: string, month: int, on: string, more: float}>, next_loan_on: ?string, rows: list<array{key: string, label: string, text: string, lowest: float, empty_after: ?int, end: float}>, needed: float, passed: bool}|null
     */
    public static function of(User $user, int $householdId): ?array
    {
        $estates = self::owned($user, $householdId);

        if ($estates->isEmpty()) {
            return null;
        }

        $in = self::inputs($user);
        $accounts = collect(NetWorth::for($user)['groups'])->firstWhere('key', 'accounts');
        $known = $in['funds'] !== null || collect($accounts['rows'] ?? [])->contains(fn (array $row): bool => $row['value'] !== null);
        $funds = $in['funds'] ?? max(0.0, (float) ($accounts['total'] ?? 0));
        $monthly = round((float) $estates->sum(fn (RealEstate $realEstate): float => self::left($realEstate)) + $in['extra'], 2);

        [$repair, $repairFor] = $in['repair'] !== null ? [$in['repair'], null] : self::dearestPart($estates);
        [$vacant, $vacantRent] = self::dearestFlat($estates);
        [$loans, $nextLoan] = self::followUps($estates, $in['rate']);

        $interest = fn (int $month): float => -array_sum(array_map(fn (array $loan): float => $month >= $loan['month'] ? $loan['more'] : 0.0, $loans));
        $empty = fn (int $month): float => $month <= $in['vacant_months'] ? -$vacantRent : 0.0;
        $broken = fn (int $month): float => $month === 1 ? -$repair : 0.0;
        $cases = [
            'base' => [__('Everything goes on as now'), __(':amount a month', ['amount' => self::signed($monthly)]), []],
            'interest' => [__('Dearer follow-up loans'), $loans === [] ? __('No fixed interest ends within two years.') : __(':amount a month more', ['amount' => self::euro((float) array_sum(array_column($loans, 'more')))]), [$interest]],
            'vacancy' => [__('A flat stands empty'), $vacant === null ? __('Nothing is let.') : __(':flat, :months months without :amount', ['flat' => $vacant, 'months' => $in['vacant_months'], 'amount' => self::euro($vacantRent)]), [$empty]],
            'repair' => [__('A big repair'), ($repairFor ? $repairFor.', ' : '').self::euro($repair), [$broken]],
            'all' => [__('All at once'), __('Interest, vacancy and repair together'), [$interest, $empty, $broken]],
        ];
        $rows = [];

        foreach ($cases as $key => [$label, $text, $changes]) {
            $rows[] = ['key' => $key, 'label' => $label, 'text' => $text] + self::run($funds, $monthly, $changes);
        }

        $worst = $rows[count($rows) - 1];

        return [
            'inputs' => $in, 'funds' => round($funds, 2), 'funds_known' => $known, 'monthly' => $monthly, 'repair' => round($repair, 2), 'repair_for' => $repairFor, 'vacant' => $vacant, 'vacant_rent' => round($vacantRent, 2),
            'loans' => $loans, 'next_loan_on' => $nextLoan, 'rows' => $rows,
            // The money it takes to get through all of it.
            'needed' => round(max(0, $funds - $worst['lowest']), 2), 'passed' => $worst['empty_after'] === null,
        ];
    }

    /**
     * @return Collection<int, RealEstate>
     */
    public static function owned(User $user, int $householdId): Collection
    {
        return RealEstateLink::properties($user, $householdId)->toBase()->filter(fn (RealEstate $realEstate): bool => $realEstate->isOwned())->values();
    }

    /**
     * What a property leaves or costs a month after tax.
     */
    public static function left(RealEstate $realEstate): float
    {
        $figures = EstateFigures::of($realEstate);

        return $figures === null ? round((float) RealEstatePlan::summary($realEstate)['monthly']['cashflow'], 2) : $figures['after_tax'];
    }

    /**
     * @param  list<callable(int): float>  $changes
     * @return array{lowest: float, empty_after: ?int, end: float}
     */
    private static function run(float $funds, float $monthly, array $changes): array
    {
        $balance = $lowest = $funds;
        $emptyAfter = null;

        for ($month = 1; $month <= self::MONTHS; $month++) {
            $balance += $monthly + array_sum(array_map(fn (callable $change): float => $change($month), $changes));
            $lowest = min($lowest, $balance);

            if ($balance < -0.005) {
                $emptyAfter ??= $month - 1;
            }
        }

        return ['lowest' => round($lowest, 2), 'empty_after' => $emptyAfter, 'end' => round($balance, 2)];
    }

    /**
     * @param  Collection<int, RealEstate>  $estates
     * @return array{0: float, 1: ?string}
     */
    private static function dearestPart(Collection $estates): array
    {
        $part = $estates->flatMap(fn (RealEstate $realEstate) => $realEstate->parts()->whereNotNull('cost')->get())->filter(fn ($part): bool => $part->dueYear() <= (int) now()->year + 5)->sortByDesc('cost')->first();

        return $part ? [(float) $part->cost, (string) $part->name] : [self::DEFAULT_REPAIR, null];
    }

    /**
     * The tenant who pays most; the utilities have to be paid by the owner meanwhile.
     *
     * @param  Collection<int, RealEstate>  $estates
     * @return array{0: ?string, 1: float}
     */
    private static function dearestFlat(Collection $estates): array
    {
        $dearest = $estates->flatMap(fn (RealEstate $realEstate) => $realEstate->tenants()->with('rentChanges')->get()->filter(fn (RealEstateTenant $tenant): bool => $tenant->isActiveOn(today()))->map(fn (RealEstateTenant $tenant): array => [
            'name' => $realEstate->name.($tenant->unit ? ', '.$tenant->unit : ''), 'rent' => $tenant->monthlyTotal(today()),
        ]))->sortByDesc('rent')->first();

        if ($dearest) {
            return [$dearest['name'], (float) $dearest['rent']];
        }

        $planned = $estates->filter(fn (RealEstate $realEstate): bool => $realEstate->rentalShare() > 0 && $realEstate->monthly_rent > 0)->sortByDesc('monthly_rent')->first();

        return $planned ? [$planned->name, (float) $planned->monthly_rent] : [null, 0.0];
    }

    /**
     * Loans whose fixed interest ends within the time and what they then cost more a month.
     *
     * @param  Collection<int, RealEstate>  $estates
     * @return array{0: list<array{lender: string, estate: string, month: int, on: string, more: float}>, 1: ?string}
     */
    private static function followUps(Collection $estates, float $rate): array
    {
        $loans = [];
        $next = null;

        foreach ($estates as $realEstate) {
            foreach ($realEstate->loans as $loan) {
                $end = $loan->fixedUntil();
                $debt = $end ? $loan->plan()->balanceOn($end) : 0.0;

                if ($end === null || $end->lt(today()) || $debt <= 0.005) {
                    continue;
                }

                $next = $next === null || $end->lt($next) ? $end : $next;
                $month = (int) today()->startOfMonth()->diffInMonths($end->copy()->startOfMonth()) + 1;
                $more = round($debt * max(0, $rate - $loan->interest_rate) / 1200, 2);

                if ($month <= self::MONTHS && $more > 0) {
                    $loans[] = ['lender' => (string) $loan->lender, 'estate' => $realEstate->name, 'month' => $month, 'on' => $end->toDateString(), 'more' => $more];
                }
            }
        }

        return [$loans, $next?->toDateString()];
    }

    private static function euro(float $value): string
    {
        return number_format($value, 0, ',', '.').' €';
    }

    private static function signed(float $value): string
    {
        return ($value > 0 ? '+' : '').self::euro($value);
    }
}
