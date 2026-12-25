{{-- Form of one responsibility (variables from household/areas). --}}
<form wire:submit="save" class="space-y-3 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
    <div class="flex gap-2">
        <input type="text" wire:model="form.icon" maxlength="8" aria-label="{{ __('Icon') }}" class="{{ $field }} w-16 text-center text-lg">
        <input type="text" wire:model="form.name" placeholder="{{ __('e.g. Sports club') }}" aria-label="{{ __('Name') }}" class="{{ $field }} min-w-0 flex-1">
    </div>
    <x-input-error :messages="$errors->get('form.name')" />
    <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Words that belong to it, separated by commas') }}
        <textarea wire:model="form.words" rows="2" class="{{ $field }} mt-1 block w-full"></textarea>
    </label>
    <div class="flex flex-wrap items-center gap-3">
        <x-primary-button>{{ __('Save') }}</x-primary-button>
        <button type="button" wire:click="cancel" class="min-h-10 text-sm text-gray-600 underline dark:text-gray-300">{{ __('Cancel') }}</button>
        @if ($editingId)<button type="button" wire:click="remove({{ $editingId }})" class="ms-auto min-h-10 text-sm text-red-600 underline dark:text-red-400">{{ __('Delete') }}</button>@endif
    </div>
</form>
