<?php

namespace App\Support\Tax;

use App\Models\TaxReturn;
use App\Support\Finance\TaxSuggestions;
use Illuminate\Support\Carbon;

/**
 * What could still improve the tax return and the member's finances – derived from their own figures.
 * `gain` is an estimated yearly amount where one can be given.
 */
class TaxTips
{
    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $result
     * @return list<array{key: string, icon: string, title: string, text: string, gain: ?float, url: ?string}>
     */
    public static function for(TaxReturn $return, TaxReturnData $data, array $fields, array $result): array
    {
        $tips = [];
        $year = $return->year;
        $rate = $result['marginal'];
        $v = fn (string $key): float => (float) ($fields[$key]['value'] ?? 0);
        $euro = fn (float $value): string => number_format($value, 0, ',', '.').' €';
        $percent = number_format($rate * 100, 0, ',', '.');
        $add = function (string $key, string $icon, string $title, string $text, ?float $gain = null, ?string $url = null) use (&$tips): void {
            $tips[] = ['key' => $key, 'icon' => $icon, 'title' => $title, 'text' => $text, 'gain' => $gain !== null && $gain >= 1 ? round($gain) : null, 'url' => $url];
        };

        // Employment
        if ($v('n.gross') > 0) {
            $missing = TaxParameters::EMPLOYEE_FLAT_RATE - $result['work']['a']['total'];

            if ($missing > 0) {
                $add('flat-rate', '💼', __('Work expenses: :amount to the flat rate', ['amount' => $euro($missing)]), __('Only what exceeds 1,230 € lowers your tax. Collect purchases such as a computer, desk chair, training or software in one year instead of spreading them.'));
            }

            if ($v('n.commute_days') <= 0 || $v('n.commute_km') <= 0) {
                $add('commute', '🚗', __('Enter your way to work'), __('The distance allowance is often the largest item: 220 days and 20 km make :amount – whether by car, bike or train.', ['amount' => $euro(220 * 20 * TaxParameters::for($year)['km'])]));
            }

            if ($v('n.home_days') <= 0) {
                $add('home-office', '🏠', __('Home office days'), __('6 € for every day you worked mainly at home, up to 210 days (1,260 €) – no separate room needed.'));
            }

            if ($v('n.other') < 16) {
                $add('account-fee', '🏦', __('16 € account fee without proof'), __('The tax offices accept 16 € a year for the salary account. Many also accept 110 € for work equipment without receipts, but you have no right to it.'));
            }
        }

        // Household
        $services = 20000 - $v('haa.services');
        $craftsmen = 6000 - $v('haa.craft_labour');

        if ($craftsmen > 0 && $v('haa.craft_labour') > 0) {
            $add('craftsmen', '🔧', __('Craftsmen: :amount labour costs still possible', ['amount' => $euro($craftsmen)]), __('20 % of the labour comes straight off your tax, at most 1,200 € a year. Spread larger jobs over two years and always pay by transfer.'), $craftsmen * 0.2);
        }

        if ($v('haa.services') <= 0) {
            $add('services', '🧹', __('Look at your utility bill'), __('Tenants and flat owners too: caretaker, stairs cleaning, winter service, gardening and chimney sweep in the utility bill count with 20 % – up to 4,000 € off the tax.'));
        } elseif ($services > 0 && $result['credits_lost'] > 0) {
            $add('credits-lost', '⚠️', __(':amount of your tax reductions are lost', ['amount' => $euro($result['credits_lost'])]), __('Tax reductions cannot go below zero and are not carried forward. If possible, move invoices to a year with more income.'));
        }

        // Medical costs
        if ($result['medical_costs'] > 0 && $result['medical_costs'] < $result['burden']) {
            $add('medical', '💊', __('Medical costs: :amount below your limit', ['amount' => $euro($result['burden'] - $result['medical_costs'])]), __('Your reasonable burden is :amount. Put glasses, dentures and treatments into one year, then the part above it counts.', ['amount' => $euro($result['burden'])]));
        }

        // Retirement provision
        if ($rate >= 0.3 && $result['insurance']['pension_room'] > 1000) {
            $amount = min(5000, $result['insurance']['pension_room']);
            $add('basic-pension', '🏦', __('Basic pension (Rürup) as a tax lever'), __('You can still deduct up to :room. :amount paid in save about :saving tax at your rate of :rate % – but the money is tied up until you are 62 and only paid as a pension.', ['room' => $euro($result['insurance']['pension_room']), 'amount' => $euro($amount), 'saving' => $euro($amount * $rate), 'rate' => $percent]), $amount * $rate, route('retirement.index'));
        }

        if ($year >= 2026) {
            $add('pension-depot', '🌱', __('Subsidised pension depot from 2027'), __('The state adds up to 540 € a year plus 300 € per child, and the tax office checks whether the deduction brings you even more. See what it means for you.'), null, route('retirement.index', ['tab' => 'depot']));
        }

        // Capital gains
        $allowance = TaxParameters::SAVER_ALLOWANCE * ($return->isJoint() ? 2 : 1);

        if ($v('kap.income') > 0 && $v('kap.allowance') < $allowance && $v('kap.kapest') > 0) {
            $back = min(($allowance - $v('kap.allowance')) * 0.26375, $v('kap.kapest') * 1.055);
            $add('allowance', '📈', __('Get capital gains tax back'), __('You paid tax although :amount of your allowance is unused. Tick “Hand in Anlage KAP” and enter the figures of the tax certificate; for the future, divide your exemption orders among your banks.', ['amount' => $euro($allowance - $v('kap.allowance'))]), $return->personal('kap') ? null : $back, route('portfolio.taxes', ['year' => $year]));
        } elseif ($v('kap.income') > 0 && $v('kap.allowance') < $allowance) {
            $add('allowance-room', '📈', __(':amount of your tax-free allowance is unused', ['amount' => $euro($allowance - $v('kap.allowance'))]), __('Sell fund shares with a gain before the end of the year and buy them back: the gain stays tax-free up to the allowance and later gains get smaller.'), ($allowance - $v('kap.allowance')) * 0.18, route('portfolio.taxes', ['year' => $year]));
        }

        if ($rate > 0 && $rate < 0.25 && $v('kap.kapest') > 0 && ! $return->personal('kap')) {
            $add('own-rate', '⚖️', __('Your tax rate is below 25 %'), __('With Anlage KAP and the check for the lower rate the capital gains are taxed with your personal rate of about :rate %.', ['rate' => $percent]));
        }

        // Letting
        foreach ($data->properties as $id => $property) {
            $url = route('real-estate.show', ['realEstate' => $id, 'tab' => 'tax', 'year' => $year]);

            if ($v('v.'.$id.'.maintenance') > 4000) {
                $add('spread-'.$id, '🏢', __(':name: spread the maintenance', ['name' => $property->name]), __('Larger maintenance of a let home may be spread evenly over two to five years. That pays off if your income is higher in the next years or the loss would have no effect now.'), null, $url);
            }

            if ($property->construction_year && $property->construction_year < 1980) {
                $add('useful-life-'.$id, '📐', __(':name: check a shorter useful life', ['name' => $property->name]), __('For older buildings an expert report can prove a shorter remaining life and thus a higher yearly depreciation. Costs roughly 500 to 1,500 €; the tax office checks these reports closely.'), null, $url);
            }

            if ($property->purchase_date && Carbon::parse($property->purchase_date)->diffInYears(Carbon::create($year, 12, 31)) < 3) {
                $add('fifteen-'.$id, '🛠️', __(':name: mind the 15 % limit', ['name' => $property->name]), __('If renovation in the first three years exceeds 15 % of the building price (without VAT), it can only be depreciated over decades.'), null, $url);
            }
        }

        if ($data->properties !== []) {
            $add('letting-costs', '🧾', __('Forgotten costs of letting'), __('Trips to the property (0.30 € per kilometre driven), adverts, account fees, landlords’ association, tax software and the share of a new computer count as well. Rent to relatives needs at least 66 % of the local rent for the full deduction.'));
        }

        // Business
        if ($data->business) {
            $profit = (float) $data->business['report']['profit'];

            if ($profit > 5000 && in_array($data->business['profile']->legal_form, ['trade', 'freelance'], true)) {
                $add('investment', '🧮', __('Planned purchase? Deduct it now'), __('With the investment deduction (§ 7g EStG) you can deduct up to half of the price of equipment you buy in the next three years already this year.'), null, route('business.report'));
            }

            if ($data->business['report']['missingReceipts'] > 0) {
                $add('receipts', '📎', trans_choice(':count business booking without a receipt|:count business bookings without a receipt', $data->business['report']['missingReceipts']), __('Without a receipt the tax office can refuse the expense.'), null, route('business.bookings'));
            }
        }

        if ($rate >= 0.3 && $v('sa.donations') <= 0) {
            $add('donations', '🎗️', __('Donations'), __('Every 100 € to a charitable organisation come back with about :amount. Donations to parties even save half directly.', ['amount' => $euro(100 * $rate)]));
        }

        $open = TaxSuggestions::between($return->user, $return->household_id, Carbon::create($year), Carbon::create($year, 12, 31));

        if ($open !== []) {
            array_unshift($tips, ['key' => 'suggestions', 'icon' => '✨', 'title' => trans_choice(':count booking looks tax-relevant|:count bookings look tax-relevant', count($open)), 'text' => __('They are not in the return yet. Check and accept them in the finance area.'), 'gain' => null, 'url' => route('finance.index', ['tab' => 'tax', 'taxyear' => $year])]);
        }

        return $tips;
    }

    /**
     * Changes in tax law that matter for private households, newest first. Only enacted rules; planned
     * ones are marked.
     *
     * @return list<array{year: int, title: string, text: string, planned: bool}>
     */
    public static function news(): array
    {
        $new = fn (int $year, string $title, string $text, bool $planned = false): array => ['year' => $year, 'title' => $title, 'text' => $text, 'planned' => $planned];

        return [
            $new(2027, __('Income tax reform'), __('The cabinet draft would raise the basic allowance, among other things. By the end of 2026 parliament had not passed it; a decision is expected in 2027 at the earliest and may apply retroactively. The app still calculates 2027 with the 2026 tariff.'), true),
            $new(2027, __('Pension depot (Altersvorsorgedepot)'), __('New subsidised saving with funds and ETFs, replacing Riester for new contracts, from 1 January 2027.')),
            $new(2026, __('Distance allowance 0.38 € from the first kilometre'), __('Before, it was 0.30 € for the first 20 kilometres.')),
            $new(2026, __('Union fees on top'), __('Union fees now count in addition to the flat rate of 1,230 €.')),
            $new(2026, __('Volunteers'), __('Trainer allowance 3,300 € (before 3,000 €), volunteer allowance 960 € (before 840 €).')),
            $new(2026, __('Basic allowance 12,348 €'), __('Child benefit rises to 259 € per month, the child allowance to 9,756 €.')),
            $new(2025, __('Childcare: 80 %'), __('Up to 4,800 € per child instead of two thirds up to 4,000 €.')),
            $new(2025, __('Small businesses up to 25,000 €'), __('New limits for the VAT exemption: 25,000 € in the previous year and 100,000 € in the current one.')),
            $new(2025, __('Basic allowance 12,096 €'), __('Child benefit 255 € per month, child allowance 9,600 €.')),
        ];
    }
}
