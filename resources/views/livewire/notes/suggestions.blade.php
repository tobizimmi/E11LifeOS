<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\Links;
use App\Support\Notes\NoteHelper;
use App\Support\PageMover;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Below a quick note: where it could be filed, which tags and pages fit – each taken over with one tap.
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

    public function file(int $parentId): void
    {
        $note = $this->note();
        abort_unless(PageMover::parentIsAllowed($note, $parentId, Auth::user(), (int) $this->householdId), 404);
        $undo = ['id' => $note->id, 'space' => $note->space_id];
        $note->update(['space_id' => null, 'parent_id' => $parentId, 'position' => PageMover::positionForNewChild((int) $this->householdId, $parentId)]);

        $this->dispatch('note-filed');
        $this->dispatch('toast', message: __('Filed under “:page”.', ['page' => Item::find($parentId)?->title]), action: ['label' => __('Undo'), 'event' => 'note-unfile', 'params' => $undo]);
    }

    public function addTag(string $name): void
    {
        $note = $this->note();
        abort_unless(in_array($name, (new NoteHelper($note, Auth::user()))->tags(), true), 422);
        $note->syncTagNames([...$note->tags->pluck('name')->all(), $name]);
        $this->dispatch('note-filed');
    }

    public function link(int $id): void
    {
        abort_unless(Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->whereKey($id)->exists(), 404);
        Links::addManual(Links::ITEM, $this->note()->id, Links::ITEM, $id, (int) $this->householdId, Auth::id());
    }

    public function with(): array
    {
        $note = $this->note();
        $helper = new NoteHelper($note, Auth::user());

        $parents = $helper->parents();

        // A page offered as the place to file under need not be offered again as a link.
        return ['parents' => $parents, 'tags' => $helper->tags(), 'links' => $helper->links()->reject(fn (Item $page): bool => $parents->contains('id', $page->id))];
    }
}; ?>

@php($chip = 'inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full bg-indigo-50 px-3 py-1.5 text-sm text-indigo-800 hover:bg-indigo-100 active:scale-[0.98] dark:bg-indigo-900/40 dark:text-indigo-200 dark:hover:bg-indigo-900/70')
<div>
    @if ($parents->isNotEmpty() || $tags !== [] || $links->isNotEmpty())
        <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="{{ __('Suggestions') }}">
            @foreach ($parents as $parent)
                <button type="button" wire:click="file({{ $parent->id }})" wire:key="p-{{ $parent->id }}" class="{{ $chip }}"><x-icon name="folder" class="size-4 shrink-0" /><span class="truncate">{{ __('File under “:page”', ['page' => $parent->title]) }}</span></button>
            @endforeach
            @foreach ($tags as $tag)
                <button type="button" wire:click="addTag({{ \Illuminate\Support\Js::from($tag) }})" wire:key="t-{{ $tag }}" class="{{ $chip }}"><x-icon name="tag" class="size-4 shrink-0" /><span class="truncate">{{ $tag }}</span></button>
            @endforeach
            @foreach ($links as $page)
                <button type="button" wire:click="link({{ $page->id }})" wire:key="l-{{ $page->id }}" class="{{ $chip }}"><x-icon name="link" class="size-4 shrink-0" /><span class="truncate">{{ __('Link with “:page”', ['page' => $page->title]) }}</span></button>
            @endforeach
        </div>
    @endif
</div>
