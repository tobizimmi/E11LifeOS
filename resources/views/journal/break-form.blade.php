{{-- Days on which the habits pause; used on the day and in the habit list. --}}
<form wire:submit="saveBreak" class="mt-3 space-y-3 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Reason') }}">
        @foreach (\App\Models\HabitBreak::reasons() as $key => $reason)
            <button type="button" wire:click="$set('breakForm.reason', '{{ $key }}')" aria-pressed="{{ $breakForm['reason'] === $key ? 'true' : 'false' }}"
                @class(['rounded-full px-3 py-2 text-sm', 'bg-indigo-600 text-white' => $breakForm['reason'] === $key, 'bg-white text-gray-700 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700' => $breakForm['reason'] !== $key])>{{ $reason['icon'] }} {{ $reason['label'] }}</button>
        @endforeach
    </div>
    <div class="grid grid-cols-2 gap-3">
        @foreach (['starts_on' => __('First day'), 'ends_on' => __('Last day')] as $field => $label)
            <label class="min-w-0 text-sm text-gray-700 dark:text-gray-300">{{ $label }}
                <input type="date" wire:model="breakForm.{{ $field }}" class="mt-1 block w-full min-w-0 rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                <x-input-error :messages="$errors->get('breakForm.'.$field)" class="mt-1" />
            </label>
        @endforeach
    </div>
    <div class="flex gap-2">
        <x-primary-button>{{ __('Pause') }}</x-primary-button>
        <x-secondary-button type="button" wire:click="$set('breakForm', null)">{{ __('Cancel') }}</x-secondary-button>
    </div>
</form>
