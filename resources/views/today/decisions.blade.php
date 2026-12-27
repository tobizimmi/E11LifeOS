{{-- "This needs you today" on the overview ($decisions, see App\Support\Today\Decisions). --}}
@use('App\Support\Today\DayLoad')
<section class="rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800" aria-labelledby="decisions-heading" wire:key="decisions">
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h3 id="decisions-heading" class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('This needs you today') }}</h3>
        @if ($decisions['load']['planned'] > 0)
            @php($full = $decisions['load']['planned'] > $decisions['load']['free'])
            <span @class(['text-sm', 'font-medium text-amber-700 dark:text-amber-300' => $full, 'text-gray-500 dark:text-gray-400' => ! $full])>{{ __(':planned planned, about :free available', ['planned' => DayLoad::label($decisions['load']['planned']), 'free' => DayLoad::label($decisions['load']['free'])]) }}</span>
        @endif
        <a href="{{ route('tasks.day') }}" wire:navigate class="inline-flex min-h-9 items-center text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('My day') }} →</a>
    </div>
    @if ($decisions['entries'] === [])
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Nothing needs a decision. The day is yours.') }}</p>
    @else
        <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($decisions['entries'] as $entry)
                <li wire:key="decision-{{ $entry['key'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5">
                    <x-icon :name="$entry['icon']" class="h-5 w-5 shrink-0 text-indigo-600 dark:text-indigo-300" />
                    <a href="{{ $entry['url'] }}" @if ($entry['task_id'] && ! isset($entry['list_id'])) data-open-task="{{ $entry['task_id'] }}" @elseif ($entry['key'] === 'replan') x-on:click.prevent="$dispatch('open-replan')" @else wire:navigate @endif class="min-w-0 flex-1 basis-40 hover:underline">
                        <span class="block break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $entry['title'] }}</span>
                        @if ($entry['hint'])<span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $entry['hint'] }}</span>@endif
                    </a>
                    <span class="flex flex-wrap gap-2 text-sm max-sm:ms-8 sm:shrink-0">
                        @foreach ($entry['actions'] as $action)
                            @php($look = $loop->first ? 'bg-indigo-50 font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200 dark:hover:bg-indigo-900/70' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700')
                            @if (isset($action['url']))
                                <a href="{{ $action['url'] }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg px-3 {{ $look }}">{{ $action['label'] }}</a>
                            @elseif ($action['do'] === 'replan' || $action['do'] === 'rethink')
                                <button type="button" x-on:click="$dispatch('open-replan', {{ $action['do'] === 'rethink' ? '{ task: '.$entry['task_id'].' }' : '{}' }})" class="min-h-10 rounded-lg px-3 {{ $look }}">{{ $action['label'] }}</button>
                            @else
                                <button type="button" wire:click="decide('{{ $entry['key'] }}', '{{ $action['do'] }}')" wire:loading.attr="disabled" class="min-h-10 rounded-lg px-3 {{ $look }}">{{ $action['label'] }}</button>
                            @endif
                        @endforeach
                    </span>
                </li>
            @endforeach
        </ul>
        @if ($decisions['more'] > 0)<a href="{{ route('tasks.index') }}" wire:navigate class="mt-1 inline-flex min-h-9 items-center text-sm text-indigo-600 underline dark:text-indigo-300">{{ trans_choice(':count more task today|:count more tasks today', $decisions['more']) }}</a>@endif
    @endif
</section>
