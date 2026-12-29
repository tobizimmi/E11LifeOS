<?php

use App\Models\RecordVersion;
use App\Models\TrashEntry;
use App\Support\RecordHistory;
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

    /** "" = deleted, "changed" = earlier values */
    #[Url(except: '')]
    public string $view = '';

    public function bringBack(int $id): void
    {
        $version = RecordHistory::of(Auth::user())->findOrFail($id);
        $title = $version->title;
        $this->dispatch('toast', message: RecordHistory::restore($version) ? __('Back again: :title', ['title' => $title]) : __('It is not there any more. Look in the trash.'));
    }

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
        if ($this->view === 'backup') {
            return ['entries' => collect(), 'versions' => collect(), 'more' => false, 'any' => false, 'own' => false];
        }

        if ($this->view === 'changed') {
            $versions = RecordHistory::of(Auth::user())->with('user:id,name')->latest('id')->limit(1000)->get();
            $found = trim($this->search) === '' ? $versions : $versions->filter(fn (RecordVersion $version): bool => mb_stripos($version->title.' '.Trash::kind($version)['label'], trim($this->search)) !== false)->values();

            return ['entries' => collect(), 'versions' => $found->take($this->shown), 'more' => $found->count() > $this->shown, 'any' => $versions->isNotEmpty(), 'own' => false];
        }

        $entries = Trash::of(Auth::user())->with('user:id,name')->latest('id')->limit(2000)->get();
        $found = trim($this->search) === '' ? $entries : $entries->filter(fn (TrashEntry $entry): bool => mb_stripos($entry->title.' '.Trash::kind($entry)['label'], trim($this->search)) !== false)->values();

        return ['entries' => $found->take($this->shown), 'versions' => collect(), 'more' => $found->count() > $this->shown, 'any' => $entries->isNotEmpty(), 'own' => $entries->contains('user_id', Auth::id())];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Trash')" :back="[route('profile').'#tab-data', __('Your data')]" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-3xl space-y-4 px-4 sm:px-6 lg:px-8">
            <div class="flex rounded-xl bg-gray-200/70 p-1 text-sm dark:bg-gray-700/60" role="group" aria-label="{{ __('What to show') }}">
                @foreach (['' => __('Deleted'), 'changed' => __('Changed')] + (auth()->user()->isAdmin() ? ['backup' => __('Backup')] : []) as $key => $label)
                    <button type="button" wire:click="$set('view', '{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}" class="min-h-10 flex-1 rounded-lg font-medium {{ $view === $key ? 'bg-white text-gray-900 shadow-xs dark:bg-gray-800 dark:text-gray-100' : 'text-gray-600 dark:text-gray-300' }}">{{ $label }}</button>
                @endforeach
            </div>
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $view === 'backup' ? __('Older than 30 days, or gone for good? Fetch a single record out of a backup of this server. Nothing of today is overwritten.') : ($view === 'changed' ? __('What stood in a field before it was changed or emptied stays here for 30 days. Pages and recipes keep their earlier versions themselves.') : __('What you delete stays here for 30 days with its files. What the whole household could see, everyone in it can bring back.')) }}</p>

            @if ($view === 'backup')
                <livewire:trash.backup />
            @endif

            @if ($any)
                <div class="flex flex-wrap items-center gap-3">
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search the trash …') }}" aria-label="{{ __('Search the trash …') }}" class="min-w-0 flex-1 rounded-xl border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    @if ($own)
                        <button type="button" wire:click="emptyOwn" wire:confirm="{{ __('Delete everything you put into the trash for good?') }}" class="min-h-11 text-sm text-red-600 underline dark:text-red-400">{{ __('Empty the trash') }}</button>
                    @endif
                </div>
            @endif

            @if ($view === 'changed' && $versions->isNotEmpty())
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                    @foreach ($versions as $version)
                        @php($kind = \App\Support\Trash::kind($version))
                        <li wire:key="version-{{ $version->id }}" class="flex flex-wrap items-start gap-x-4 gap-y-2 px-4 py-3">
                            <span class="text-xl" aria-hidden="true">{{ $kind['icon'] }}</span>
                            <div class="min-w-0 flex-1 basis-48">
                                <p class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $version->title }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $kind['label'] }} · {{ $version->created_at?->translatedFormat('j. M, H:i') }}@if ($version->user_id !== auth()->id() && $version->user) · {{ $version->user->name }}@endif</p>
                                <dl class="mt-1.5 space-y-1 text-sm">
                                    @forelse (\App\Support\RecordHistory::describe($version) as $row)
                                        <div>
                                            <dt class="inline font-medium text-gray-700 dark:text-gray-300">{{ $row['label'] }}:</dt>
                                            <dd class="inline whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $row['before'] !== '' ? $row['before'] : '…' }} <span class="text-gray-500 dark:text-gray-400">({{ __('now') }}: {{ $row['now'] !== '' ? \Illuminate\Support\Str::limit($row['now'], 80) : __('empty') }})</span></dd>
                                        </div>
                                    @empty
                                        <div class="text-gray-500 dark:text-gray-400">{{ __('It is not there any more. Look in the trash.') }}</div>
                                    @endforelse
                                </dl>
                            </div>
                            <button type="button" wire:click="bringBack({{ $version->id }})" wire:confirm="{{ __('Bring these values back? What stands there now is kept as an earlier version.') }}" class="min-h-10 rounded-lg px-3 text-sm font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">{{ __('Restore') }}</button>
                        </li>
                    @endforeach
                </ul>
                @if ($more)
                    <button type="button" wire:click="$set('shown', {{ $shown + 50 }})" class="min-h-11 w-full text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Show more') }}</button>
                @endif
            @elseif ($view !== 'backup' && $entries->isEmpty())
                <div class="rounded-2xl bg-white p-8 text-center text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ $any ? __('Nothing found.') : ($view === 'changed' ? __('Nothing has been changed yet.') : __('The trash is empty.')) }}</div>
            @elseif ($view !== 'backup')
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
