@props(['tiles', 'title' => null, 'highlight' => false])

{{-- A group of areas as tiles; inside an x-data with `filter` and `hit(label)` they can be filtered. --}}
<section {{ $attributes }} x-show="@js(array_column($tiles, 'label')).some((label) => hit(label))">
    @if ($title)
        <h3 class="mb-2 px-1 text-sm font-semibold text-gray-700 dark:text-gray-300">{{ $title }}</h3>
    @endif
    <ul class="grid grid-cols-3 gap-2 sm:grid-cols-4 sm:gap-3 lg:grid-cols-6">
        @foreach ($tiles as $areaTile)
            <li x-show="hit(@js($areaTile['label']))">
                <a href="{{ $areaTile['href'] }}" wire:navigate class="flex h-full min-h-24 flex-col items-center justify-start gap-2 rounded-2xl bg-white px-1.5 pt-3.5 pb-2.5 text-center text-[13px] leading-tight text-gray-800 shadow-xs transition hover:text-indigo-700 active:scale-[0.97] dark:bg-gray-800 dark:text-gray-200 dark:hover:text-indigo-300">
                    <span @class(['flex h-10 w-10 shrink-0 items-center justify-center rounded-xl', 'bg-indigo-600 text-white' => $highlight, 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300' => ! $highlight])>
                        <x-icon :name="$areaTile['icon']" class="h-6 w-6" />
                    </span>
                    <span class="w-full hyphens-auto">{{ $areaTile['label'] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</section>
