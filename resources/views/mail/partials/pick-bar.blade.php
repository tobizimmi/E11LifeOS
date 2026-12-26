{{-- What to do with the picked mails; lives in the Alpine scope { picked, picking, pickDone() } of the mail page. --}}
@use('App\Enums\MailMark')
@php($button = 'flex min-h-12 min-w-0 flex-1 flex-col items-center justify-center gap-0.5 rounded-lg px-0.5 text-xs font-medium disabled:opacity-40 lg:min-h-10 lg:flex-none lg:flex-row lg:gap-1.5 lg:px-3 lg:text-sm')
<div x-show="picking" x-cloak x-transition.opacity.duration.150ms role="toolbar" aria-label="{{ __('Selected mails') }}"
    class="rounded-2xl bg-white p-2 text-gray-800 shadow-xl ring-1 ring-gray-200 max-lg:fixed max-lg:inset-x-2 max-lg:bottom-[calc(5rem+env(safe-area-inset-bottom))] max-lg:z-30 lg:sticky lg:top-4 lg:z-20 lg:mb-3 dark:bg-gray-800 dark:text-gray-100 dark:ring-gray-600">
    <div class="flex items-center gap-4 px-2 text-sm">
        <span class="min-w-0 flex-1 font-medium" aria-live="polite"><span x-text="picked.length"></span> {{ __('selected') }}</span>
        <button type="button" x-on:click="pickAll()" class="min-h-9 text-indigo-600 underline dark:text-indigo-300">{{ __('All') }}</button>
        <button type="button" x-on:click="pickDone('readMany')" :disabled="! picked.length" class="min-h-9 text-indigo-600 underline disabled:opacity-40 dark:text-indigo-300">{{ __('Read') }}</button>
        <button type="button" x-on:click="pickStop()" class="flex h-9 w-9 items-center justify-center text-gray-500 dark:text-gray-400" aria-label="{{ __('Stop selecting') }}"><x-icon name="x-mark" class="h-5 w-5" /></button>
    </div>
    <div class="flex gap-1">
        @if ($folder === 'INBOX')
            @foreach (MailMark::cases() as $mark)
                <button type="button" x-on:click="pickDone('markMany', '{{ $mark->value }}')" :disabled="! picked.length" class="{{ $button }} hover:bg-gray-100 dark:hover:bg-gray-700"><span aria-hidden="true">{{ $mark->icon() }}</span><span class="max-w-full truncate">{{ $mark->label() }}</span></button>
            @endforeach
        @endif
        <button type="button" x-on:click="pickDone('archiveMany')" :disabled="! picked.length" class="{{ $button }} hover:bg-gray-100 dark:hover:bg-gray-700"><span aria-hidden="true">🗄️</span><span class="max-w-full truncate">{{ __('Archive') }}</span></button>
        <button type="button" x-on:click="pickDone('trashMany')" :disabled="! picked.length" class="{{ $button }} text-rose-700 hover:bg-rose-50 dark:text-rose-300 dark:hover:bg-rose-900/30"><span aria-hidden="true">🗑️</span><span class="max-w-full truncate">{{ __('Delete') }}</span></button>
    </div>
</div>
