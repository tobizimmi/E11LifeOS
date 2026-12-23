<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Tax :year', ['year' => $year]) }}</h3><a href="{{ route('finance.index', ['tab' => 'tax', 'taxyear' => $year]) }}" wire:navigate class="{{ $more }}">{{ __('Tax overview') }}</a></div>
<p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':count booking marked|:count bookings marked', $marked) }}@if ($missing > 0) · {{ trans_choice(':count without a document|:count without a document', $missing) }}@endif</p>
@if ($suggestions !== [])
    <p class="mt-3 text-sm font-medium text-gray-900 dark:text-gray-100">{{ trans_choice(':count booking may be tax-relevant|:count bookings may be tax-relevant', $open) }}</p>
    <ul class="{{ $line }}">
        @foreach ($suggestions as $row)
            <li wire:key="tax-hint-{{ $row['transaction']->id }}" class="py-2">
                <span class="flex justify-between gap-3"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $row['transaction']->counterparty ?: $row['transaction']->purpose }} <span class="{{ $muted }}">{{ $row['transaction']->booked_on->format('d.m.') }}</span></span><span class="shrink-0 {{ $strong }}">{{ $euro($row['transaction']->amount, 2) }}</span></span>
                <span class="mt-1.5 flex flex-wrap gap-2">
                    <button type="button" wire:click="markTax({{ $row['transaction']->id }}, '{{ $row['category'] }}')" class="rounded-md bg-indigo-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">✓ {{ $taxCategories[$row['category']]['label'] }}</button>
                    <button type="button" wire:click="markTax({{ $row['transaction']->id }}, '')" class="rounded-md px-2.5 py-1.5 text-xs text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">{{ __('Not relevant') }}</button>
                </span>
            </li>
        @endforeach
    </ul>
@else
    <p class="mt-3 text-sm {{ $muted }}">{{ __('No new tax-relevant bookings found.') }}</p>
@endif
