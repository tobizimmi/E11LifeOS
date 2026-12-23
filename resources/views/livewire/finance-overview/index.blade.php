<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Finance\FinanceOverview;
use App\Support\Modules\ModuleAccess;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * All finances at a glance, portfolio included; every card leads to its area.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url]
    public string $range = '1y';

    public function with(FinanceOverview $overview): array
    {
        $user = $this->currentUser();
        $this->range = array_key_exists($this->range, FinanceOverview::RANGES) ? $this->range : '1y';

        return [
            'overview' => $overview->for($user, $this->range),
            'may' => fn (string $module): bool => ModuleAccess::allows($user, $module),
        ];
    }
}; ?>

@php
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $euro = fn (?float $value, int $decimals = 0) => $value === null ? '–' : number_format($value, $decimals, ',', '.').' €';
    $signed = fn (float $value) => ($value >= 0 ? '+' : '−').number_format(abs($value), 0, ',', '.').' €';
    $worth = $overview['net_worth'];
    $flow = $overview['cashflow'];
    $portfolio = $overview['portfolio'];
    $financing = $overview['financing'];
    $insurance = $overview['insurance'];
    $peak = max(1, collect($flow['months'])->flatMap(fn (array $month) => [$month['income'], $month['expenses']])->max() ?? 1);
    $light = ['good' => ['✓', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200', __('good')], 'fair' => ['!', 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100', __('could be better')], 'bad' => ['✕', 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200', __('act')]];
    $heading = 'font-semibold text-gray-900 dark:text-gray-100';
    $more = 'text-sm text-indigo-600 hover:underline dark:text-indigo-400';
@endphp

<div class="finance-overview">
    <style>
        .finance-overview { --slice-accounts: #2a78d6; --slice-portfolio: #1baf7a; --slice-real_estate: #eda100; --slice-other_assets: #4a3aa7; --flow-in: #2a78d6; --flow-out: #eb6834; }
        @media (prefers-color-scheme: dark) { :root:where(:not([data-theme="light"])) .finance-overview { --slice-accounts: #3987e5; --slice-portfolio: #199e70; --slice-real_estate: #c98500; --slice-other_assets: #9085e9; --flow-in: #3987e5; --flow-out: #d95926; } }
        :root[data-theme="dark"] .finance-overview { --slice-accounts: #3987e5; --slice-portfolio: #199e70; --slice-real_estate: #c98500; --slice-other_assets: #9085e9; --flow-in: #3987e5; --flow-out: #d95926; }
    </style>

    <x-slot name="header">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Total finances') }}</h2>
            <a href="{{ route('finance-reports.index') }}" wire:navigate class="shrink-0 rounded-md bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-500">📊 {{ __('Reports') }}</a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-6xl space-y-5 px-4 sm:px-6 lg:px-8">
            {{-- Net worth --}}
            <section class="{{ $card }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Net worth') }}</p>
                        <p class="mt-1 text-4xl font-semibold tracking-tight tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($worth['net']) }}</p>
                        <p class="mt-1 flex flex-wrap gap-x-4 text-sm text-gray-600 dark:text-gray-300">
                            @if ($worth['change_month'] !== null)<span>{{ $signed($worth['change_month']) }} {{ __('in 30 days') }}</span>@endif
                            @if ($worth['change_year'] !== null)<span>{{ $signed($worth['change_year']) }} {{ __('in a year') }}</span>@endif
                        </p>
                    </div>
                    <div class="flex rounded-lg bg-gray-100 p-0.5 text-sm dark:bg-gray-700" role="group" aria-label="{{ __('Period') }}">
                        @foreach (['3m' => __('3 months'), '1y' => __('1 year'), 'all' => __('All')] as $key => $text)
                            <button type="button" wire:click="$set('range', '{{ $key }}')" aria-pressed="{{ $range === $key ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1.5 pointer-coarse:min-h-11', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-900 dark:text-gray-100' => $range === $key, 'text-gray-600 dark:text-gray-300' => $range !== $key])>{{ $text }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="mt-4"><x-line-chart :points="$worth['points']" :value-label="__('Net worth')" :height="190" /></div>

                @if ($overview['slices'] !== [])
                    <div class="mt-5 flex h-4 gap-0.5 overflow-hidden rounded-full" role="img" aria-label="{{ collect($overview['slices'])->map(fn (array $slice) => $slice['label'].' '.number_format($slice['percent'], 0, ',', '.').' %')->implode(', ') }}">
                        @foreach ($overview['slices'] as $slice)
                            <span class="h-full" style="width: {{ $slice['percent'] }}%; background: var(--slice-{{ $slice['key'] }})" title="{{ $slice['label'] }}: {{ $euro($slice['value']) }}"></span>
                        @endforeach
                    </div>
                @endif
                <dl class="mt-3 grid grid-cols-2 gap-3 text-sm lg:grid-cols-5">
                    @foreach ($overview['slices'] as $slice)
                        <div><dt class="flex items-center gap-1.5 text-gray-600 dark:text-gray-300"><span class="h-2.5 w-2.5 shrink-0 rounded-sm" style="background: var(--slice-{{ $slice['key'] }})"></span>{{ $slice['label'] }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($slice['value']) }} <span class="font-normal text-gray-500 dark:text-gray-400">{{ number_format($slice['percent'], 0, ',', '.') }} %</span></dd></div>
                    @endforeach
                    <div><dt class="text-gray-600 dark:text-gray-300">{{ __('Debts') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $worth['liabilities'] > 0 ? '−' : '' }}{{ $euro($worth['liabilities']) }}</dd></div>
                </dl>
                @if ($may('net_worth'))<a href="{{ route('net-worth.index') }}" wire:navigate class="mt-3 inline-block {{ $more }}">{{ __('Details and entries') }}</a>@endif
            </section>

            {{-- Checks --}}
            <section class="{{ $card }}">
                <h3 class="{{ $heading }}">{{ __('How healthy are your finances?') }}</h3>
                <ul class="mt-3 grid gap-x-6 gap-y-3 md:grid-cols-2">
                    @foreach ($overview['checks'] as $check)
                        <li class="flex gap-3">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-sm font-bold {{ $light[$check['status']][1] }}" role="img" aria-label="{{ $light[$check['status']][2] }}">{{ $light[$check['status']][0] }}</span>
                            <span class="min-w-0 text-sm"><span class="font-medium text-gray-900 dark:text-gray-100">{{ $check['label'] }}: {{ $check['value'] }}</span><span class="block text-gray-500 dark:text-gray-400">{{ $check['text'] }}</span></span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <div class="grid items-start gap-5 lg:grid-cols-2">
                {{-- Cash flow --}}
                <section class="{{ $card }}">
                    <div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Income and expenses') }}</h3>@if ($may('cashflow'))<a href="{{ route('cashflow.index') }}" wire:navigate class="{{ $more }}">{{ __('Analysis') }}</a>@endif</div>
                    @if ($flow['has_data'])
                        <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
                            <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Total income') }}</dt><dd class="text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($flow['income']) }}</dd></div>
                            <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Expenses') }}</dt><dd class="text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($flow['expenses']) }}</dd></div>
                            <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Left over') }}</dt><dd class="text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $signed($flow['left']) }}</dd></div>
                        </dl>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Average per month') }}@if ($flow['rate'] !== null) · {{ __('Savings rate') }} {{ number_format($flow['rate'], 0, ',', '.') }} %@endif</p>
                        @if (count($flow['months']) > 1)
                            <div class="mt-4 flex items-end gap-3" style="height: 7rem">
                                @foreach ($flow['months'] as $month)
                                    <div class="flex h-full flex-1 flex-col justify-end" title="{{ $month['label'] }}: {{ __('Total income') }} {{ $euro($month['income']) }}, {{ __('Expenses') }} {{ $euro($month['expenses']) }}">
                                        <div class="flex flex-1 items-end justify-center gap-0.5">
                                            <span class="w-3 rounded-t" style="height: {{ max(1, $month['income'] / $peak * 100) }}%; background: var(--flow-in)"></span>
                                            <span class="w-3 rounded-t" style="height: {{ max(1, $month['expenses'] / $peak * 100) }}%; background: var(--flow-out)"></span>
                                        </div>
                                        <span class="mt-1 text-center text-[11px] text-gray-500 dark:text-gray-400">{{ $month['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                            <p class="mt-2 flex gap-4 text-xs text-gray-600 dark:text-gray-300"><span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm" style="background: var(--flow-in)"></span>{{ __('Total income') }}</span><span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm" style="background: var(--flow-out)"></span>{{ __('Expenses') }}</span></p>
                        @endif
                    @else
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Connect a bank account or import bookings, then your income and expenses show up here.') }}</p>
                    @endif
                </section>

                {{-- Portfolio --}}
                @if ($portfolio)
                    <section class="{{ $card }}">
                        <div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Portfolio') }}</h3><a href="{{ route('portfolio.index') }}" wire:navigate class="{{ $more }}">{{ __('To the portfolio') }}</a></div>
                        <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($portfolio['value']) }}</p>
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $signed($portfolio['gain']) }} {{ __('since purchase') }}@if ($portfolio['gain_percent'] !== null) ({{ number_format($portfolio['gain_percent'], 1, ',', '.') }} %)@endif · {{ $signed($portfolio['day_change']) }} {{ __('last trading day') }}</p>
                        @if (count($portfolio['points']) > 1)<div class="mt-3"><x-line-chart :points="$portfolio['points']" :value-label="__('Portfolio')" :height="100" /></div>@endif
                        <ul class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                            @foreach ($portfolio['top'] as $position)
                                <li class="flex justify-between gap-3 py-1.5"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $position['name'] }} <span class="text-gray-500 dark:text-gray-400">{{ number_format($position['weight'], 0, ',', '.') }} %</span></span><span class="shrink-0 text-right tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($position['value']) }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $signed($position['gain']) }}</span></span></li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{-- Loans and leasing --}}
                @if ($may('financing'))
                    <section class="{{ $card }}">
                        <div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Loans & leasing') }}</h3><a href="{{ route('financing.index') }}" wire:navigate class="{{ $more }}">{{ __('Manage') }}</a></div>
                        @if ($financing['debt'] > 0 || $financing['leasing']->isNotEmpty())
                            <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
                                <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Debt today') }}</dt><dd class="text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($financing['debt']) }}</dd></div>
                                <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Per month') }}</dt><dd class="text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($financing['monthly'] + $financing['leasing_monthly']) }}</dd></div>
                                <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Debt-free') }}</dt><dd class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $financing['debt_free_on']?->translatedFormat('M Y') ?? '–' }}</dd></div>
                            </dl>
                            <ul class="mt-3 space-y-2 text-sm">
                                @foreach ([...$financing['loans'], ...$financing['leasing']] as $contract)
                                    <li><span class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $contract->icon() }} {{ $contract->name }}</span><span class="shrink-0 tabular-nums text-gray-600 dark:text-gray-300">{{ $contract->isLeasing() ? $euro($contract->monthly_rate).' / '.__('month') : $euro($contract->remainingDebt()) }}</span></span><span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full bg-emerald-500" style="width: {{ $contract->progress() }}%"></span></span></li>
                                @endforeach
                                @foreach ($financing['property'] as $loan)
                                    <li class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">🏠 {{ $loan['label'] }}</span><span class="shrink-0 tabular-nums text-gray-600 dark:text-gray-300">{{ $euro($loan['debt']) }}</span></li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No loans or leasing contracts yet.') }}</p>
                        @endif
                    </section>
                @endif

                {{-- Insurances and fixed costs --}}
                <section class="{{ $card }}">
                    <div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Fixed costs') }}</h3>@if ($may('contracts'))<a href="{{ route('contracts.index') }}" wire:navigate class="{{ $more }}">{{ __('Contracts') }}</a>@endif</div>
                    <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['fixed_costs']) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">/ {{ __('month') }}</span></p>
                    <dl class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">@if ($may('insurance'))<a href="{{ route('insurance.index') }}" wire:navigate class="hover:underline">🛡️ {{ __('Insurances') }} ({{ count($insurance['rows']) }})</a>@else🛡️ {{ __('Insurances') }}@endif</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($insurance['monthly']) }}</dd></div>
                        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">📄 {{ __('Other contracts') }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro(max(0, $overview['contracts']['monthly'] - $insurance['monthly'])) }}</dd></div>
                        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">💳 {{ __('Loans & leasing') }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($financing['monthly'] + $financing['leasing_monthly']) }}</dd></div>
                    </dl>
                </section>

                {{-- Deadlines --}}
                <section class="{{ $card }}">
                    <h3 class="{{ $heading }}">{{ __('Next deadlines') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @forelse ($overview['dates'] as $date)
                            <li><a href="{{ $date['url'] }}" wire:navigate class="flex justify-between gap-3 py-2 hover:underline"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $date['icon'] }} {{ $date['title'] }}</span><span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $date['date']->format('d.m.Y') }}</span></a></li>
                        @empty
                            <li class="py-2 text-gray-500 dark:text-gray-400">{{ __('Nothing due in the next six months.') }}</li>
                        @endforelse
                    </ul>
                </section>

                {{-- Goals and budgets --}}
                @if ($overview['goals']->isNotEmpty())
                    <section class="{{ $card }}">
                        <h3 class="{{ $heading }}">{{ __('Savings goals') }}</h3>
                        <ul class="mt-3 space-y-3 text-sm">
                            @foreach ($overview['goals'] as $goal)
                                <li><span class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $goal->icon }} {{ $goal->name }}</span><span class="shrink-0 tabular-nums text-gray-600 dark:text-gray-300">{{ $euro($goal->savedSoFar()) }} / {{ $euro($goal->target_amount) }}</span></span><span class="mt-1 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full bg-indigo-500" style="width: {{ $goal->progress() }}%"></span></span></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if ($overview['budgets'] !== [])
                    <section class="{{ $card }}">
                        <div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Budgets this month') }}</h3><a href="{{ route('finance.index') }}" wire:navigate class="{{ $more }}">{{ __('Finances') }}</a></div>
                        <ul class="mt-3 space-y-3 text-sm">
                            @foreach ($overview['budgets'] as $budget)
                                <li><span class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $budget['icon'] }} {{ $budget['label'] }}</span><span class="shrink-0 tabular-nums text-gray-600 dark:text-gray-300">{{ $euro($budget['spent']) }} / {{ $euro($budget['available']) }}</span></span><span class="mt-1 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span @class(['block h-full rounded-full', 'bg-rose-500' => $budget['percent'] >= 100, 'bg-amber-500' => $budget['percent'] >= 80 && $budget['percent'] < 100, 'bg-emerald-500' => $budget['percent'] < 80]) style="width: {{ min(100, $budget['percent']) }}%"></span></span></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            </div>
        </div>
    </div>
</div>
