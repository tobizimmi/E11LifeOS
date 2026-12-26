{{-- On a row of the list: with a mouse the choices appear at once, on touch screens after a tap on the button ($message, Alpine { quick }). --}}
@use('App\Enums\MailMark')
<button type="button" x-on:click="quick = ! quick" :aria-expanded="quick" class="absolute end-0 top-0 z-10 flex h-11 w-11 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-indigo-600 dark:hover:text-indigo-300" aria-label="{{ __('Sort this mail') }}" title="{{ __('Sort this mail') }}"><x-icon name="chevron-down" class="h-5 w-5" stroke-width="2" /></button>
<div x-show="quick" x-cloak x-transition.opacity.duration.150ms class="grid grid-cols-4 gap-1.5 bg-gray-50 p-2 text-xs sm:text-sm dark:bg-gray-800/70">
    @foreach (MailMark::cases() as $mark)
        <button type="button" x-on:click="quick = false; $wire.mark({{ $message->id }}, '{{ $mark->value }}')" @class(['flex min-h-12 min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg px-0.5 sm:flex-row sm:gap-2 font-medium', 'bg-indigo-600 text-white' => $message->mark === $mark, 'bg-white text-gray-800 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-100 dark:ring-gray-700' => $message->mark !== $mark])><span aria-hidden="true">{{ $mark->icon() }}</span><span class="max-w-full truncate">{{ $mark->label() }}</span></button>
    @endforeach
    <button type="button" x-on:click="quick = false; $wire.archive({{ $message->id }})" class="flex min-h-12 min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg bg-white px-0.5 sm:flex-row sm:gap-2 font-medium text-gray-800 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-100 dark:ring-gray-700"><span aria-hidden="true">🗄</span><span class="max-w-full truncate">{{ __('Archive') }}</span></button>
</div>
<div x-show="! quick" class="pointer-events-none absolute end-10 top-1/2 z-10 hidden -translate-y-1/2 gap-1 opacity-0 transition-opacity focus-within:pointer-events-auto focus-within:opacity-100 group-hover/row:pointer-events-auto group-hover/row:opacity-100 pointer-fine:flex">
    @foreach (MailMark::cases() as $mark)
        <button type="button" wire:click="mark({{ $message->id }}, '{{ $mark->value }}')" title="{{ $mark->label() }}" aria-label="{{ $mark->label() }}" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white shadow-md ring-1 ring-gray-200 hover:bg-indigo-50 dark:bg-gray-800 dark:ring-gray-600 dark:hover:bg-gray-700"><span aria-hidden="true">{{ $mark->icon() }}</span></button>
    @endforeach
</div>
