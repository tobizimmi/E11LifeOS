{{-- Takes back the last own changes in this table, step by step (CollectionHistory). Always there: some changes do not draw the table anew. --}}
@unless ($collection->isTasks())
    <div wire:key="steps" class="flex shrink-0 items-center" x-data x-on:keydown.window="if (($event.metaKey || $event.ctrlKey) && $event.key.toLowerCase() === 'z' && ! $event.target.closest('textarea, [contenteditable=true], input:not([type=checkbox])')) { $event.preventDefault(); $wire.step(! $event.shiftKey) }">
        @foreach ([['true', '↶', __('Undo')], ['false', '↷', __('Redo')]] as [$back, $sign, $label])
            <button type="button" wire:click="step({{ $back }})" title="{{ $label }}" aria-label="{{ $label }}" class="flex h-9 w-9 items-center justify-center rounded-full text-lg text-gray-600 hover:bg-gray-100 max-sm:h-11 max-sm:w-11 dark:text-gray-300 dark:hover:bg-gray-700">{{ $sign }}</button>
        @endforeach
    </div>
@endunless
