<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Latest bookings') }}</h3><a href="{{ route('finance.index', ['tab' => 'transactions']) }}" wire:navigate class="{{ $more }}">{{ __('All bookings') }}</a></div>
<ul class="mt-2 {{ $line }}">
    @forelse ($bookings as $booking)
        <li class="flex gap-3 py-2"><span class="w-12 shrink-0 tabular-nums {{ $muted }}">{{ $booking->booked_on->format('d.m.') }}</span><span class="min-w-0 flex-1 text-gray-800 dark:text-gray-200"><span class="block break-words">{{ $booking->counterparty ?: ($booking->purpose ?: '–') }}</span><span class="block text-xs {{ $muted }}">{{ \App\Support\Finance\FinanceCategories::label((string) $booking->category) }}</span></span><span class="shrink-0 {{ $strong }}">{{ $euro($booking->amount, 2) }}</span></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('No bookings found.') }}</li>
    @endforelse
</ul>
