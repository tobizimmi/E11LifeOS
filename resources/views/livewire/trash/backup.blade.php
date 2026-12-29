<?php

use App\Support\Backup\BackupSearch;
use App\Support\Security\Vault;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * For administrators: one record out of a backup instead of the whole database.
 */
new class extends Component
{
    public string $source = '';

    public string $kind = 'Item';

    public string $words = '';

    /** @var list<array{id: int, title: string, state: string, at: ?string}>|null */
    public ?array $found = null;

    public function boot(): void
    {
        abort_unless(Auth::user()?->isAdmin() ?? false, 403);
    }

    public function mount(): void
    {
        $this->source = (string) array_key_first(BackupSearch::sources());
    }

    public function find(): void
    {
        Vault::demand(Auth::user());
        $this->validate(['source' => ['required', 'string'], 'kind' => ['required', 'string'], 'words' => ['nullable', 'string', 'max:100']]);
        $this->allowMoreTime();
        $this->found = BackupSearch::find(Auth::user(), $this->source, $this->kind, $this->words);
    }

    public function updated(string $name): void
    {
        if ($name !== 'found') {
            $this->found = null;
        }
    }

    public function take(int $id): void
    {
        Vault::demand(Auth::user());
        $this->allowMoreTime();
        $where = BackupSearch::take(Auth::user(), $this->source, $this->kind, $id);
        $this->dispatch('toast', message: match ($where) {
            'trash' => __('It is in the trash now, under “Deleted”. From there you bring it back.'),
            'changed' => __('The values of that day are under “Changed” now. There you compare and bring them back.'),
            'page' => __('The text of that day is among the versions of the page now.'),
            'recipe' => __('The recipe of that day is among its earlier versions now.'),
            default => __('Nothing differs from today.'),
        }, stay: true);
        $this->dispatch('backup-taken');
    }

    public function with(): array
    {
        return ['sources' => BackupSearch::sources(), 'kinds' => BackupSearch::kinds()];
    }

    /** Only in the browser: on the command line there is no limit, and one set here would end the whole process. */
    private function allowMoreTime(): void
    {
        if (! app()->runningInConsole()) {
            set_time_limit(120);
        }
    }
}; ?>

<div class="space-y-4">
    @if ($sources === [])
        <div class="rounded-2xl bg-white p-8 text-center text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('There is no backup on this server yet.') }}</div>
    @else
        <form wire:submit="find" class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <x-input-label for="backup-source" :value="__('State of')" />
                    <select wire:model.live="source" id="backup-source" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach ($sources as $key => $backup)
                            <option value="{{ $key }}">{{ $backup['at']->translatedFormat('D, j. M Y, H:i') }}{{ $backup['files'] ? '' : ' · '.__('without files') }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="backup-kind" :value="__('What')" />
                    <select wire:model.live="kind" id="backup-kind" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach ($kinds as $key => $label)
                            <option value="{{ $key }}">{{ $key === 'Item' ? __('Page, note, task or entry') : $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div>
                <x-input-label for="backup-words" :value="__('Name contains')" />
                <x-text-input wire:model="words" id="backup-words" class="mt-1 block w-full" />
            </div>
            <x-primary-button wire:loading.attr="disabled" wire:target="find,take"><span wire:loading.remove wire:target="find">{{ __('Search in the backup') }}</span><span wire:loading wire:target="find">{{ __('Searching …') }}</span></x-primary-button>
        </form>

        @if ($found === [])
            <div class="rounded-2xl bg-white p-8 text-center text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('Nothing found.') }}</div>
        @elseif ($found !== null)
            <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                @foreach ($found as $hit)
                    <li wire:key="hit-{{ $hit['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                        <div class="min-w-0 flex-1 basis-48">
                            <p class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $hit['title'] }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ match ($hit['state']) { 'missing' => __('Does not exist today'), 'different' => __('Looks different today'), default => __('Same as today') } }}@if ($hit['at']) · {{ __('changed :day', ['day' => \Illuminate\Support\Carbon::parse($hit['at'])->translatedFormat('j. M Y')]) }}@endif</p>
                        </div>
                        @if ($hit['state'] !== 'same')
                            <button type="button" wire:click="take({{ $hit['id'] }})" wire:loading.attr="disabled" class="min-h-10 rounded-lg px-3 text-sm font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">{{ __('Fetch') }}</button>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if (count($found) === \App\Support\Backup\BackupSearch::MOST)
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Only the newest :count are shown. Search for part of the name.', ['count' => count($found)]) }}</p>
            @endif
        @endif
    @endif
</div>
