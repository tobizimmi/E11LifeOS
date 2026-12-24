<?php

use App\Support\Search\DocumentSearch;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Hits of one outside source (paperless, drives, Google Drive, mails) in the search palette. It
 * searches by itself shortly after typing stops and answers independently of the palette.
 */
new class extends Component
{
    #[Locked]
    public string $source = '';

    #[Locked]
    public string $heading = '';

    #[Locked]
    public string $term = '';

    #[Locked]
    public bool $failed = false;

    /**
     * @var list<array{label: string, detail: string, url: string, external: bool}>
     */
    #[Locked]
    public array $hits = [];

    public function search(string $term): void
    {
        $user = Auth::user();
        $this->term = mb_substr(trim($term), 0, 200);
        $this->hits = [];
        $this->failed = false;

        // The source may have been disconnected or locked since the page was opened.
        if ($user === null || mb_strlen($this->term) < 2 || ! array_key_exists($this->source, DocumentSearch::sources($user))) {
            return;
        }

        try {
            $this->hits = DocumentSearch::search($user, $this->source, $this->term);
        } catch (Throwable $exception) {
            report($exception);
            $this->failed = true;
        }
    }
}; ?>

<div
    x-data="{ typed: '', timer: null }"
    x-on:search-typing.window="typed = $event.detail; clearTimeout(timer); if (typed.length >= 2) timer = setTimeout(() => $wire.search(typed), 450)"
    x-on:close-search.window="typed = ''; clearTimeout(timer)"
    x-show="typed.length >= 2"
    x-cloak
    class="py-2"
>
    <h4 class="px-4 py-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $heading }}</h4>
    <p x-show="typed !== $wire.term" class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400" role="status">{{ __('Searching …') }}</p>
    <div x-show="typed === $wire.term">
        @forelse ($hits as $hit)
            <a href="{{ $hit['url'] }}" @if ($hit['external']) target="_blank" rel="noopener noreferrer" @else wire:navigate @endif data-search-result x-on:click="$dispatch('close-search')" class="block px-4 py-2 text-gray-900 hover:bg-indigo-50 focus:bg-indigo-50 focus:outline-hidden dark:text-gray-100 dark:hover:bg-gray-700 dark:focus:bg-gray-700">
                <span class="block truncate">{{ $hit['label'] }}</span>
                @if ($hit['detail'] !== '')
                    <span class="line-clamp-2 text-xs break-words text-gray-500 dark:text-gray-400">{{ $hit['detail'] }}</span>
                @endif
            </a>
        @empty
            <p class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $failed ? __('Not reachable at the moment.') : __('Nothing found here.') }}</p>
        @endforelse
    </div>
</div>
