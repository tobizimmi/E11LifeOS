<h3 class="{{ $heading }}">{{ __('Composition') }}</h3>
@if ($slices === [])
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Nothing entered yet.') }}</p>
@else
    <div class="mt-4 flex h-4 gap-0.5 overflow-hidden rounded-full" role="img" aria-label="{{ collect($slices)->map(fn (array $slice) => $slice['label'].' '.number_format($slice['percent'], 0, ',', '.').' %')->implode(', ') }}">
        @foreach ($slices as $slice)
            <span class="h-full" style="width: {{ $slice['percent'] }}%; background: var(--slice-{{ $slice['key'] }})" title="{{ $slice['label'] }}: {{ $euro($slice['value']) }}"></span>
        @endforeach
    </div>
    <ul class="mt-3 {{ $line }}">
        @foreach ($slices as $slice)
            <li class="flex items-center gap-2 py-2"><span class="h-2.5 w-2.5 shrink-0 rounded-sm" style="background: var(--slice-{{ $slice['key'] }})"></span><span class="min-w-0 flex-1 text-gray-700 dark:text-gray-300">{{ $slice['label'] }}</span><span class="w-12 text-right tabular-nums {{ $muted }}">{{ number_format($slice['percent'], 0, ',', '.') }} %</span><span class="w-24 text-right font-medium {{ $strong }}">{{ $euro($slice['value']) }}</span></li>
        @endforeach
        @if ($liabilities > 0)
            <li class="flex items-center gap-2 py-2"><span class="h-2.5 w-2.5 shrink-0"></span><span class="min-w-0 flex-1 text-gray-700 dark:text-gray-300">{{ __('Debts') }}</span><span class="w-24 text-right font-medium {{ $strong }}">{{ $euro(-$liabilities) }}</span></li>
        @endif
    </ul>
@endif
