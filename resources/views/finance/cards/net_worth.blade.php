<div class="flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0">
        <h3 class="text-sm {{ $muted }}">{{ $liabilities > 0 && $assets > 0 ? __('Net worth') : ($assets > 0 || $liabilities <= 0 ? __('Wealth') : __('Debts')) }}</h3>
        <p class="mt-1 text-3xl font-semibold tracking-tight tabular-nums text-gray-900 sm:text-4xl dark:text-gray-100">{{ $euro($assets <= 0 && $liabilities > 0 ? $liabilities : $net) }}</p>
        <p class="mt-1 flex flex-wrap gap-x-4 text-sm text-gray-600 dark:text-gray-300">
            @if ($change_month !== null)<span>{{ $signed($change_month) }} {{ __('in 30 days') }}</span>@endif
            @if ($change_year !== null)<span>{{ $signed($change_year) }} {{ __('in a year') }}</span>@endif
        </p>
    </div>
    <div class="flex rounded-lg bg-gray-100 p-0.5 text-sm dark:bg-gray-700" role="group" aria-label="{{ __('Period') }}">
        @foreach (['1m' => __('30 days'), '3m' => __('3 months'), '1y' => __('1 year'), 'all' => __('All')] as $key => $text)
            <button type="button" wire:click="setRange('{{ $key }}')" aria-pressed="{{ $dashboard->range === $key ? 'true' : 'false' }}" @class(['whitespace-nowrap rounded-md px-3 py-1.5', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-900 dark:text-gray-100' => $dashboard->range === $key, 'text-gray-600 dark:text-gray-300' => $dashboard->range !== $key])>{{ $text }}</button>
        @endforeach
    </div>
</div>
<div class="mt-4"><x-line-chart :points="$points" :value-label="__('Wealth')" :height="190" /></div>
@if ($ranges[$dashboard->range]['since'] ?? null)
    <p class="mt-2 text-xs {{ $muted }}">{{ __('Your history starts on :date.', ['date' => $ranges[$dashboard->range]['since']]) }}</p>
@endif
