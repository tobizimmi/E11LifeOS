<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('This month') }}</h3><a href="{{ route('finance.index', ['tab' => 'forecast']) }}" wire:navigate class="{{ $more }}">{{ __('Forecast') }}</a></div>
@if (! $month)
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Connect a bank account or import bookings, then your income and expenses show up here.') }}</p>
@else
    <p class="mt-3 text-sm {{ $muted }}">{{ $month['free'] >= 0 ? __('Still free to spend') : __('Over your income') }}</p>
    <p class="text-3xl font-semibold {{ $strong }}">{{ $euro(abs($month['free'])) }}</p>
    @if ($month['free'] > 0)<p class="text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':amount a day for :count more day|:amount a day for :count more days', $month['days_left'], ['amount' => $euro($month['per_day'])]) }}</p>@endif
    @php($share = $month['income_expected'] > 0 ? min(100, $month['spent'] / $month['income_expected'] * 100) : 100)
    @php($fixed = $month['income_expected'] > 0 ? min(100 - $share, $month['fixed_left'] / $month['income_expected'] * 100) : 0)
    <div class="mt-4 flex h-3 gap-0.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="h-full" style="width: {{ round($share, 1) }}%; background: var(--flow-out)"></span><span class="h-full opacity-50" style="width: {{ round($fixed, 1) }}%; background: var(--flow-out)"></span></div>
    <dl class="mt-3 {{ $line }}">
        <div class="flex justify-between gap-3 py-1.5"><dt class="text-gray-700 dark:text-gray-300">{{ __('Income expected') }}</dt><dd class="{{ $strong }}">{{ $euro($month['income_expected']) }}</dd></div>
        <div class="flex justify-between gap-3 py-1.5"><dt class="text-gray-700 dark:text-gray-300">{{ __('Spent so far') }}</dt><dd class="{{ $strong }}">{{ $euro($month['spent']) }}</dd></div>
        <div class="flex justify-between gap-3 py-1.5"><dt class="text-gray-700 dark:text-gray-300">{{ __('Fixed debits still to come') }}</dt><dd class="{{ $strong }}">{{ $euro($month['fixed_left']) }}</dd></div>
        <div class="flex justify-between gap-3 py-1.5"><dt class="text-gray-700 dark:text-gray-300">{{ __('Usually spent by today') }}</dt><dd class="{{ $strong }}">{{ $euro($month['usual_until_today']) }}</dd></div>
    </dl>
@endif
