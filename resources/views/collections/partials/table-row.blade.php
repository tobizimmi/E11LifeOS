{{-- One table row for a collection entry. Expects: $entry, $row (its place in the tree), $above (what hides it when closed), $collection, $visibleProperties, $members, $relationNodes, $openEntry. --}}
<tr wire:key="row-{{ $entry->id }}" @if ($above !== []) x-show="! @js($above).some((id) => closed.includes(id))" @endif @class(['hover:bg-gray-50 dark:hover:bg-gray-700/40', 'bg-indigo-50/60 dark:bg-gray-700/60' => $openEntry?->id === $entry->id, 'e11-tint-'.($entryColors[$entry->id] ?? '') => isset($entryColors[$entry->id])])>
    @if ($selecting)
        <td class="px-3 py-1.5"><input type="checkbox" value="{{ $entry->id }}" wire:model.live="selected" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" aria-label="{{ __('Choose :title', ['title' => $entry->title]) }}" /></td>
    @endif
    @if ($collection->isTasks())
        <td class="px-3 py-1.5">
            <input type="checkbox" wire:key="done-{{ $entry->id }}-{{ $entry->updated_at?->timestamp }}-{{ (int) $entry->done }}" wire:click="toggleDone({{ $entry->id }})" @checked($entry->done) aria-label="{{ __('Mark as done') }}" class="rounded-sm border-gray-300 dark:border-gray-600 text-indigo-600" />
        </td>
    @endif
    {{-- The first column stays while the others move sideways. --}}
    <td class="sticky start-0 z-10 max-w-[45vw] border-e border-gray-100 bg-white px-3 py-1.5 dark:border-gray-700 dark:bg-gray-800 sm:max-w-none sm:border-e-0 {{ isset($cellColors[$entry->id.':title']) ? 'e11-cell e11-tint-'.$cellColors[$entry->id.':title'] : '' }}">
        <div class="flex flex-wrap items-center gap-x-2" @if ($row['depth'] > 0) style="padding-inline-start: {{ min(5, $row['depth']) * 1.25 }}rem" @endif>
            @if ($row['children'] > 0)
                <button type="button" x-on:click="toggle({{ $entry->id }})" :aria-expanded="! closed.includes({{ $entry->id }})" class="-ms-1 rounded-sm p-1 text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ trans_choice(':count entry below|:count entries below', $row['children']) }}"><span class="block transition-transform" :class="closed.includes({{ $entry->id }}) && '-rotate-90'"><x-icon name="chevron-down" class="h-4 w-4" stroke-width="2" /></span></button>
            @elseif ($row['depth'] > 0)
                <span class="text-gray-300 dark:text-gray-600" aria-hidden="true">└</span>
            @endif
            <button type="button" wire:click="openEntry({{ $entry->id }})" @class(['text-start font-medium hover:underline', 'line-through text-gray-500 dark:text-gray-400' => $collection->isTasks() && $entry->done, 'text-gray-900 dark:text-gray-100' => ! ($collection->isTasks() && $entry->done)])>
                {{ $entry->title }}
            </button>
            @foreach ($entry->tags->sortBy('name') as $entryTag)
                <span class="text-xs text-indigo-600 dark:text-indigo-300">#{{ $entryTag->name }}</span>
            @endforeach
            @if ($entry->isPrivate() && ! $collection->isPrivate())
                <x-private-badge />
            @endif
            @if ($entry->body() !== '')
                <span class="text-gray-500 dark:text-gray-400" title="{{ __('Has notes') }}" aria-hidden="true">≡</span>
            @endif
        </div>
    </td>
    @foreach ($visibleProperties as $property)
        <td class="px-1 py-1 {{ isset($cellColors[$entry->id.':'.$property->id]) ? 'e11-cell e11-tint-'.$cellColors[$entry->id.':'.$property->id] : '' }}" @if ($property->width()) style="max-width: {{ $property->width() }}px" @endif wire:key="cell-{{ $entry->id }}-{{ $property->id }}">
            <x-property-input :property="$property" :item="$entry" :members="$members" :nodes="$relationNodes" compact />
        </td>
    @endforeach
    <td class="px-3 py-1.5 text-end">
        <button type="button" wire:click="deleteEntry({{ $entry->id }})" @if (in_array($entry->id, $undoFiles, true)) wire:confirm="{{ __('Delete this entry?') }} {{ __('Its files are gone for good.') }}" @endif class="text-gray-500 dark:text-gray-400 hover:text-red-600" title="{{ __('Delete') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
    </td>
</tr>
