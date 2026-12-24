<?php

use App\Models\RealEstate;
use App\Models\User;
use App\Support\Finance\RetirementPlan;
use App\Support\Retirement\PensionDepot;
use App\Support\Retirement\Projection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Building wealth for retirement: compares the subsidised pension depot, a free fund depot, the basic
 * pension and savings, explains the pension depot from 2027 and sets a let flat against a fund.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** compare, depot, property or tips */
    #[Url(except: 'compare')]
    public string $tab = 'compare';

    /**
     * @var array<string, string|bool>
     */
    public array $plan = [];

    private const RULES = [
        'birth_year' => ['required', 'integer', 'between:1940,2020'], 'retire' => ['required', 'integer', 'between:50,75'], 'until' => ['required', 'integer', 'between:80,105'],
        'monthly' => ['required', 'numeric', 'between:0,20000'], 'start' => ['required', 'numeric', 'between:0,10000000'], 'gross' => ['required', 'numeric', 'between:0,2000000'],
        'joint' => ['boolean'], 'children' => ['required', 'integer', 'between:0,12'], 'child_years' => ['required', 'integer', 'between:0,30'],
        'return' => ['required', 'numeric', 'between:0,15'], 'interest' => ['required', 'numeric', 'between:0,10'], 'inflation' => ['required', 'numeric', 'between:0,10'],
        'cost_depot' => ['required', 'numeric', 'between:0,5'], 'cost_fund' => ['required', 'numeric', 'between:0,5'], 'cost_basic' => ['required', 'numeric', 'between:0,5'],
        'rate_old' => ['required', 'numeric', 'between:0,45'],
        'price' => ['required', 'numeric', 'between:1000,20000000'], 'side_costs' => ['required', 'numeric', 'between:0,20'], 'equity' => ['required', 'numeric', 'between:0,20000000'],
        'loan_rate' => ['required', 'numeric', 'between:0,15'], 'repayment' => ['required', 'numeric', 'between:0,20'], 'rent' => ['required', 'numeric', 'between:0,100000'],
        'costs' => ['required', 'numeric', 'between:0,100000'], 'growth' => ['required', 'numeric', 'between:-5,10'], 'rent_growth' => ['required', 'numeric', 'between:-5,10'], 'hold' => ['required', 'integer', 'between:1,40'],
    ];

    public function mount(): void
    {
        if (! in_array($this->tab, ['compare', 'depot', 'property', 'tips'], true)) {
            $this->tab = 'compare';
        }

        $this->plan = array_map(fn ($value) => is_bool($value) ? $value : str_replace('.', ',', (string) $value), $this->saved());
    }

    private function user(): User
    {
        return Auth::user();
    }

    /**
     * @return array<string, int|float|bool>
     */
    private function saved(): array
    {
        $user = $this->user();
        $old = RetirementPlan::inputs($user);
        $flat = RealEstate::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->where('usage', RealEstate::RENTAL)->latest('id')->first();
        $price = (float) ($flat->purchase_price ?? 250000);

        $defaults = [
            'birth_year' => $old['birth_year'], 'retire' => $old['retirement_age'], 'until' => 90, 'monthly' => 150.0, 'start' => 0.0, 'gross' => 50000.0,
            'joint' => false, 'children' => (int) $user->tax_children, 'child_years' => 15, 'return' => 6.0, 'interest' => 2.0, 'inflation' => 2.0,
            'cost_depot' => 0.5, 'cost_fund' => 0.2, 'cost_basic' => 0.8, 'rate_old' => 20.0,
            'price' => $price, 'side_costs' => 10.0, 'equity' => round($price * 0.2, -3), 'loan_rate' => 3.8, 'repayment' => 2.0,
            'rent' => (float) ($flat->monthly_rent ?? 0) ?: round($price * 0.04 / 12, -1), 'costs' => (float) ($flat->monthly_costs ?? 0) ?: 120.0, 'growth' => 2.0, 'rent_growth' => 1.5, 'hold' => 20,
        ];

        foreach (array_intersect_key($user->pension_plan ?? [], $defaults) as $key => $value) {
            $defaults[$key] = is_bool($defaults[$key]) ? (bool) $value : (is_int($defaults[$key]) ? (int) $value : (float) $value);
        }

        return $defaults;
    }

    public function updatedPlan(): void
    {
        $data = collect($this->plan)->only(array_keys(self::RULES))
            ->map(fn ($value) => is_string($value) ? str_replace(',', '.', str_replace(['.', ' ', '€', '%'], '', trim($value))) : $value)->all();
        // A dot as decimal separator ("5.5") is no thousands separator.
        foreach ($this->plan as $key => $value) {
            if (is_string($value) && preg_match('/^\s*\d+\.\d{1,2}\s*$/', $value)) {
                $data[$key] = trim($value);
            }
        }

        $validated = validator($data, self::RULES)->validate();
        $this->user()->update(['pension_plan' => $validated]);
        $this->resetValidation();
    }

    /**
     * Shows invalid fields without losing what was typed.
     */
    public function exception(Throwable $exception, callable $stopPropagation): void
    {
        if ($exception instanceof Illuminate\Validation\ValidationException) {
            foreach ($exception->errors() as $key => $messages) {
                $this->addError('plan.'.$key, __('Please check this figure.'));
            }

            $stopPropagation();
        }
    }

    public function resetPlan(): void
    {
        $this->user()->update(['pension_plan' => null]);
        $this->resetValidation();
        $this->plan = array_map(fn ($value) => is_bool($value) ? $value : str_replace('.', ',', (string) $value), $this->saved());
    }

    public function with(): array
    {
        $in = $this->saved();
        $in['age'] = max(0, (int) now()->year - $in['birth_year']);
        $compare = Projection::compare($in);

        return [
            'in' => $in,
            'compare' => $compare,
            'info' => trans('pension-depot', [], 'de'),
            'subsidies' => array_map(fn (int $monthly) => ['monthly' => $monthly] + PensionDepot::subsidy($monthly * 12, $in['children'], $compare['tax_rate']), [10, 30, 50, 100, 150]),
            'early' => $this->tab === 'depot' ? PensionDepot::earlyWithdrawal(min(150, $in['monthly']), 10, $in['children'], $compare['tax_rate'], $in['return'], $in['cost_depot']) : null,
            'costGap' => $this->tab === 'depot' ? Projection::grow(0, min(150, $in['monthly']), $in['return'] - 0.3, $compare['years']) - Projection::grow(0, min(150, $in['monthly']), $in['return'] - PensionDepot::STANDARD_COST_CAP, $compare['years']) : 0.0,
            'property' => $this->tab === 'property' ? Projection::property(['years' => $in['hold'], 'tax_rate' => $compare['tax_rate'] * 100, 'building_share' => 80.0] + $in + ['return' => $in['return']]) : null,
        ];
    }
}; ?>

@php
    $euro = fn (float $value, int $decimals = 0) => number_format($value, $decimals, ',', '.').' €';
    $card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-5 dark:bg-gray-800';
    $names = [
        'depot' => ['label' => __('Pension depot + fund'), 'color' => '#2a78d6', 'text' => __('Subsidised part up to 150 € a month, the rest and tax refunds in a free fund. Tied up until 65.')],
        'fund' => ['label' => __('Free fund depot'), 'color' => '#1baf7a', 'text' => __('No subsidy, but available any time and simple.')],
        'basic' => ['label' => __('Basic pension (Rürup)'), 'color' => '#eb6834', 'text' => __('High tax deduction now; only a lifelong pension later, cannot be cashed in and hardly inherited.')],
        'savings' => ['label' => __('Call money'), 'color' => '#8a8f98', 'text' => __('Safe and available any time, but hardly more than inflation.')],
    ];
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('Retirement & wealth')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
            <x-section-nav :label="__('Retirement & wealth')" :active="$tab" :groups="['' => ['compare' => ['⚖️', __('Compare')], 'depot' => ['🌱', __('Pension depot')], 'property' => ['🏢', __('Flat or fund')], 'tips' => ['💡', __('Tips')]]]" />

            @if ($tab === 'compare')
                <div class="grid items-start gap-5 lg:grid-cols-[20rem_1fr]">
                    <section class="{{ $card }}" aria-labelledby="inputs-heading">
                        <div class="flex items-center justify-between gap-2">
                            <h3 id="inputs-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Your figures') }}</h3>
                            <button type="button" wire:click="resetPlan" class="text-xs text-gray-500 underline dark:text-gray-400">{{ __('Reset') }}</button>
                        </div>
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            @foreach (['monthly' => __('Saving per month €'), 'start' => __('Already saved €'), 'birth_year' => __('Year of birth'), 'retire' => __('Retirement at'), 'gross' => __('Gross per year €'), 'children' => __('Children')] as $key => $label)
                                <x-plan-field :name="$key" :label="$label" />
                            @endforeach
                            <label class="col-span-2 flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model.live="plan.joint" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Taxed jointly with partner') }}</label>
                        </div>
                        <details class="group mt-2">
                            <summary class="flex min-h-10 cursor-pointer items-center gap-1 text-sm font-medium text-indigo-600 dark:text-indigo-400"><x-icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" stroke-width="2" /> {{ __('Return, costs and taxes') }}</summary>
                            <div class="grid grid-cols-2 gap-3 pt-2">
                                @foreach (['return' => __('Return of funds %'), 'interest' => __('Interest %'), 'inflation' => __('Inflation %'), 'rate_old' => __('Tax rate as a pensioner %'), 'cost_depot' => __('Costs pension depot %'), 'cost_fund' => __('Costs fund %'), 'cost_basic' => __('Costs basic pension %'), 'child_years' => __('Years with child benefit'), 'until' => __('Money lasts until age')] as $key => $label)
                                    <x-plan-field :name="$key" :label="$label" />
                                @endforeach
                            </div>
                        </details>
                        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Your tax rate now: about :rate %', ['rate' => number_format($compare['tax_rate'] * 100, 0, ',', '.')]) }}</p>
                    </section>

                    <div class="min-w-0 space-y-5">
                        <section class="{{ $card }}" aria-labelledby="result-heading">
                            <h3 id="result-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What you get per month after tax') }}</h3>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('From :age to :until, in today’s purchasing power. You pay in :own over :years years.', ['age' => $in['retire'], 'until' => $in['until'], 'own' => $euro($compare['own']), 'years' => $compare['years']]) }}</p>
                            @php($max = max(1, ...array_column($compare['options'], 'net_real')))
                            <ul class="mt-4 space-y-4">
                                @foreach ($compare['options'] as $option)
                                    <li wire:key="option-{{ $option['key'] }}">
                                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $names[$option['key']]['label'] }}@if ($option['best']) <span class="ms-1 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200">{{ __('highest income') }}</span>@endif</span>
                                            <span class="text-xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($option['net_real']) }}</span>
                                        </div>
                                        <div class="mt-1.5 h-2.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><div class="h-full rounded-full" style="width: {{ round($option['net_real'] / $max * 100, 1) }}%; background: {{ $names[$option['key']]['color'] }}"></div></div>
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Capital at :age: :capital (today: :real)', ['age' => $in['retire'], 'capital' => $euro($option['capital']), 'real' => $euro($option['capital_real'])]) }}@if ($option['state'] > 0) · {{ __('state adds :amount', ['amount' => $euro($option['state'])]) }}@endif</p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $names[$option['key']]['text'] }}</p>
                                    </li>
                                @endforeach
                            </ul>
                        </section>

                        <section class="{{ $card }}">
                            <h3 class="mb-3 font-semibold text-gray-900 dark:text-gray-100">{{ __('Growth until retirement') }}</h3>
                            <x-line-chart :points="array_map(fn ($point) => ['label' => __('Age :age', ['age' => $point['age']]), 'value' => $point['depot'], 'compare' => $point['fund']], $compare['series'])" :value-label="$names['depot']['label']" :compare-label="$names['fund']['label']" :height="200" />
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('The capital of the pension depot is before tax: withdrawals are fully taxed later. That is why the monthly amount after tax is the fair comparison.') }}</p>
                        </section>

                        <p class="text-xs text-gray-500 dark:text-gray-400">ℹ️ {{ __('Model calculation with a constant return, under today’s law, without health insurance contributions in old age. Not investment or tax advice.') }}</p>
                    </div>
                </div>
            @elseif ($tab === 'depot')
                <section class="rounded-2xl bg-indigo-600 p-5 text-white shadow-xs">
                    <p class="text-sm text-indigo-100">{{ __('Your subsidy per year with :amount per month', ['amount' => $euro(min(150, $in['monthly']))]) }}</p>
                    <p class="mt-1 text-3xl font-semibold tabular-nums">{{ $euro($compare['subsidy']['total']) }}</p>
                    <p class="mt-1 text-sm text-indigo-100">{{ __('Basic allowance :basic · children :children · extra tax refund :refund', ['basic' => $euro($compare['subsidy']['basic']), 'children' => $euro($compare['subsidy']['children']), 'refund' => $euro($compare['subsidy']['tax_refund'])]) }}@if ($in['age'] < 25) · {{ __('plus :bonus once', ['bonus' => $euro(200)]) }}@endif</p>
                    <button type="button" wire:click="$set('tab', 'compare')" class="mt-3 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-indigo-700">{{ __('Change my figures') }}</button>
                </section>

                <section class="{{ $card }} overflow-x-auto">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Which amount is worth it?') }}</h3>
                    <table class="mt-2 w-full text-xs sm:text-sm">
                        <thead class="text-left text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1.5 font-medium">{{ __('Per month') }}</th><th class="ps-2 text-right align-bottom font-medium">{{ __('Allowances') }}</th><th class="ps-2 text-right align-bottom font-medium">{{ __('Tax refund') }}</th><th class="ps-2 text-right align-bottom font-medium">{{ __('State adds') }}</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 tabular-nums dark:divide-gray-700">
                            @foreach ($subsidies as $row)
                                <tr class="text-gray-700 dark:text-gray-300"><td class="py-2 font-medium text-gray-900 dark:text-gray-100">{{ $euro($row['monthly']) }}</td><td class="text-right">{{ $euro($row['allowances']) }}</td><td class="text-right">{{ $euro($row['tax_refund']) }}</td><td class="text-right font-semibold text-emerald-700 dark:text-emerald-400">+{{ number_format($row['rate'] * 100, 0, ',', '.') }} %</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>

                @foreach (['how' => __('How it works'), 'steps' => __('What you have to do')] as $part => $heading)
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $heading }}</h3>
                        <ol class="mt-3 grid gap-x-6 gap-y-4 md:grid-cols-2">
                            @foreach ($info[$part] as $item)
                                <li class="flex gap-3">
                                    @if ($part === 'steps')<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-sm font-semibold text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200" aria-hidden="true">{{ $loop->iteration }}</span>@endif
                                    <div class="min-w-0"><p class="font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</p><p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $item['text'] }}</p></div>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endforeach

                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What it costs') }}</h3>
                    <p class="mt-1 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('With your figures, 1.0 % instead of 0.3 % costs a year make a difference of about :amount at retirement.', ['amount' => $euro($costGap)]) }}</p>
                    <dl class="mt-3 grid gap-4 md:grid-cols-3">
                        @foreach ($info['costs'] as $item)<div><dt class="font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</dt><dd class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $item['text'] }}</dd></div>@endforeach
                    </dl>
                </section>

                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('When and how you get to the money') }}</h3>
                    <ol class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($info['access'] as $item)
                            <li class="flex flex-col gap-1 py-3 sm:flex-row sm:gap-4">
                                <span @class(['w-24 shrink-0 text-sm font-semibold', 'text-amber-700 dark:text-amber-300' => $item['state'] === 'warn', 'text-emerald-700 dark:text-emerald-400' => $item['state'] === 'ok'])>{{ $item['when'] }}</span>
                                <div><p class="font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</p><p class="text-sm text-gray-600 dark:text-gray-300">{{ $item['text'] }}</p></div>
                            </li>
                        @endforeach
                    </ol>
                    @if ($early && $in['monthly'] >= 10)
                        <div class="mt-3 rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-900/40">
                            <p class="font-medium text-gray-900 dark:text-gray-100">{{ __('Example: cashing in after 10 years') }}</p>
                            <dl class="mt-2 space-y-1 tabular-nums text-gray-700 dark:text-gray-300">
                                @foreach ([[__('Value of the depot'), $early['value']], [__('Allowances and tax advantages back'), -$early['repay']], [__('Tax on the gains'), -$early['tax']]] as [$label, $amount])<div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd>{{ $euro($amount) }}</dd></div>@endforeach
                                <div class="flex justify-between gap-3 border-t border-gray-200 pt-1 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ __('Left for you (paid in: :own)', ['own' => $euro($early['own'])]) }}</dt><dd>{{ $euro($early['net']) }}</dd></div>
                            </dl>
                        </div>
                    @endif
                </section>

                <section class="{{ $card }} text-sm text-gray-600 dark:text-gray-300">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Sources') }}</h3>
                    <p class="mt-1">{{ __('As of :date. The law is passed; details of the products are only known once providers offer them. Before signing, check the product information sheet.', ['date' => $info['as_of']]) }}</p>
                    <ul class="mt-2 space-y-1">@foreach ($info['sources'] as $source)<li><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 underline dark:text-indigo-400">{{ $source['label'] }}</a></li>@endforeach</ul>
                </section>
            @elseif ($tab === 'property')
                <div class="grid items-start gap-5 lg:grid-cols-[20rem_1fr]">
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Flat to let') }}</h3>
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            @foreach (['price' => __('Price €'), 'equity' => __('Equity €'), 'side_costs' => __('Side costs %'), 'loan_rate' => __('Loan interest %'), 'repayment' => __('Repayment %'), 'rent' => __('Rent without utilities €'), 'costs' => __('Costs and reserve €/month'), 'rent_growth' => __('Rent rises % a year'), 'growth' => __('Value rises % a year'), 'hold' => __('Years'), 'return' => __('Return of funds %')] as $key => $label)
                                <x-plan-field :name="$key" :label="$label" />
                            @endforeach
                        </div>
                    </section>
                    <div class="space-y-5">
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('After :years years', ['years' => $in['hold']]) }}</h3>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                @foreach (['property' => [__('Flat, after debt'), $property['net_property']], 'fund' => [__('Same money in a fund'), $property['fund']]] as $key => [$label, $amount])
                                    <div @class(['rounded-xl p-4 ring-1', 'bg-emerald-50 ring-emerald-200 dark:bg-emerald-900/20 dark:ring-emerald-800' => $property['better'] === $key, 'ring-gray-200 dark:ring-gray-700' => $property['better'] !== $key])>
                                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $label }}</p><p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($amount) }}</p>
                                    </div>
                                @endforeach
                            </div>
                            <dl class="mt-4 space-y-1.5 text-sm tabular-nums text-gray-700 dark:text-gray-300">
                                @foreach ([[__('Loan'), $euro($property['loan'])], [__('Instalment per month'), $euro($property['annuity'])], [$property['first_month'] < 0 ? __('You add per month at the start, after tax') : __('Left per month at the start, after tax'), $euro(abs($property['first_month']))], [__('Value of the flat'), $euro($property['property'])], [__('Remaining debt'), $euro($property['debt'])]] as [$label, $amount])<div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-medium">{{ $amount }}</dd></div>@endforeach
                            </dl>
                            @if ($property['sale_tax'])<p class="mt-3 text-sm text-amber-700 dark:text-amber-300">⚠️ {{ __('Sold within ten years: the gain is taxed at your rate. That is included here.') }}</p>@endif
                        </section>
                        <p class="text-xs text-gray-500 dark:text-gray-400">ℹ️ {{ __('Includes 2 % depreciation on 80 % building share, tax on the rent and capital gains tax on the fund. The flat works with borrowed money: that raises gains and losses, and all of it sits in one property. For a property you own or plan, use the profitability analysis in the real estate area.') }}</p>
                    </div>
                </div>
            @else
                <div class="grid items-start gap-5 md:grid-cols-2">
                    @foreach ($info['wealth'] as $topic => $items)
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $topic }}</h3>
                            <ul class="mt-3 space-y-3">@foreach ($items as $item)<li><p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</p><p class="text-sm text-gray-600 dark:text-gray-300">{{ $item['text'] }}</p></li>@endforeach</ul>
                        </section>
                    @endforeach
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('provision.index', ['tab' => 'retirement']) }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg bg-white px-4 text-sm font-medium text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200">{{ __('Calculate my pension gap') }}</a>
                    <a href="{{ route('knowledge.index') }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg bg-white px-4 text-sm font-medium text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200">{{ __('More money knowledge') }}</a>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">ℹ️ {{ __('General rules of thumb, no investment advice.') }}</p>
            @endif
        </div>
    </div>
</div>
