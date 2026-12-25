{{-- Hits of one outside source, loaded by e11SourceSearch (palette and search page). --}}
<div data-count="{{ count($hits) }}" @if ($more) data-more @endif>
    @forelse ($hits as $hit)
        <a href="{{ $hit['url'] }}" @if ($hit['external']) target="_blank" rel="noopener noreferrer" @else wire:navigate @endif data-search-result @unless ($page) x-on:click="$dispatch('close-search')" @endunless class="block px-4 py-2 text-gray-900 hover:bg-indigo-50 focus:bg-indigo-50 focus:outline-hidden dark:text-gray-100 dark:hover:bg-gray-700 dark:focus:bg-gray-700">
            <span @class(['block', 'truncate' => ! $page, 'font-medium break-words' => $page])>{{ $page ? $term->highlight($hit['label']) : $hit['label'] }}</span>
            @if ($hit['detail'] !== '')
                <span class="line-clamp-2 text-xs break-words text-gray-500 dark:text-gray-400">{{ $page ? $term->highlight($hit['detail']) : $hit['detail'] }}</span>
            @endif
        </a>
    @empty
        <p class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $failed ? __('Not reachable at the moment.') : __('Nothing found here.') }}</p>
    @endforelse
    @if ($note)<p class="px-4 pt-1 pb-2 text-xs text-gray-500 dark:text-gray-400">{{ $note }}</p>@endif
</div>
