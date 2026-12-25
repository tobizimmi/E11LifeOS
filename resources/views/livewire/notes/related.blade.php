<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\Links;
use App\Support\Notes\NoteHelper;
use App\Support\Search\DocumentSearch;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * "Related" on a page: entries about the same thing, and on request what paperless, the drives and
 * the mails have on it (each loaded on its own, see SearchSourceController).
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $noteId;

    public function mount(int $noteId): void
    {
        $this->resolveHousehold();
        $this->noteId = $noteId;
        $this->note();
    }

    public function placeholder(): string
    {
        return '<div class="min-h-10"></div>';
    }

    private function note(): Item
    {
        return Item::query()->ofType(Item::TYPE_NOTE)->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->with('tags')->find($this->noteId) ?? abort(404);
    }

    public function link(int $id): void
    {
        abort_unless(Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->whereKey($id)->exists(), 404);
        Links::addManual(Links::ITEM, $this->note()->id, Links::ITEM, $id, (int) $this->householdId, Auth::id());
        $this->dispatch('toast', message: __('Linked.'));
    }

    public function with(): array
    {
        $helper = new NoteHelper($this->note(), Auth::user());

        return [
            'related' => $helper->related()->map(fn (Item $item) => ['id' => $item->id] + Links::itemNode($item)),
            'query' => $helper->query(),
            'sources' => $helper->query() !== '' ? DocumentSearch::sources(Auth::user()) : [],
        ];
    }
}; ?>

<div>
    @if ($related->isNotEmpty() || $sources !== [])
        <section class="border-t border-gray-100 pt-4 dark:border-gray-700" aria-labelledby="related-{{ $noteId }}">
            <h2 id="related-{{ $noteId }}" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Related') }}</h2>
            @if ($related->isNotEmpty())
                <ul class="mt-2 space-y-1">
                    @foreach ($related as $node)
                        <li wire:key="related-{{ $node['id'] }}" class="flex items-center gap-2 rounded-md px-2 text-sm hover:bg-gray-50 dark:hover:bg-gray-700/50">
                            <a href="{{ $node['url'] }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-2 py-2 text-gray-900 dark:text-gray-100"><span aria-hidden="true">{{ $node['icon'] }}</span><span class="truncate">{{ $node['title'] }}</span><span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $node['kind'] }}</span></a>
                            <button type="button" wire:click="link({{ $node['id'] }})" class="shrink-0 py-2 text-xs text-indigo-600 hover:underline dark:text-indigo-400" aria-label="{{ __('Link with “:page”', ['page' => $node['title']]) }}">{{ __('Link up') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($sources !== [])
                <div wire:ignore class="mt-2" x-data="{ open: null, html: {}, async load(key, url) { this.open = this.open === key ? null : key; if (this.html[key] || ! this.open) return; this.html[key] = @js('<p class="px-4 py-2 text-sm text-gray-500">'.e(__('Searching …')).'</p>'); try { const answer = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }); if (! answer.ok) throw 0; this.html[key] = await answer.text(); } catch (e) { this.html[key] = @js('<p class="px-4 py-2 text-sm text-gray-500">'.e(__('Not reachable at the moment.')).'</p>'); } } }">
                    <div class="flex flex-wrap gap-2">
                        @foreach ($sources as $key => $source)
                            <button type="button" data-url="{{ route('search.source', [$key, 'q' => $query]) }}" x-on:click="load('{{ $key }}', $el.dataset.url)" x-bind:aria-expanded="open === '{{ $key }}'" class="min-h-9 rounded-full px-3 py-1.5 text-sm ring-1 ring-gray-200 dark:ring-gray-700" x-bind:class="open === '{{ $key }}' ? 'bg-gray-900 text-white dark:bg-gray-100 dark:text-gray-900' : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700'">{{ $source }}</button>
                        @endforeach
                    </div>
                    <div x-show="open" x-cloak x-html="html[open] ?? ''" class="mt-2 overflow-hidden rounded-xl bg-gray-50 dark:bg-gray-900/40"></div>
                </div>
            @endif
        </section>
    @endif
</div>
