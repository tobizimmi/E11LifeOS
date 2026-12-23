<h3 class="{{ $heading }}">{{ __('All positions') }}</h3>
<ul class="mt-2 {{ $line }}">
    @forelse ($portfolio['positions'] ?? [] as $position)
        <li class="py-2"><span class="flex justify-between gap-3"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $position['name'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($position['value']) }}</span></span><span class="flex justify-between gap-3 text-xs {{ $muted }}"><span>{{ number_format($position['weight'], 1, ',', '.') }} %</span><span class="tabular-nums">{{ $signed($position['gain']) }}</span></span></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('No positions in the portfolio.') }}</li>
    @endforelse
</ul>
