<h3 class="{{ $heading }}">{{ __('Largest payees') }} <span class="text-sm font-normal {{ $muted }}">{{ __('This month') }}</span></h3>
<ul class="mt-2 {{ $line }}">
    @forelse ($month['payees'] ?? [] as $payee)
        <li class="flex justify-between gap-3 py-2"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $payee['name'] }}@if ($payee['count'] > 1) <span class="{{ $muted }}">{{ $payee['count'] }}×</span>@endif</span><span class="shrink-0 {{ $strong }}">{{ $euro($payee['amount'], 2) }}</span></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('No expenses this month yet.') }}</li>
    @endforelse
</ul>
