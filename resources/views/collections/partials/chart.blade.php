{{-- Entries as a chart (EntryChart); a tap on a bar or a part shows what is in it. --}}
@php
    $chosen = $drawn['settings'];
    $dividers = \App\Support\Collections\EntryChart::dividers($properties);
    $measures = \App\Support\Collections\EntryChart::measures($properties);
    $chartBy = $dividers->first(fn ($property) => (string) $property->id === $chosen['by']);
    $chartMeasure = $measures->first(fn ($property) => (string) $property->id === $chosen['measure']);
    $overTime = \App\Support\Collections\EntryChart::isDate($chartBy);
    $chartSelect = 'min-w-0 rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100';
    $chartField = 'flex min-w-0 flex-col gap-1 text-xs text-gray-600 dark:text-gray-400';
    $calcs = ['sum' => __('Sum'), 'avg' => __('Average'), 'median' => __('Median'), 'min' => __('Minimum'), 'max' => __('Maximum')];
    $openBar = $chartKey === '' ? null : collect($drawn['bars'])->firstWhere('key', $chartKey);
    $chartName = ($chartMeasure ? ($chosen['type'] === 'share' ? '' : $calcs[$chosen['calc']].' ').$chartMeasure->name : __('Entries')).' '.__('divided by :name', ['name' => $chartBy?->name]);
@endphp
<section class="space-y-4 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
    <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap">
        <label class="{{ $chartField }}">{{ __('Shown as') }}
            <select wire:change="setChart('type', $event.target.value)" class="{{ $chartSelect }}">
                <option value="bar" @selected($chosen['type'] === 'bar')>{{ __('Bars') }}</option>
                @if ($overTime)<option value="line" @selected($chosen['type'] === 'line')>{{ __('Line chart') }}</option>@endif
                <option value="share" @selected($chosen['type'] === 'share')>{{ __('Parts of the whole') }}</option>
            </select>
        </label>
        <label class="{{ $chartField }}">{{ __('Divided by') }}
            <select wire:change="setChart('by', $event.target.value)" class="{{ $chartSelect }}">
                @foreach ($dividers as $candidate)<option value="{{ $candidate->id }}" @selected((string) $candidate->id === $chosen['by'])>{{ $candidate->name }}</option>@endforeach
            </select>
        </label>
        @if ($overTime)
            <label class="{{ $chartField }}">{{ __('Period') }}
                <select wire:change="setChart('step', $event.target.value)" class="{{ $chartSelect }}">
                    @foreach (['day' => __('Day'), 'week' => __('Week'), 'month' => __('Month'), 'quarter' => __('Quarter year'), 'year' => __('Year')] as $stepKey => $stepName)<option value="{{ $stepKey }}" @selected($stepKey === $chosen['step'])>{{ $stepName }}</option>@endforeach
                </select>
            </label>
        @endif
        <label class="{{ $chartField }}">{{ __('Counted') }}
            <select wire:change="setChart('measure', $event.target.value)" class="{{ $chartSelect }}">
                <option value="">{{ __('Number of entries') }}</option>
                @foreach ($measures as $candidate)<option value="{{ $candidate->id }}" @selected((string) $candidate->id === $chosen['measure'])>{{ $candidate->name }}</option>@endforeach
            </select>
        </label>
        @if ($chartMeasure && $chosen['type'] !== 'share')
            <label class="{{ $chartField }}">{{ __('Calculated as') }}
                <select wire:change="setChart('calc', $event.target.value)" class="{{ $chartSelect }}">
                    @foreach ($calcs as $calcKey => $calcName)<option value="{{ $calcKey }}" @selected($calcKey === $chosen['calc'])>{{ $calcName }}</option>@endforeach
                </select>
            </label>
        @endif
    </div>

    @if ($chartBy === null)
        <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('A chart needs a column to divide the entries by, for example a choice or a date.') }}</p>
    @elseif ($drawn['bars'] === [])
        <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('There is nothing to show for these settings yet.') }}</p>
    @else
        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $chartName }}@if ($drawn['total'] !== null)<span class="ms-2 font-normal text-gray-500 dark:text-gray-400">{{ __('Total') }}: {{ $drawn['total'] }}</span>@endif</h3>
        @if ($chosen['type'] === 'share')
            <div class="flex flex-col items-center gap-5 sm:flex-row sm:items-start">
                @php $turned = 0; $whole = array_sum(array_column($drawn['bars'], 'value')) ?: 1; $gap = count($drawn['bars']) > 1 ? 0.8 : 0; @endphp
                <svg viewBox="0 0 42 42" class="size-44 shrink-0 -rotate-90" role="img" aria-label="{{ $chartName }}">
                    @foreach ($drawn['bars'] as $bar)
                        @php $part = $bar['value'] / $whole * 100; @endphp
                        <circle wire:key="part-{{ $bar['key'] }}" wire:click="openChart('{{ $bar['key'] }}')" cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $bar['hex'] }}" stroke-width="{{ $chartKey === $bar['key'] ? 8 : 6.5 }}" stroke-dasharray="{{ round(max(0.3, $part - $gap), 3) }} 100" stroke-dashoffset="{{ round(-$turned, 3) }}" class="cursor-pointer"><title>{{ $bar['label'] }}: {{ $bar['text'] }} ({{ $bar['share'] }} %)</title></circle>
                        @php $turned += $part; @endphp
                    @endforeach
                </svg>
                <ul class="w-full min-w-0 flex-1">
                    @foreach ($drawn['bars'] as $bar)
                        <li wire:key="share-{{ $bar['key'] }}">
                            <button type="button" wire:click="openChart('{{ $bar['key'] }}')" aria-expanded="{{ $chartKey === $bar['key'] ? 'true' : 'false' }}" class="flex min-h-11 w-full items-center gap-3 rounded-lg px-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                                <span class="size-3 shrink-0 rounded-sm" style="background: {{ $bar['hex'] }}" aria-hidden="true"></span>
                                <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $bar['label'] }}</span>
                                <span class="tabular-nums text-gray-900 dark:text-gray-100">{{ $bar['text'] }}</span>
                                <span class="w-12 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $bar['share'] }} %</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @elseif ($chosen['type'] === 'line' && count($drawn['bars']) > 1)
            <x-line-chart wire:key="line-{{ md5(json_encode($chosen).json_encode(array_column($drawn['bars'], 'value'))) }}" :points="array_map(fn ($bar) => ['label' => $bar['label'], 'value' => $bar['value']], $drawn['bars'])" :value-label="$chartName" :currency="$chartMeasure !== null && \App\Support\PropertyDisplay::isCurrency($chartMeasure)" :decimals="$chartMeasure === null ? 0 : null" plain />
        @else
            <ul class="space-y-1">
                @foreach ($drawn['bars'] as $bar)
                    <li wire:key="bar-{{ $bar['key'] }}">
                        <button type="button" wire:click="openChart('{{ $bar['key'] }}')" aria-expanded="{{ $chartKey === $bar['key'] ? 'true' : 'false' }}" @class(['grid min-h-9 w-full grid-cols-[5.5rem_1fr_auto] items-center gap-2 sm:grid-cols-[9rem_1fr_auto] sm:gap-3 rounded-lg px-2 py-1 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700', 'bg-gray-50 dark:bg-gray-700' => $chartKey === $bar['key']])>
                            <span class="truncate text-gray-700 dark:text-gray-200" title="{{ $bar['label'] }}">{{ $bar['label'] }}</span>
                            <span class="relative h-5" aria-hidden="true"><span @class(['absolute inset-y-0 rounded-e-[4px]', 'bg-indigo-600 dark:bg-indigo-400' => $bar['color'] === null]) style="left: {{ $bar['start'] }}%; width: {{ $bar['value'] == 0 ? 0 : max(0.5, $bar['width']) }}%; {{ $bar['color'] === null ? '' : 'background: var(--color-'.$bar['color'].'-500)' }}"></span></span>
                            <span class="text-end tabular-nums text-gray-900 dark:text-gray-100">{{ $bar['text'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($drawn['cut'])<p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Only 60 values fit. A longer period or a filter shows the rest.') }}</p>@endif
    @endif

    @if ($openBar)
        <div class="border-t border-gray-100 pt-3 dark:border-gray-700">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $openBar['label'] }}</h3>
            <ul class="mt-1">
                @forelse (array_slice($openBar['entries'], 0, 50) as $inside)
                    <li wire:key="chart-entry-{{ $inside->id }}"><button type="button" wire:click="openEntry({{ $inside->id }})" class="min-h-11 w-full truncate rounded-lg px-2 text-start text-sm text-gray-800 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700">{{ $inside->title }}</button></li>
                @empty
                    <li class="px-2 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No entries here.') }}</li>
                @endforelse
                @if (count($openBar['entries']) > 50)<li class="px-2 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('and :count more', ['count' => count($openBar['entries']) - 50]) }}</li>@endif
            </ul>
        </div>
    @endif
</section>
