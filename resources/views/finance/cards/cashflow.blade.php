<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Income and expenses') }}</h3>@if ($may('cashflow'))<a href="{{ route('cashflow.index') }}" wire:navigate class="{{ $more }}">{{ __('Analysis') }}</a>@endif</div>
@if ($income <= 0 && $expenses <= 0)
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Connect a bank account or import bookings, then your income and expenses show up here.') }}</p>
@else
    @php($peak = max(1, collect($months)->flatMap(fn (array $month) => [$month['income'], $month['expenses']])->max() ?? 1))
    <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
        @foreach ([__('Total income') => $euro($income), __('Expenses') => $euro($expenses), __('Left over') => $signed($left)] as $term => $value)
            <div class="min-w-0"><dt class="{{ $muted }}">{{ $term }}</dt><dd class="text-base font-semibold sm:text-lg {{ $strong }}">{{ $value }}</dd></div>
        @endforeach
    </dl>
    <p class="mt-1 text-xs {{ $muted }}">{{ __('Average per month') }}@if ($rate !== null) · {{ __('Savings rate') }} {{ number_format($rate, 0, ',', '.') }} %@endif</p>
    @if (count($months) > 1)
        <div class="mt-4 flex h-28 items-end gap-2">
            @foreach ($months as $month)
                <div class="flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $month['label'] }}: {{ __('Total income') }} {{ $euro($month['income']) }}, {{ __('Expenses') }} {{ $euro($month['expenses']) }}">
                    <div class="flex flex-1 items-end justify-center gap-0.5">
                        <span class="w-3 rounded-t" style="height: {{ max(1, $month['income'] / $peak * 100) }}%; background: var(--flow-in)"></span>
                        <span class="w-3 rounded-t" style="height: {{ max(1, $month['expenses'] / $peak * 100) }}%; background: var(--flow-out)"></span>
                    </div>
                    <span class="mt-1 whitespace-nowrap text-center text-[0.6875rem] {{ $muted }}">{{ $month['label'] }}</span>
                </div>
            @endforeach
        </div>
        <p class="mt-2 flex gap-4 text-xs text-gray-600 dark:text-gray-300"><span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm" style="background: var(--flow-in)"></span>{{ __('Total income') }}</span><span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm" style="background: var(--flow-out)"></span>{{ __('Expenses') }}</span></p>
    @endif
    @if ($limited)<p class="mt-2 text-xs {{ $muted }}">{{ __('Only the chosen accounts and categories.') }}</p>@endif
@endif
