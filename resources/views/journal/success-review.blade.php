{{-- The successes of a week or month to read again (variables from journal/index). --}}
<section class="space-y-4" aria-label="{{ __('Successes') }}">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex rounded-xl bg-gray-100 p-0.5 text-sm dark:bg-gray-800" role="group" aria-label="{{ __('Period') }}">
            @foreach (['week' => __('Week'), 'month' => __('Month')] as $periodKey => $periodLabel)
                <button type="button" wire:click="showSuccesses('{{ $periodKey }}')" aria-pressed="{{ $successPeriod === $periodKey ? 'true' : 'false' }}" @class(['min-h-9 rounded-lg px-4', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $successPeriod === $periodKey, 'text-gray-600 dark:text-gray-400' => $successPeriod !== $periodKey])>{{ $periodLabel }}</button>
            @endforeach
        </div>
        <div class="flex items-center gap-2">
            <button type="button" wire:click="shiftSuccesses(-1)" class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200" aria-label="{{ __('Earlier') }}">‹</button>
            <p class="min-w-32 text-center text-sm font-medium text-gray-900 dark:text-gray-100">{{ $successPeriod === 'month' ? $successFrom->translatedFormat('F Y') : $successFrom->translatedFormat('j. M').' – '.$successUntil->translatedFormat('j. M') }}</p>
            <button type="button" wire:click="shiftSuccesses(1)" @disabled($successBack === 0) class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-gray-700 shadow-xs disabled:opacity-40 dark:bg-gray-800 dark:text-gray-200" aria-label="{{ __('Later') }}">›</button>
        </div>
    </div>
    @if ($successDays->isEmpty())
        <div class="rounded-2xl bg-white p-6 text-center shadow-xs dark:bg-gray-800">
            <p class="text-gray-600 dark:text-gray-300">{{ __('Nothing written in this period.') }}</p>
            <x-primary-button type="button" wire:click="showDay('{{ today()->toDateString() }}')" class="mt-3">{{ __('Write today') }}</x-primary-button>
        </div>
    @else
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':count good thing|:count good things', $successDays->sum(fn ($entry) => \App\Support\Life\SuccessJournal::filled($entry))) }} · {{ trans_choice(':count day complete|:count days complete', $successDays->where('success_done', true)->count()) }}@if ($successStreak > 1) · {{ trans_choice(':count day in a row|:count days in a row', $successStreak) }}@endif</p>
        @foreach ($successDays as $successDay)
            <article wire:key="success-day-{{ $successDay->id }}" class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <button type="button" wire:click="showDay('{{ $successDay->date->toDateString() }}')" class="text-sm font-semibold text-gray-900 hover:underline dark:text-gray-100">{{ $successDay->date->translatedFormat('l, j. F') }}{{ $successDay->success_done ? ' ✓' : '' }}</button>
                @if (\App\Support\Life\SuccessJournal::filled($successDay) > 0)
                    <ul class="mt-2 list-disc space-y-1 ps-5 text-gray-800 dark:text-gray-200">
                        @foreach (array_filter($successDay->successes ?? []) as $good)<li class="break-words">{{ $good }}</li>@endforeach
                    </ul>
                @endif
                @if (trim((string) $successDay->learned) !== '')<p class="mt-3 whitespace-pre-line break-words border-t border-gray-100 pt-3 text-sm text-gray-700 dark:border-gray-700 dark:text-gray-300">💡 {{ $successDay->learned }}</p>@endif
            </article>
        @endforeach
    @endif
</section>
