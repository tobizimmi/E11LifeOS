{{-- Sorting by several columns (variables from collections/show). --}}
<div class="space-y-2 rounded-lg bg-white p-3 shadow-xs dark:bg-gray-800" aria-label="{{ __('Sort') }}">
    @forelse ($sortSteps as $step => $sortStep)
        <div wire:key="sort-{{ $step }}-{{ $sortStep['column'] }}" class="flex flex-wrap items-center gap-2 text-sm">
            <span class="w-14 text-xs text-gray-500 dark:text-gray-400">{{ $step === 0 ? __('First') : __('then') }}</span>
            <select wire:change="setSortStep({{ $step }}, $event.target.value, '{{ $sortStep['direction'] }}')" class="rounded-md border-gray-300 py-1 text-sm dark:border-gray-700 dark:bg-gray-900" aria-label="{{ __('Column') }}">
                <option value="title" @selected($sortStep['column'] === 'title')>{{ $collection->titleName() }}</option>
                @foreach ($properties as $property)
                    @if (! $property->isFiles())
                        <option value="{{ $property->id }}" @selected($sortStep['column'] === (string) $property->id)>{{ $property->name }}</option>
                    @endif
                @endforeach
            </select>
            <select wire:change="setSortStep({{ $step }}, '{{ $sortStep['column'] }}', $event.target.value)" class="rounded-md border-gray-300 py-1 text-sm dark:border-gray-700 dark:bg-gray-900" aria-label="{{ __('Order') }}">
                <option value="asc" @selected($sortStep['direction'] === 'asc')>↑ {{ __('Ascending') }}</option>
                <option value="desc" @selected($sortStep['direction'] === 'desc')>↓ {{ __('Descending') }}</option>
            </select>
            <button type="button" wire:click="removeSortStep({{ $step }})" class="p-1 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Remove') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
        </div>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Your own order. Add a column to sort by it.') }}</p>
    @endforelse
    @if (count($sortSteps) < 5)
        <button type="button" wire:click="addSortStep" class="text-sm text-indigo-600 underline dark:text-indigo-400">+ {{ $sortSteps === [] ? __('Sort by a column') : __('Another column') }}</button>
    @endif
</div>
