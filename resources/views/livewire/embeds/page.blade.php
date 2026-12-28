<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\ProvidesLinkTargets;
use App\Livewire\Concerns\StoresAttachments;
use App\Models\Attachment;
use App\Models\Item;
use App\Support\InsertableLists;
use App\Support\NoteMarkdown;
use App\Support\PageRevisions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * The content of another page, shown in this one: written once, up to date everywhere it stands.
 */
new class extends Component
{
    use InteractsWithHousehold;
    use ProvidesLinkTargets;
    use StoresAttachments;
    use WithFileUploads;

    #[Locked]
    public int $sourceId;

    public bool $editing = false;

    public string $body = '';

    /** File picked in the editor (see storeAttachment). */
    public $attachmentUpload = null;

    /** The text the edit began with, to notice changes made meanwhile. */
    #[Locked]
    public string $before = '';

    private function source(): Item
    {
        return $this->findVisibleItem(Item::TYPE_NOTE, $this->sourceId);
    }

    public function toggleTask(int $index): void
    {
        $page = $this->source();
        $body = NoteMarkdown::toggleTask($page->body(), $index);

        if ($body !== null) {
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);
        }
    }

    public function edit(): void
    {
        $this->body = $this->before = $this->source()->body();
        $this->resetValidation();
        $this->editing = true;
    }

    public function save(): void
    {
        $this->validate(['body' => ['nullable', 'string', 'max:100000']]);
        $page = $this->source();

        if ($page->body() !== $this->before) {
            $this->addError('body', __('Someone changed this text in the meantime. Copy yours, close and try again.'));

            return;
        }

        PageRevisions::record($page, Auth::user(), (string) $page->title, $this->body);
        $page->update(['content' => ['body' => $this->body] + ($page->content ?? [])]);
        Attachment::attachReferencedTo($page, Auth::user());
        $this->editing = false;
    }

    /**
     * @return array{markdown: string, url: string, name: string, isImage: bool}
     */
    public function storeAttachment(): array
    {
        return $this->storeAttachmentFor($this->source());
    }

    /**
     * @return list<array{key: string, group: string, icon: string, name: string, count: int, live: bool}>
     */
    public function insertableLists(): array
    {
        return InsertableLists::options(Auth::user(), (int) $this->householdId);
    }

    public function listMarkdown(string $key, bool $live = false): string
    {
        return InsertableLists::markdown(Auth::user(), (int) $this->householdId, mb_substr($key, 0, 60), $live) ?? abort(404);
    }

    public function with(): array
    {
        $page = $this->visibleItems(Item::TYPE_NOTE)->find($this->sourceId);

        return ['page' => $page,
            'html' => $page && ! $this->editing ? NoteMarkdown::toHtml($page, Auth::user(), interactiveTasks: true, nested: true) : '',
            'pageTitles' => $this->editing ? $this->visibleItems(Item::TYPE_NOTE)->orderBy('title')->pluck('title')->unique()->values()->all() : []];
    }
}; ?>

<section class="page-live">
    @if (! $page)
        <p class="p-3 text-sm text-gray-500 dark:text-gray-400">📄 {{ __('This page is no longer available.') }}</p>
    @else
        <div class="flex items-center justify-between gap-3 px-3 pt-3">
            <a href="{{ route('pages.index', ['item' => $page->id]) }}" wire:navigate class="min-w-0 truncate text-sm font-semibold text-gray-700 hover:underline dark:text-gray-200">{{ $page->displayIcon() }} {{ $page->title }}</a>
            @unless ($editing)
                <button type="button" wire:click="edit" class="shrink-0 rounded-full p-2 text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}: {{ $page->title }}"><x-icon name="pencil" class="h-4 w-4" /></button>
            @endunless
        </div>
        @if ($editing)
            <form wire:submit="save" class="space-y-2 p-3">
                <x-body-editor :page-titles="$pageTitles" :label="__('Text')" wire:key="embed-editor-{{ $sourceId }}" />
                <x-input-error :messages="$errors->get('body')" />
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('The change appears on every page that shows this block.') }}</p>
                <div class="flex gap-2">
                    <x-primary-button type="submit">{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('editing', false)">{{ __('Cancel') }}</x-secondary-button>
                </div>
            </form>
        @elseif (trim($page->body()) === '')
            <p class="p-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing here yet.') }}</p>
        @else
            <div class="note-content p-3">{!! $html !!}</div>
        @endif
    @endif
</section>
