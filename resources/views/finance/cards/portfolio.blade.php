<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Portfolio') }}</h3><a href="{{ route('portfolio.index') }}" wire:navigate class="{{ $more }}">{{ __('To the portfolio') }}</a></div>
@if (! $portfolio)
    <p class="mt-2 text-sm {{ $muted }}">{{ __('No positions in the portfolio.') }}</p>
@else
    <p class="mt-2 text-2xl font-semibold {{ $strong }}">{{ $euro($portfolio['value']) }}</p>
    <p class="flex flex-wrap gap-x-4 text-sm text-gray-600 dark:text-gray-300"><span>{{ $signed($portfolio['gain']) }} {{ __('since purchase') }}@if ($portfolio['gain_percent'] !== null) ({{ number_format($portfolio['gain_percent'], 1, ',', '.') }} %)@endif</span><span>{{ $signed($portfolio['day_change']) }} {{ __('last trading day') }}</span></p>
    @if (count($portfolio['points']) > 1)<div class="mt-3"><x-line-chart :points="$portfolio['points']" :value-label="__('Portfolio')" :height="100" /></div>@endif
    <ul class="mt-3 {{ $line }}">
        @foreach ($portfolio['top'] as $position)
            <li class="flex justify-between gap-3 py-1.5"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $position['name'] }} <span class="{{ $muted }}">{{ number_format($position['weight'], 0, ',', '.') }} %</span></span><span class="shrink-0 text-right {{ $strong }}">{{ $euro($position['value']) }}<span class="block text-xs {{ $muted }}">{{ $signed($position['gain']) }}</span></span></li>
        @endforeach
    </ul>
@endif
