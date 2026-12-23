<h3 class="{{ $heading }}">{{ __('Upcoming debits') }}</h3>
@if ($payments !== [])<p class="mt-1 text-sm {{ $muted }}">{{ __(':amount in the next 30 days', ['amount' => $euro(array_sum(array_column($payments, 'amount')))]) }}</p>@endif
<ul class="mt-2 {{ $line }}">
    @forelse (array_slice($payments, 0, 8) as $payment)
        <li class="flex gap-3 py-2"><span class="w-12 shrink-0 tabular-nums {{ $muted }}">{{ $payment['date']->format('d.m.') }}</span><span class="min-w-0 flex-1 break-words text-gray-800 dark:text-gray-200">{{ $payment['name'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($payment['amount'], 2) }}</span></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('No regular debits recognised yet.') }}</li>
    @endforelse
</ul>
