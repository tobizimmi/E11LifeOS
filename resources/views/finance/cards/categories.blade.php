<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Expenses by category') }}</h3><a href="{{ route('finance.index') }}" wire:navigate class="{{ $more }}">{{ __('Finances') }}</a></div>
@php($rows = array_slice($month['categories'] ?? [], 0, $wide ? 12 : 8))
@php($peak = max(1, collect($rows)->flatMap(fn (array $row) => [$row['amount'], $row['usual']])->max() ?? 1))
@if ($rows === [])
    <p class="mt-2 text-sm {{ $muted }}">{{ __('No expenses this month yet.') }}</p>
@else
    <ul @class(['mt-3 grid gap-x-8 gap-y-3 text-sm', 'md:grid-cols-2' => $wide])>
        @foreach ($rows as $row)
            <li><a href="{{ route('finance.index', ['tab' => 'transactions', 'category' => $row['key']]) }}" wire:navigate class="block">
                <span class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $row['icon'] }} {{ $row['label'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($row['amount']) }}</span></span>
                <span class="relative mt-1 block h-2 rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full" style="width: {{ round($row['amount'] / $peak * 100, 1) }}%; background: var(--flow-out)"></span>@if ($row['usual'] > 0)<span class="absolute -top-0.5 h-3 w-0.5 bg-gray-800 dark:bg-gray-100" style="left: {{ round(min(99.5, $row['usual'] / $peak * 100), 1) }}%" title="{{ __('usual: :amount', ['amount' => $euro($row['usual'])]) }}"></span>@endif</span>
            </a></li>
        @endforeach
    </ul>
    <p class="mt-3 text-xs {{ $muted }}">{{ __('Bar: this month. Line: usual for a whole month.') }}</p>
@endif
