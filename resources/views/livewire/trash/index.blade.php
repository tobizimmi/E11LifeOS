<?php

use App\Models\TrashEntry;
use App\Support\Trash;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * What was deleted during the last 30 days, to bring back or to remove for good.
 */
new #[Layout('layouts.app')] class extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    public int $shown = 50;

    public function restore(int $id): void
    {
        $entry = Trash::of(Auth::user())->findOrFail($id);
        $title = $entry->title;
        $this->dispatch('toast', message: Trash::restore($entry) ? __('Back again: :title', ['title' => $title]) : __('What it belonged to is gone. Bring that back first.'));
    }

    /** For good: only by the member who deleted it. */
    public function forget(int $id): void
    {
        Trash::forget(Trash::of(Auth::user())->where('user_id', Auth::id())->findOrFail($id));
        $this->dispatch('toast', message: __('Deleted for good.'));
    }

    public function emptyOwn(): void
    {
        Trash::of(Auth::user())->where('user_id', Auth::id())->get()->each(Trash::forget(...));
        $this->dispatch('toast', message: __('The trash is empty.'));
    }

    public function with(): array
    {
        $entries = Trash::of(Auth::user())->with('user:id,name')->latest('id')->limit(2000)->get();
        $found = trim($this->search) === '' ? $entries : $entries->filter(fn (TrashEntry $entry): bool => mb_stripos($entry->title.' '.Trash::kind($entry)['label'], trim($this->search)) !== false)->values();

        return ['entries' => $found->take($this->shown), 'more' => $found->count() > $this->shown, 'any' => $entries->isNotEmpty(), 'own' => $entries->contains('user_id', Auth::id())];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Trash')" :back="[route('profile').'#tab-data', __('Your data')]" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-3xl space-y-4 px-4 sm:px-6 lg:px-8">
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('What you delete stays here for 30 days with its files. What the whole household could see, everyone in it can bring back.') }}</p>

            @if ($any)
                <div class="flex flex-wrap items-center gap-3">
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search the trash …') }}" aria-label="{{ __('Search the trash …') }}" class="min-w-0 flex-1 rounded-xl border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    @if ($own)
                        <button type="button" wire:click="emptyOwn" wire:confirm="{{ __('Delete everything you put into the trash for good?') }}" class="min-h-11 text-sm text-red-600 underline dark:text-red-400">{{ __('Empty the trash') }}</button>
                    @endif
                </div>
            @endif

            @if ($entries->isEmpty())
                <div class="rounded-2xl bg-white p-8 text-center text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ $any ? __('Nothing found.') : __('The trash is empty.') }}</div>
            @else
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                    @foreach ($entries as $entry)
                        @php($kind = \App\Support\Trash::kind($entry))
                        <li wire:key="trash-{{ $entry->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                            <span class="text-xl" aria-hidden="true">{{ $kind['icon'] }}</span>
                            <div class="min-w-0 flex-1 basis-48">
                                <p class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $entry->title }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $kind['label'] }}@if ($entry->parts > 0) · {{ trans_choice(':count entry|:count entries', $entry->parts) }}@endif @if ($entry->files > 0) · {{ trans_choice(':count file|:count files', $entry->files) }}@endif</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->translatedFormat('j. M, H:i') }}@if ($entry->user_id !== auth()->id() && $entry->user) · {{ $entry->user->name }}@endif · {{ trans_choice(':count day left|:count days left', $entry->daysLeft()) }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button" wire:click="restore({{ $entry->id }})" wire:loading.attr="disabled" class="min-h-10 rounded-lg px-3 text-sm font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">{{ __('Restore') }}</button>
                                @if ($entry->user_id === auth()->id())
                                    <button type="button" wire:click="forget({{ $entry->id }})" wire:confirm="{{ __('Delete this for good? It cannot be brought back.') }}" class="flex h-10 w-10 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" title="{{ __('Delete for good') }}" aria-label="{{ __('Delete for good') }}: {{ $entry->title }}"><x-icon name="x-mark" class="h-4 w-4" /></button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($more)
                    <button type="button" wire:click="$set('shown', {{ $shown + 50 }})" class="min-h-11 w-full text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Show more') }}</button>
                @endif
            @endif
        </div>
    </div>
</div>
