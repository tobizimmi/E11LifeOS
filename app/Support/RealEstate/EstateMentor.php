<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\RealEstateTenant;
use App\Models\User;

/**
 * What to do next with one's properties, in the order that keeps them safe first: complete figures,
 * nothing urgent, a cushion, then reserves, rent, loans and what to do with money left over. Every step
 * comes from the member's own figures.
 */
class EstateMentor
{
    /** Months of instalments and own costs that should be at hand. */
    private const CUSHION_MONTHS = 3;

    /** From this gap to the local rent a look pays off. */
    private const RENT_GAP = 10;

    /** Repayment used in the example for money left over. */
    private const EXAMPLE = 5000;

    /**
     * @return array{steps: list<array{key: string, title: string, text: string, why: string, done: bool, current: bool, url: ?string, action: ?string, screen: ?string, estate_id: ?int}>, done: int, stress: array<string, mixed>}|null
     */
    public static function for(User $user, int $householdId): ?array
    {
        $stress = StressTest::of($user, $householdId);

        if ($stress === null) {
            return null;
        }

        $estates = StressTest::owned($user, $householdId);
        $steps = [
            self::figures($estates->all()),
            self::urgent($user, $householdId),
            self::cushion($estates->all(), $stress),
            self::stress($stress),
            self::cashflow($estates->all()),
            self::parts($estates->all()),
            self::rent($estates->all()),
            self::loans($estates->all()),
            self::leftOver($estates->all(), $stress),
        ];
        $steps = array_values(array_filter($steps));
        $current = array_search(false, array_column($steps, 'done'), true);

        return [
            'steps' => array_map(fn (array $step, int $index): array => $step + ['current' => $index === $current], $steps, array_keys($steps)),
            'done' => count(array_filter(array_column($steps, 'done'))),
            'stress' => $stress,
        ];
    }

    /**
     * @param  list<RealEstate>  $estates
     * @return array<string, mixed>
     */
    private static function figures(array $estates): array
    {
        foreach ($estates as $realEstate) {
            $missing = array_values(array_filter([
                $realEstate->purchase_price ? null : __('Purchase price'),
                $realEstate->purchase_date ? null : __('Purchase date'),
                $realEstate->living_area ? null : __('Living area'),
                $realEstate->construction_year ? null : __('Year of construction'),
                $realEstate->rentalShare() > 0 && EstateOutlook::starting($realEstate)['rent'] <= 0 ? __('Rent') : null,
            ]));

            if ($missing !== []) {
                return self::step('figures', __('Complete your figures'), $realEstate->name.': '.__('missing are :what.', ['what' => implode(', ', $missing)]), __('Every other step is only as good as these figures.'), false, ['tab' => 'purchase'], __('Enter it'), $realEstate, 'web');
            }
        }

        return self::step('figures', __('Complete your figures'), __('All important figures are there.'), __('Every other step is only as good as these figures.'), true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function urgent(User $user, int $householdId): array
    {
        $now = EstateTasks::for($user, $householdId)['now'];
        $why = __('Overdue rent, bills and deadlines cost more money than any other mistake.');

        if ($now === []) {
            return self::step('urgent', __('Do what is urgent'), __('Nothing is urgent right now.'), $why, true);
        }

        return ['url' => $now[0]['url'], 'action' => $now[0]['action'], 'screen' => $now[0]['screen'], 'estate_id' => $now[0]['estate_id']]
            + self::step('urgent', __('Do what is urgent'), trans_choice(':count thing is urgent, first: :title|:count things are urgent, first: :title', count($now), ['count' => count($now), 'title' => $now[0]['title']]), $why, false);
    }

    /**
     * @param  list<RealEstate>  $estates
     * @param  array<string, mixed>  $stress
     * @return array<string, mixed>
     */
    private static function cushion(array $estates, array $stress): array
    {
        $monthly = array_sum(array_map(fn (RealEstate $realEstate): float => RealEstatePlan::summary($realEstate)['monthly']['loan'] + EstateOutlook::starting($realEstate)['costs'], $estates));
        $target = round($monthly * self::CUSHION_MONTHS, -2);
        $text = $stress['funds'] >= $target
            ? __('You have :funds, :target would be enough.', ['funds' => self::euro($stress['funds']), 'target' => self::euro($target)])
            : ($stress['funds_known'] ? __('You have :funds. The goal is :target, so :missing are missing.', ['funds' => self::euro($stress['funds']), 'target' => self::euro($target), 'missing' => self::euro($target - $stress['funds'])]) : __('The goal is :target. Enter below what you have at hand.', ['target' => self::euro($target)]));

        return self::step('cushion', __('Build a cushion'), $text, __('Three months of instalments and costs, so a missing rent does not hit you. Keep it on an account you can reach any day.'), $stress['funds'] >= $target);
    }

    /**
     * @param  array<string, mixed>  $stress
     * @return array<string, mixed>
     */
    private static function stress(array $stress): array
    {
        $worst = $stress['rows'][count($stress['rows']) - 1];
        $text = $stress['passed']
            ? __('Even if interest, vacancy and repair come together, :amount are left at the lowest point.', ['amount' => self::euro($worst['lowest'])])
            : __($worst['empty_after'] === 0 ? 'If everything comes together, your money does not even last the first month. :needed would be enough.' : 'If everything comes together, your money lasts :months months. :needed would be enough.', ['months' => $worst['empty_after'], 'needed' => self::euro($stress['needed'])]);

        return self::step('stress', __('Pass the stress test'), $text, __('Bad things rarely come alone. Whoever gets through two bad years does not have to sell at a bad time.'), $stress['passed']);
    }

    /**
     * @param  list<RealEstate>  $estates
     * @return array<string, mixed>
     */
    private static function cashflow(array $estates): ?array
    {
        $let = array_values(array_filter($estates, fn (RealEstate $realEstate): bool => $realEstate->rentalShare() > 0));

        if ($let === []) {
            return null;
        }

        usort($let, fn (RealEstate $a, RealEstate $b): int => StressTest::left($a) <=> StressTest::left($b));
        $left = StressTest::left($let[0]);
        $why = __('A property that costs you money every month makes you depend on your salary.');

        return $left >= 0
            ? self::step('cashflow', __('Let every property carry itself'), __('All let properties leave something every month.'), $why, true)
            : self::step('cashflow', __('Let every property carry itself'), __(':estate costs you :amount a month after tax. Look at rent, costs and loan.', ['estate' => $let[0]->name, 'amount' => self::euro(-$left)]), $why, false, ['tab' => 'account'], __('To the figures'), $let[0], 'account');
    }

    /**
     * @param  list<RealEstate>  $estates
     * @return array<string, mixed>
     */
    private static function parts(array $estates): array
    {
        $title = __('Put money aside for roof and heating');
        $why = __('The big repairs come for certain, only the day is open.');
        $missing = 0.0;
        $worst = null;

        foreach ($estates as $realEstate) {
            $overview = BuildingParts::overview($realEstate);

            if ($overview['cost'] <= 0) {
                return self::step('parts', $title, __(':estate: enter how old roof, heating and windows are.', ['estate' => $realEstate->name]), $why, false, ['tab' => 'costs', 'section' => 'maintenance'], __('To the building parts'), $realEstate, 'costs');
            }

            // What the property leaves can be put aside as well.
            $gap = max(0, $overview['missing'] - max(0, StressTest::left($realEstate)));

            if ($gap > $missing) {
                [$missing, $worst] = [$gap, $realEstate];
            }
        }

        return $worst === null
            ? self::step('parts', $title, __('Reserve and surplus are enough for it.'), $why, true)
            : self::step('parts', $title, __(':estate: put aside another :amount a month.', ['estate' => $worst->name, 'amount' => self::euro($missing)]), $why, false, ['tab' => 'costs', 'section' => 'maintenance'], __('To the building parts'), $worst, 'costs');
    }

    /**
     * @param  list<RealEstate>  $estates
     * @return array<string, mixed>|null
     */
    private static function rent(array $estates): ?array
    {
        $title = __('Check the rents');
        $why = __('Small steps every few years are easier for both sides than one big one.');
        $gap = 0.0;
        $lowest = $unknown = $lowestEstate = null;
        $any = false;

        foreach ($estates as $realEstate) {
            foreach ($realEstate->tenants()->with('rentChanges')->get()->filter(fn (RealEstateTenant $tenant): bool => $tenant->isActiveOn(today()) && $tenant->move_out_on === null && $tenant->rent_adjustment === 'none') as $tenant) {
                $any = true;
                $area = (float) ($tenant->area ?: $tenant->rentedUnit?->area);

                if (! $realEstate->local_rent || $area <= 0) {
                    $unknown ??= $realEstate;

                    continue;
                }

                $local = $realEstate->local_rent * $area;
                $rent = $tenant->rentOn(today())['cold'] - (float) $tenant->garage_rent;
                // A request is only possible a year after the last increase.
                $possible = RentIncrease::lastIncreaseOn($tenant)->lte(today()->subYear());

                if ($possible && $local > 0 && $rent < $local * (1 - self::RENT_GAP / 100) && $local - $rent > $gap) {
                    [$gap, $lowest, $lowestEstate] = [$local - $rent, $tenant, $realEstate];
                }
            }
        }

        if (! $any) {
            return null;
        }

        if ($lowest !== null) {
            return ['url' => route('real-estate.tenant', $lowest)] + self::step('rent', $title, __(':tenant pays :amount a month less than usual there. The app works out how much of it is allowed.', ['tenant' => $lowest->name, 'amount' => self::euro($gap)]), $why, false, ['tab' => 'rental'], __('Check an increase'), $lowestEstate, 'rental');
        }

        return $unknown !== null
            ? self::step('rent', $title, __(':estate: enter the local rent per m², then the app compares.', ['estate' => $unknown->name]), $why, false, ['tab' => 'purchase'], __('Enter it'), $unknown, 'web')
            : self::step('rent', $title, __('No rent is clearly below the usual one.'), $why, true);
    }

    /**
     * @param  list<RealEstate>  $estates
     * @return array<string, mixed>|null
     */
    private static function loans(array $estates): ?array
    {
        $title = __('Plan the follow-up loan in time');
        $why = __('Whoever asks three years ahead can compare, secure the interest early and repay extra until then.');
        $next = $nextEstate = null;
        $any = false;

        foreach ($estates as $realEstate) {
            foreach ($realEstate->loans as $loan) {
                $end = $loan->fixedUntil();

                if ($end === null || $end->lt(today()) || $loan->plan()->balanceOn($end) <= 0.005) {
                    continue;
                }

                $any = true;

                if ($end->lte(today()->addYears(3)) && ($next === null || $end->lt($next->fixedUntil()))) {
                    [$next, $nextEstate] = [$loan, $realEstate];
                }
            }
        }

        if (! $any) {
            return null;
        }

        /** @var ?RealEstateLoan $next */
        return $next === null
            ? self::step('loans', $title, __('No fixed interest ends within the next three years.'), $why, true)
            : self::step('loans', $title, __(':lender: the fixed interest ends on :date with :amount left.', ['lender' => $next->lender, 'date' => $next->fixedUntil()->format('d.m.Y'), 'amount' => self::euro($next->plan()->balanceOn($next->fixedUntil()))]), $why, false, ['tab' => 'financing', 'loan' => $next->id], __('To the loan'), $nextEstate, 'finance');
    }

    /**
     * The last step never ends: what money left over can do.
     *
     * @param  list<RealEstate>  $estates
     * @param  array<string, mixed>  $stress
     * @return array<string, mixed>
     */
    private static function leftOver(array $estates, array $stress): array
    {
        $title = __('Let money left over work');
        $why = __('Only after the steps before. Compare the interest you save with what the money would bring elsewhere after tax.');
        $dearest = $dearestEstate = null;

        foreach ($estates as $realEstate) {
            foreach ($realEstate->loans as $loan) {
                if ($loan->balance() > self::EXAMPLE && ($dearest === null || $loan->interest_rate > $dearest->interest_rate)) {
                    [$dearest, $dearestEstate] = [$loan, $realEstate];
                }
            }
        }

        if ($dearest === null) {
            return self::step('left_over', $title, __('No loan is left to repay. Check now and then whether your money still fits your goals.'), $why, true);
        }

        // Interest on a let property lowers the tax, so the saving is smaller.
        $rate = $dearest->interest_rate * (1 - $dearestEstate->tax_rate / 100 * $dearestEstate->rentalShare() / 100);

        return self::step('left_over', $title, __('Repaying :example extra of the loan at :lender saves about :amount interest a year, :rate % after tax.', ['example' => self::euro(self::EXAMPLE), 'lender' => $dearest->lender, 'amount' => self::euro(self::EXAMPLE * $dearest->interest_rate / 100), 'rate' => number_format($rate, 1, ',', '.')]), $why, false, ['tab' => 'financing', 'loan' => $dearest->id], __('Try it out'), $dearestEstate, 'finance');
    }

    /**
     * @param  array<string, int|string>|null  $query  of the property page
     * @param  ?string  $screen  where the mobile app goes, as in {@see EstateTasks}
     * @return array{key: string, title: string, text: string, why: string, done: bool, url: ?string, action: ?string, screen: ?string, estate_id: ?int}
     */
    private static function step(string $key, string $title, string $text, string $why, bool $done, ?array $query = null, ?string $action = null, ?RealEstate $realEstate = null, ?string $screen = null): array
    {
        return [
            'key' => $key, 'title' => $title, 'text' => $text, 'why' => $why, 'done' => $done,
            'url' => $realEstate && $query ? route('real-estate.show', ['realEstate' => $realEstate->id] + $query) : null, 'action' => $action, 'screen' => $screen, 'estate_id' => $realEstate?->id,
        ];
    }

    private static function euro(float $value): string
    {
        return number_format($value, 0, ',', '.').' €';
    }
}
