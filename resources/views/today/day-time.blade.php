{{-- The time of a block of the day plan; empty: in between. --}}
<input type="time" value="{{ $entry['time'] }}" wire:change="setBlockTime({{ $entry['id'] }}, $event.target.value)" class="w-24 shrink-0 rounded-lg border-gray-200 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Time for :title', ['title' => $entry['title']]) }}">
