{{-- Five good things and what was learned today (SuccessJournal; variables from journal/index). --}}
@php($successDone = (bool) $journalEntry?->success_done)
<section id="erfolge" class="scroll-mt-20 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="day-successes">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 id="day-successes" class="font-semibold text-gray-900 dark:text-gray-100">🏆 {{ __('Success journal') }}</h3>
        <p class="text-sm text-gray-600 dark:text-gray-300" role="status">
            @if ($successDone)<span class="font-medium text-emerald-700 dark:text-emerald-300">✓ {{ __('Done') }}</span>@else{{ __(':count of :total', ['count' => $successFilled, 'total' => \App\Support\Life\SuccessJournal::LINES]) }}@endif
            @if ($successStreak > 1) · {{ trans_choice(':count day in a row|:count days in a row', $successStreak) }}@endif
        </p>
    </div>
    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $day->isToday() ? __('What was good today? Small things count.') : __('What was good that day? Small things count.') }}</p>
    <ol class="mt-3 space-y-2" x-data x-on:keydown.enter.prevent="const fields = [...$root.closest('section').querySelectorAll('[data-success]')]; fields[fields.indexOf($event.target) + 1]?.focus()">
        @foreach (range(0, \App\Support\Life\SuccessJournal::LINES - 1) as $line)
            <li wire:key="success-{{ $day->toDateString() }}-{{ $line }}" class="flex items-center gap-3">
                <span @class(['flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold tabular-nums', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200' => trim($successes[$line] ?? '') !== '', 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => trim($successes[$line] ?? '') === '']) aria-hidden="true">{{ $line + 1 }}</span>
                <input type="text" data-success wire:model.blur="successes.{{ $line }}" maxlength="{{ \App\Support\Life\SuccessJournal::MAX_LENGTH }}" enterkeyhint="next" autocomplete="off" aria-label="{{ __('Good thing :number', ['number' => $line + 1]) }}" placeholder="{{ [__('e.g. finished something'), __('e.g. a nice conversation'), __('e.g. did something for yourself'), __('e.g. helped somebody'), __('e.g. enjoyed a moment')][$line] ?? '' }}" class="block min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
            </li>
        @endforeach
    </ol>
    <label class="mt-4 block">
        <span class="text-sm font-medium text-gray-900 dark:text-gray-100">💡 {{ $day->isToday() ? __('What did you learn today?') : __('What did you learn that day?') }}</span>
        <textarea data-success wire:model.blur="learned" rows="2" maxlength="5000" placeholder="{{ __('One sentence is enough') }}" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></textarea>
    </label>
    <x-input-error :messages="[...$errors->get('successes.*') ? array_merge(...array_values($errors->get('successes.*'))) : [], ...$errors->get('learned')]" class="mt-1" />
    @if (trim($learned) !== '')
        <button type="button" wire:click="keepLearned" class="mt-2 text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-300">{{ __('Put it into the learning box') }}</button>
    @endif
    <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
        <label class="flex min-h-9 items-center gap-2 text-gray-800 dark:text-gray-200"><input type="checkbox" wire:model.live="reminder.on" class="size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> ⏰ {{ __('Remind me every day') }}</label>
        @if ($reminder['on'])
            <label class="flex items-center gap-2 text-gray-600 dark:text-gray-300">{{ __('at') }} <input type="time" wire:model.blur="reminder.at" required class="rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></label>
            <span class="text-gray-500 dark:text-gray-400">{{ __('only while something is missing') }}</span>
        @endif
        <x-input-error :messages="$errors->get('reminder.at')" class="basis-full" />
    </div>
    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Saved automatically. Texts are stored encrypted.') }}</p>
</section>
