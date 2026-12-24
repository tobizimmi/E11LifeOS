{{-- What just happened, with "Undo" and what can follow. On the phone it floats above the tab bar for a while, wherever the list is scrolled to. --}}
@use('App\Enums\MailMark')
@use('App\Support\Mail\MailMarks')
@use('Illuminate\Support\Str')
@php
    $undoMany = ! $lastMoveId && ! $markUndo && $lastMoves && $lastMoves['flash'] === $flash;
    $floats = $lastMoveId || $markUndo || $undoMany;
    $asksDue = $markUndo && $markUndo['due'];
    $asksAlways = $markUndo && $askAlways;
    $link = 'min-h-9 shrink-0 px-2 underline';
@endphp
<div @class(['mb-4 rounded-lg bg-emerald-50 px-4 py-2 text-sm text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200', 'max-lg:fixed max-lg:inset-x-4 max-lg:bottom-24 max-lg:z-20 max-lg:mb-0 max-lg:shadow-lg max-lg:ring-1 max-lg:ring-emerald-200 max-lg:dark:bg-emerald-950 max-lg:dark:ring-emerald-800' => $floats])
    wire:key="flash-{{ md5($flash.$lastMoveId.json_encode($markUndo)) }}" role="status" x-data="{ old: false }" x-init="setTimeout(() => old = true, {{ $asksDue || $asksAlways ? 20000 : 10000 }})" :class="{ 'max-lg:hidden': old && {{ $floats ? 'true' : 'false' }} }">
    <div class="flex flex-wrap items-center gap-x-3">
        <span class="min-w-0 flex-1">{{ $flash }}</span>
        @if ($lastMoveId)<button type="button" wire:click="undoMove({{ $lastMoveId }})" wire:loading.attr="disabled" class="{{ $link }} font-semibold">{{ __('Undo') }}</button>
        @elseif ($markUndo)<button type="button" wire:click="undoMark" class="{{ $link }} font-semibold">{{ __('Undo') }}</button>
        @elseif ($undoMany)<button type="button" wire:click="undoMany" wire:loading.attr="disabled" class="{{ $link }} font-semibold">{{ __('Undo') }}</button>@endif
        @if ($asksAlways && ! $askAlways['times'])<button type="button" wire:click="alwaysLikeThis" class="{{ $link }}">{{ __('Always for :sender', ['sender' => Str::limit($askAlways['sender'], 24)]) }}</button>@endif
    </div>
    @if ($asksDue)
        <div class="mt-1 flex flex-wrap items-center gap-2 pb-1" role="group" aria-label="{{ __('Until when?') }}">
            @foreach (MailMarks::dueOptions() as $key => $option)
                <button type="button" wire:click="setTodoDue({{ $markUndo['id'] }}, '{{ $key }}')" wire:loading.attr="disabled" class="min-h-10 flex-auto rounded-lg bg-white px-2 sm:px-3 font-medium whitespace-nowrap sm:flex-none text-emerald-900 ring-1 ring-emerald-200 disabled:opacity-60 dark:bg-emerald-900 dark:text-emerald-50 dark:ring-emerald-700">{{ $option['label'] }}</button>
            @endforeach
        </div>
    @endif
    @if ($asksAlways && $askAlways['times'])
        <div class="mt-1 flex flex-wrap items-center gap-x-3 border-t border-emerald-200 pt-1 dark:border-emerald-800">
            <span class="min-w-0 flex-1 basis-52">{{ __('You did this :count times with :sender. Always do it by itself?', ['count' => $askAlways['times'], 'sender' => Str::limit($askAlways['sender'], 24)]) }}</span>
            <button type="button" wire:click="alwaysLikeThis" class="{{ $link }} font-semibold">{{ __('Yes, always') }}</button>
            <button type="button" wire:click="$set('askAlways', null)" class="{{ $link }}">{{ __('No') }}</button>
        </div>
    @endif
</div>
