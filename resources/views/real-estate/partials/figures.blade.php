{{-- Key figures of a let property ($figures: EstateFigures::of()). --}}
@php($percent = fn (?float $value) => $value === null ? null : number_format($value, 1, ',', '.').' %')
<x-detail-section :title="__('Key figures')" :hint="__(':amount a month after tax', ['amount' => ($figures['after_tax'] > 0 ? '+' : '').$euro($figures['after_tax'])])" open>
    <dl class="space-y-1.5 text-sm">
        @foreach ([[__('Cold rent'), $figures['rent']], [__('Costs you bear'), -$figures['costs']], [__('Loan instalments'), -$figures['loans']], [__('Tax, about'), -$figures['tax']]] as [$name, $amount])
            <div class="flex justify-between gap-4"><dt class="text-gray-600 dark:text-gray-300">{{ $name }}</dt><dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-gray-100">{{ ! $loop->first && $amount > 0 ? '+' : '' }}{{ $euro($amount) }}</dd></div>
        @endforeach
        <div class="flex justify-between gap-4 border-t border-gray-100 pt-1.5 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ __('Left per month') }}</dt><dd class="whitespace-nowrap tabular-nums">{{ $euro($figures['after_tax']) }}</dd></div>
    </dl>
    @if ($figures['tax'] > 0)<p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Put about :amount a month aside for the tax.', ['amount' => $euro($figures['tax'])]) }}</p>@endif
    <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 border-t border-gray-100 pt-4 text-sm sm:grid-cols-4 dark:border-gray-700">
        @foreach (array_filter([
            __('Gross yield') => $percent($figures['gross_yield']),
            __('Net yield') => $percent($figures['net_yield']),
            __('Yield on your equity') => $percent($figures['equity_yield']),
            __('Purchase and renovation per m²') => $figures['price_per_sqm'] ? $euro($figures['price_per_sqm']) : null,
            __('Value') => $euro($figures['value']),
            __('Debt') => $euro($figures['debt']),
            __('Yours of it') => $euro($figures['own']),
            __('Debt-free in') => $figures['debt_free_on'] ? \Illuminate\Support\Carbon::parse($figures['debt_free_on'])->format('m/Y') : null,
        ]) as $name => $value)
            <div class="min-w-0"><dt class="text-xs text-gray-600 dark:text-gray-400">{{ $name }}</dt><dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $value }}</dd></div>
        @endforeach
    </dl>
    <p class="mt-3 text-xs text-gray-600 dark:text-gray-400">{{ __('Gross: cold rent to the purchase price. Net: rent less your costs to everything you spent. Equity: what is left after tax to your own money. The tax is an estimate.') }}</p>
</x-detail-section>
