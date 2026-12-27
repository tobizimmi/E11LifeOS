{{-- One line of the day plan ($entry, see App\Support\Today\DayPlan). --}}
@php($isTask = $entry['kind'] === 'task')
@if ($entry['kind'] === 'event')
    <span class="flex size-6 shrink-0 items-center justify-center text-gray-500 dark:text-gray-400" aria-hidden="true">{!! \App\Support\Symbols::html('🗓️') !!}</span>
@else
    <input type="checkbox" wire:click="{{ $isTask ? 'toggleTask' : 'toggleBlock' }}({{ $entry['id'] }})" @checked($entry['done']) class="size-6 shrink-0 rounded-full border-gray-300 text-emerald-600 dark:border-gray-600 dark:bg-gray-900" aria-label="{{ __('Mark :title as done', ['title' => $entry['title']]) }}">
@endif
<span class="min-w-0 flex-1">
    @if ($entry['url'])
        <a href="{{ $entry['url'] }}" @if ($isTask && ! $entry['list_id']) data-open-task="{{ $entry['id'] }}" @else wire:navigate @endif @class(['block break-words text-sm hover:underline', 'text-gray-500 line-through dark:text-gray-400' => $entry['done'], 'font-semibold text-gray-900 dark:text-gray-100' => $entry['top'] && ! $entry['done'], 'text-gray-900 dark:text-gray-100' => ! $entry['top'] && ! $entry['done']])>{{ $entry['title'] }}</a>
    @else
        <span @class(['block break-words text-sm', 'text-gray-500 line-through dark:text-gray-400' => $entry['done'], 'text-gray-900 dark:text-gray-100' => ! $entry['done']])>{!! \App\Support\Symbols::html(\App\Support\Today\DayPlan::ICONS[$entry['kind']] ?? '') !!} {{ $entry['title'] }}</span>
    @endif
    @if ($entry['minutes'] > 0 || $entry['hint'])<span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$entry['minutes'] > 0 ? \App\Support\Today\DayLoad::label($entry['minutes']) : null, $entry['hint']])) }}</span>@endif
</span>
@if ($isTask && $entry['done'])
    <select wire:change="setDuration({{ $entry['id'] }}, $event.target.value)" class="shrink-0 rounded-lg border-gray-200 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('How long did :title take?', ['title' => $entry['title']]) }}" title="{{ __('How long did it take?') }}">
        @foreach (collect(\App\Support\Today\DayPlan::CHOICES)->push($entry['minutes'])->filter()->unique()->sort() as $minutes)<option value="{{ $minutes }}" @selected($minutes === $entry['minutes'])>{{ \App\Support\Today\DayLoad::label($minutes) }}</option>@endforeach
    </select>
@elseif ($isTask)
    <button type="button" wire:click="toggleTop({{ $entry['id'] }}, {{ $entry['top'] ? 'false' : 'true' }})" aria-pressed="{{ $entry['top'] ? 'true' : 'false' }}" @class(['flex size-11 shrink-0 items-center justify-center rounded-full hover:bg-gray-100 dark:hover:bg-gray-700', 'text-amber-500' => $entry['top'], 'text-gray-400 dark:text-gray-500' => ! $entry['top']]) aria-label="{{ __('Important today: :title', ['title' => $entry['title']]) }}" title="{{ __('Important today') }}"><x-icon name="star" @class(['size-5', 'fill-current' => $entry['top']]) /></button>
    <button type="button" wire:click="nextDay({{ $entry['id'] }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Move :title to the next day', ['title' => $entry['title']]) }}" title="{{ __('Next day') }}"><x-icon name="arrow-right" class="size-5" /></button>
@elseif (! $isTask && $entry['kind'] !== 'event')
    @if (! $entry['done'] && $entry['time'] === null)@include('today.day-time')@endif
    <button type="button" wire:click="removeBlock({{ $entry['id'] }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Remove :title', ['title' => $entry['title']]) }}"><x-icon name="x-mark" class="size-5" /></button>
@endif
