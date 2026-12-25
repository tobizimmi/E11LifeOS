{{-- What is free until the next salary ($until from UntilSalary, $euro); used by the dashboard card and the forecast. --}}
@php($salaryDay = \Illuminate\Support\Carbon::parse($until['date']))
<p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $until['free'] >= 0 ? __('Free until :date', ['date' => $salaryDay->translatedFormat('l, j. F')]) : __('Short until :date', ['date' => $salaryDay->translatedFormat('l, j. F')]) }}</p>
<p @class(['text-3xl font-semibold tabular-nums', 'text-gray-900 dark:text-gray-100' => $until['free'] >= 0, 'text-amber-700 dark:text-amber-300' => $until['free'] < 0])>{{ $euro(abs($until['free']), 0) }}</p>
@if ($until['free'] > 0)
    <p class="text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':amount a day for :count day|:amount a day for :count days', $until['days'], ['amount' => $euro($until['per_day'], 0)]) }}@if ($until['usual_per_day'] > 0), {{ __('usually you spend :amount', ['amount' => $euro($until['usual_per_day'], 0)]) }}@endif</p>
@endif
<dl class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
    @foreach (array_filter([[__('On the accounts now'), $until['balance']], [__('Other income before'), $until['income']], [__('Debits before the salary'), -$until['fixed']]], fn ($row) => abs($row[1]) >= 0.005) as [$label, $value])
        <div class="flex justify-between gap-3 py-1.5"><dt class="text-gray-700 dark:text-gray-300">{{ $label }}</dt><dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($value, 0) }}</dd></div>
    @endforeach
</dl>
@if ($until['payments'] !== [])
    <details class="mt-1 text-sm">
        <summary class="min-h-9 cursor-pointer py-2 text-indigo-700 dark:text-indigo-300">{{ trans_choice(':count debit until then|:count debits until then', count($until['payments'])) }}</summary>
        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($until['payments'] as $payment)
                <li class="flex gap-3 py-1.5"><span class="w-12 shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($payment['date'])->format('d.m.') }}</span><span class="min-w-0 flex-1 break-words text-gray-800 dark:text-gray-200">{{ $payment['name'] }}</span><span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($payment['amount'], 2) }}</span></li>
            @endforeach
        </ul>
    </details>
@endif
<p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Worked out from your regular bookings on :accounts.', ['accounts' => implode(', ', $until['accounts'])]) }}</p>
