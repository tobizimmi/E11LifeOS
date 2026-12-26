{{-- Figures to type into WISO, ELSTER …: a tap copies the amount ($rows of TaxFillIn). --}}
<ul class="divide-y divide-gray-100 dark:divide-gray-700">
    @foreach ($rows as $row)
        <li class="flex items-center gap-3 py-2 text-sm" x-data="{ copied: false }">
            <span class="w-20 shrink-0 text-xs text-gray-600 dark:text-gray-400"><span class="block">{{ __('Line :line', ['line' => $row['line']]) }}</span>@if ($row['code'] !== '')<span class="block">{{ __('Code :code', ['code' => $row['code']]) }}</span>@endif</span>
            <span class="min-w-0 flex-1 break-words text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span>
            <button type="button" x-on:click="navigator.clipboard?.writeText(@js($row['text'])).then(() => { copied = true; setTimeout(() => copied = false, 1500) })" class="min-h-10 shrink-0 rounded-lg px-3 font-semibold tabular-nums text-gray-900 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-100 dark:ring-gray-600 dark:hover:bg-gray-700" aria-label="{{ __('Copy :amount', ['amount' => $row['text']]) }}"><span x-show="! copied">{{ $row['text'] }}</span><span x-show="copied" x-cloak>✓ {{ __('Copied') }}</span></button>
        </li>
    @endforeach
</ul>
