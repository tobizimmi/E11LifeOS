{{-- In the reader: the group of the mail with its reason, sorting it elsewhere and putting it aside ($msg). --}}
@use('App\Enums\MailCategory')
@use('App\Support\Mail\MailSnooze')
@use('App\Support\Mail\MailSorter')
@php($category = $msg->category ?? MailCategory::Personal)
@if ($msg->folder === 'INBOX')
    <div class="relative mt-3 flex flex-wrap items-center gap-2 text-sm" x-data="{ menu: null }" x-on:keydown.escape.window="menu = null">
        <div>
            <button type="button" x-on:click="menu = menu === 'group' ? null : 'group'" :aria-expanded="menu === 'group'" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-gray-300 px-3 dark:border-gray-700">{{ $category->label() }} <x-icon name="chevron-down" class="h-4 w-4 text-gray-500 dark:text-gray-400" /></button>
            <div x-show="menu === 'group'" x-cloak x-transition x-on:click.outside="menu = null" class="absolute start-0 top-10 z-20 w-56 rounded-xl border border-gray-200 bg-white p-1 shadow-lg dark:border-gray-700 dark:bg-gray-800">
                <p class="px-3 py-1.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Sort into') }}</p>
                @foreach (MailCategory::cases() as $option)
                    <button type="button" wire:click="moveToGroup({{ $msg->id }}, '{{ $option->value }}')" x-on:click="menu = null" @class(['block min-h-10 w-full rounded-lg px-3 text-left hover:bg-gray-100 dark:hover:bg-gray-700', 'font-semibold text-indigo-700 dark:text-indigo-300' => $option === $category, 'text-gray-700 dark:text-gray-200' => $option !== $category])>{{ $option->label() }}</button>
                @endforeach
            </div>
        </div>
        <div>
            <button type="button" x-on:click="menu = menu === 'snooze' ? null : 'snooze'" :aria-expanded="menu === 'snooze'" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-gray-300 px-3 dark:border-gray-700">⏰ {{ __('Remind me of it') }}</button>
            <div x-show="menu === 'snooze'" x-cloak x-transition x-on:click.outside="menu = null" class="absolute start-0 top-10 z-20 w-72 max-w-full rounded-xl border border-gray-200 bg-white p-1 shadow-lg dark:border-gray-700 dark:bg-gray-800" x-data="{ at: '' }">
                @foreach (MailSnooze::options() as $key => $option)
                    <button type="button" wire:click="snooze({{ $msg->id }}, '{{ $key }}')" x-on:click="menu = null" class="flex min-h-10 w-full items-center justify-between gap-3 rounded-lg px-3 text-left text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700">{{ $option['label'] }} <span class="text-xs text-gray-500 dark:text-gray-400">{{ $option['at']->isoFormat('dd LT') }}</span></button>
                @endforeach
                <div class="flex items-center gap-2 border-t border-gray-100 p-2 dark:border-gray-700">
                    <input type="datetime-local" x-model="at" aria-label="{{ __('Date and time') }}" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    <button type="button" x-on:click="if (at) { $wire.snooze({{ $msg->id }}, at); menu = null }" class="min-h-9 rounded-lg bg-indigo-600 px-3 font-medium text-white">OK</button>
                </div>
            </div>
        </div>
        @if ($msg->snoozed_until?->isFuture())
            <button type="button" wire:click="unsnooze({{ $msg->id }})" class="min-h-9 text-indigo-600 underline dark:text-indigo-300">{{ __('Show in the inbox again') }}</button>
        @endif
        <span class="basis-full text-xs text-gray-500 dark:text-gray-400">{{ __('Sorted here because: :reason', ['reason' => MailSorter::reason($msg->category_reason)]) }}</span>
    </div>
    @if ($askAlways && ! $markUndo && $askAlways['id'] === $msg->id && MailCategory::tryFrom($askAlways['category']))
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl bg-indigo-50 px-4 py-2.5 text-sm text-indigo-950 dark:bg-indigo-900/40 dark:text-indigo-100" wire:key="always-{{ $msg->id }}">
            <span class="min-w-0 flex-1 basis-52">{{ __('Always sort :sender into “:group”?', ['sender' => $askAlways['sender'], 'group' => MailCategory::from($askAlways['category'])->label()]) }}</span>
            <button type="button" wire:click="alwaysLikeThis" class="min-h-9 font-semibold underline">{{ __('Yes, always') }}</button>
            <button type="button" wire:click="$set('askAlways', null)" class="min-h-9 underline">{{ __('Only this mail') }}</button>
        </div>
    @endif
@endif
