<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Notes\NoteTidy;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Tidying up pages and notes: empty ones, several with the same title, quick notes nobody filed.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    /**
     * @var array<string, string>
     */
    protected $listeners = ['note-filed' => '$refresh'];

    private function tidy(): NoteTidy
    {
        return new NoteTidy(Auth::user(), (int) $this->householdId);
    }

    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->tidy()->find($id) ?? abort(404));
    }

    public function deleteEmpty(): void
    {
        $tidy = $this->tidy();
        $tidy->empty()->each(fn ($page) => $tidy->delete($page->id));
    }

    public function merge(int $id): void
    {
        $page = $this->tidy()->merge($id) ?? abort(404);
        $this->dispatch('toast', message: __('Merged into “:page”.', ['page' => $page->title]));
    }

    public function with(): array
    {
        $tidy = $this->tidy();

        return ['empty' => $tidy->empty(), 'duplicates' => $tidy->duplicates(), 'unfiled' => $tidy->unfiled()];
    }
}; ?>

@php
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $action = 'min-h-10 shrink-0 text-sm underline';
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Tidy up pages')" /></x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            <a href="{{ route('notes.index') }}" wire:navigate class="inline-block py-1 text-sm text-gray-600 hover:underline dark:text-gray-400">← {{ __('Notes') }}</a>

            @if ($empty->isEmpty() && $duplicates->isEmpty() && $unfiled->isEmpty())
                <x-empty-state icon="check-circle" :title="__('Everything is tidy')" :text="__('No empty pages, nothing twice, nothing left lying around.')" />
            @endif

            @if ($duplicates->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="tidy-double">
                    <h3 id="tidy-double" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Same title') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Merging puts texts, files, tags and subpages into the oldest page. Nothing is lost.') }}</p>
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($duplicates as $pages)
                            <li wire:key="double-{{ $pages[0]->id }}" class="flex items-start gap-3 py-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium text-gray-900 dark:text-gray-100">{{ $pages[0]->title }}</p>
                                    <ul class="mt-1 space-y-1 text-sm text-gray-600 dark:text-gray-400">
                                        @foreach ($pages as $page)
                                            <li class="truncate"><a href="{{ route('pages.index', ['item' => $page->id]) }}" wire:navigate class="hover:underline">{{ $page->created_at?->translatedFormat('j. M Y') }}: {{ \Illuminate\Support\Str::limit(trim(strip_tags($page->body())), 70) ?: __('empty') }}</a></li>
                                        @endforeach
                                    </ul>
                                </div>
                                <button type="button" wire:click="merge({{ $pages[0]->id }})" wire:confirm="{{ __('Merge these pages?') }}" class="{{ $action }} text-indigo-600 dark:text-indigo-400">{{ __('Merge') }}</button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($empty->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="tidy-empty">
                    <div class="flex items-center justify-between gap-3">
                        <h3 id="tidy-empty" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Empty pages') }}</h3>
                        @if ($empty->count() > 1)<button type="button" wire:click="deleteEmpty" wire:confirm="{{ trans_choice('Delete :count empty page?|Delete :count empty pages?', $empty->count()) }}" class="{{ $action }} text-red-600 dark:text-red-400">{{ __('Delete all') }}</button>@endif
                    </div>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($empty as $page)
                            <li wire:key="empty-{{ $page->id }}" class="flex items-center gap-3 py-1">
                                <a href="{{ route('pages.index', ['item' => $page->id]) }}" wire:navigate class="min-w-0 flex-1 truncate text-gray-900 hover:underline dark:text-gray-100">{{ $page->title }}</a>
                                <button type="button" wire:click="delete({{ $page->id }})" class="{{ $action }} text-gray-600 hover:text-red-600 dark:text-gray-400">{{ __('Delete') }}</button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($unfiled->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="tidy-unfiled">
                    <h3 id="tidy-unfiled" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Not filed for a month') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($unfiled as $page)
                            <li wire:key="unfiled-{{ $page->id }}" class="py-3">
                                <div class="flex items-center gap-3">
                                    <a href="{{ route('pages.index', ['item' => $page->id]) }}" wire:navigate class="min-w-0 flex-1 truncate text-gray-900 hover:underline dark:text-gray-100">{{ $page->title }}</a>
                                    <button type="button" wire:click="delete({{ $page->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question($page, __('Delete this note?'))) wire:confirm="{{ $undoQuestion }}" @endif class="{{ $action }} text-gray-600 hover:text-red-600 dark:text-gray-400">{{ __('Delete') }}</button>
                                </div>
                                <livewire:notes.suggestions :note-id="$page->id" lazy :key="'tidy-suggest-'.$page->id" />
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</div>
