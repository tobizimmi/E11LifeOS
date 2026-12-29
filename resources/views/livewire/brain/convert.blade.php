<?php

use App\Livewire\Concerns\AddsUploads;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Support\AiException;
use App\Support\NoteMarkdown;
use App\Support\SourceAi;
use App\Support\SourceConversion;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * From a photo, a PDF, a text or a web address to a table or a page, with a look at it before anything is saved.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold, AddsUploads;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $files = [];

    public string $text = '';

    public string $link = '';

    /** What it should become: "table", "page" or empty for whatever fits. */
    #[Url(except: '')]
    public string $wish = '';

    /**
     * What the AI read; every part can be corrected.
     *
     * @var array{kind: string, title: string, icon: string, columns: array<int, array{name: string, type: string}>, rows: array<int, array<int, string>>, body: string}|null
     */
    public ?array $proposal = null;

    public bool $private = false;

    /** A table the lines are added to; empty = a new one. */
    #[Url(as: 'into', except: '')]
    public string $collectionId = '';

    public ?string $failure = null;

    public function read(): void
    {
        $this->failure = null;
        $this->validate([
            'files' => ['array', 'max:'.SourceConversion::MOST_FILES], 'files.*' => SourceConversion::fileRules(), 'text' => ['nullable', 'string', 'max:'.SourceAi::MOST_TEXT],
            'link' => ['nullable', 'string', 'max:2000', 'regex:/^https?:\/\/\S+$/i'], 'wish' => ['nullable', 'in:table,page'],
        ], ['link.regex' => __('Please enter a valid web address (https://…).')], ['files.*' => __('File'), 'text' => __('Text')]);

        try {
            $this->proposal = SourceConversion::read($this->currentUser(), array_values($this->files), $this->text, $this->link, $this->wish);
        } catch (AiException $exception) {
            $this->failure = $exception->getMessage();
        }
    }

    public function removeFile(int $index): void
    {
        unset($this->files[$index]);
        $this->files = array_values($this->files);
    }

    public function removeRow(int $index): void
    {
        unset($this->proposal['rows'][$index]);
        $this->proposal['rows'] = array_values($this->proposal['rows'] ?? []);
    }

    public function removeColumn(int $index): void
    {
        // The first one names the entries.
        if ($index === 0 || ! isset($this->proposal['columns'][$index])) {
            return;
        }

        array_splice($this->proposal['columns'], $index, 1);
        $this->proposal['rows'] = array_map(function (array $row) use ($index): array {
            array_splice($row, $index, 1);

            return $row;
        }, $this->proposal['rows']);
    }

    public function startOver(): void
    {
        $this->reset('proposal', 'failure');
    }

    public function save(): void
    {
        abort_if($this->proposal === null, 422);
        // What comes back from the browser is checked like what the AI said.
        $proposal = SourceAi::clean($this->proposal);

        if ($proposal['kind'] === SourceAi::TABLE && $proposal['rows'] === []) {
            $this->failure = __('There are no lines to save.');

            return;
        }

        $saved = SourceConversion::save($this->currentUser(), (int) $this->householdId, $proposal, $this->private, ctype_digit($this->collectionId) ? (int) $this->collectionId : null);
        $this->reset('files', 'text', 'link', 'proposal');
        session()->flash('toast', ['message' => __('Saved.'), 'action' => null]);
        $saved instanceof Collection
            ? $this->redirectRoute('collections.show', ['collection' => $saved->id, 'view' => 'table'], navigate: true)
            : $this->redirectRoute('pages.index', ['item' => $saved->id], navigate: true);
    }

    public function with(): array
    {
        return [
            'aiAvailable' => SourceAi::isConfigured(),
            'targets' => $this->proposal !== null && $this->proposal['kind'] === SourceAi::TABLE ? SourceConversion::targets($this->currentUser(), (int) $this->householdId)->orderBy('name')->get(['id', 'name', 'icon', 'visibility']) : collect(),
            'bodyHtml' => $this->proposal !== null ? NoteMarkdown::plainToHtml((string) $this->proposal['body']) : '',
        ];
    }
}; ?>

@php
    $field = 'block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
    $card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-6 dark:bg-gray-800';
    $types = ['text' => __('Text'), 'number' => __('Number'), 'date' => __('Date'), 'select' => __('Choice'), 'checkbox' => __('Tick box'), 'url' => __('Web address'), 'email' => __('Email'), 'phone' => __('Phone')];
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('Make a table or page')" :subtitle="__('From a photo, a PDF, a text or a web page')" :back="[route('brain.ask'), __('Ask your Second Brain')]" />
    </x-slot>

    <div class="mx-auto max-w-4xl space-y-4 px-4 py-6 sm:px-6 lg:px-8">
        @if ($failure)<p class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300" role="alert">{{ $failure }}</p>@endif

        @if (! $aiAvailable)
            <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">{{ \App\Support\StructuredAi::providerConfigured() ? __('This AI function has been switched off by the administrator.') : __('The AI is not set up on this server (ANTHROPIC_API_KEY).') }}</p>
        @elseif ($proposal === null)
            <form wire:submit="read" class="{{ $card }} space-y-5">
                <div>
                    <label for="convert-files" class="block text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('Photos or PDF') }}</label>
                    <input id="convert-files" type="file" wire:model="files" multiple accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" class="mt-1 block w-full text-sm text-gray-700 file:me-3 file:min-h-11 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-4 file:font-medium file:text-indigo-700 dark:text-gray-300 dark:file:bg-gray-700 dark:file:text-gray-100">
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Up to :count, for example a receipt, a price list, a page from a book or a list on paper.', ['count' => SourceConversion::MOST_FILES]) }}</p>
                    <p wire:loading wire:target="files" class="text-xs text-gray-500 dark:text-gray-400">{{ __('Uploading …') }}</p>
                    @foreach ($files as $index => $file)
                        <span wire:key="file-{{ $index }}" class="me-2 mt-2 inline-flex items-center gap-1 rounded-full bg-gray-100 py-1 ps-3 pe-1 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-200">{{ $file->getClientOriginalName() }} <button type="button" wire:click="removeFile({{ $index }})" class="flex h-6 w-6 items-center justify-center" aria-label="{{ __('Remove') }}">×</button></span>
                    @endforeach
                    <x-input-error :messages="[...$errors->get('files'), ...collect($errors->get('files.*'))->flatten()->all()]" class="mt-1" />
                </div>
                <div>
                    <label for="convert-text" class="block text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('or paste a text') }}</label>
                    <textarea id="convert-text" wire:model="text" rows="6" class="{{ $field }} mt-1" placeholder="{{ __('A list, an e-mail, an article …') }}"></textarea>
                    <x-input-error :messages="$errors->get('text')" class="mt-1" />
                </div>
                <div>
                    <label for="convert-link" class="block text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('or a web address') }}</label>
                    <input id="convert-link" type="url" wire:model="link" class="{{ $field }} mt-1" placeholder="https://">
                    <x-input-error :messages="$errors->get('link')" class="mt-1" />
                </div>
                <fieldset>
                    <legend class="text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('What should it become?') }}</legend>
                    <div class="mt-1 grid grid-cols-3 gap-2">
                        @foreach (['' => '✨ '.__('Whatever fits'), 'table' => '▤ '.__('Table'), 'page' => '📄 '.__('Page')] as $key => $label)
                            <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-lg px-2 text-center text-sm ring-1 ring-gray-200 has-checked:bg-indigo-50 has-checked:font-medium has-checked:text-indigo-800 has-checked:ring-indigo-500 dark:text-gray-200 dark:ring-gray-700 dark:has-checked:bg-indigo-900/40 dark:has-checked:text-indigo-100"><input type="radio" wire:model="wish" value="{{ $key }}" class="sr-only">{{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="flex flex-wrap items-center gap-3">
                    <x-primary-button wire:loading.attr="disabled" wire:target="read, files">{{ __('Read it') }}</x-primary-button>
                    <span wire:loading wire:target="read" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Being read, this can take half a minute …') }}</span>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('What you choose here is sent to the Claude API (Anthropic) to be read. You see the result first; only then is it saved.') }}</p>
            </form>
        @else
            <form wire:submit="save" class="{{ $card }} space-y-5">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Please check it. You can change everything here; mistakes in reading do happen.') }}</p>
                <div class="flex gap-2">
                    <input type="text" wire:model="proposal.icon" maxlength="16" aria-label="{{ __('Icon') }}" class="{{ $field }} w-16! text-center">
                    <input type="text" wire:model="proposal.title" maxlength="100" aria-label="{{ __('Name') }}" class="{{ $field }} font-semibold">
                </div>

                @if ($proposal['kind'] === 'table')
                    <div class="-mx-4 overflow-x-auto px-4 sm:-mx-6 sm:px-6">
                        <table class="min-w-full text-sm">
                            <thead>
                                <tr>
                                    @foreach ($proposal['columns'] as $index => $column)
                                        <th wire:key="column-{{ $index }}-{{ count($proposal['columns']) }}" class="min-w-[9rem] pb-2 pe-2 text-start align-top font-normal">
                                            <input type="text" wire:model="proposal.columns.{{ $index }}.name" maxlength="100" aria-label="{{ __('Name of the column') }}" class="{{ $field }} font-medium">
                                            <span class="mt-1 flex items-center gap-1">
                                                @if ($index === 0)<span class="px-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Names the entry') }}</span>@else
                                                    <select wire:model="proposal.columns.{{ $index }}.type" aria-label="{{ __('Kind of column') }}" class="{{ $field }} py-1 text-xs">@foreach ($types as $type => $typeName)<option value="{{ $type }}">{{ $typeName }}</option>@endforeach</select>
                                                    <button type="button" wire:click="removeColumn({{ $index }})" class="p-1.5 text-gray-500 hover:text-red-600" aria-label="{{ __('Remove column') }}"><x-icon name="x-mark" class="h-4 w-4" /></button>
                                                @endif
                                            </span>
                                        </th>
                                    @endforeach
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($proposal['rows'] as $row => $cells)
                                    <tr wire:key="row-{{ $row }}-{{ count($proposal['rows']) }}-{{ count($proposal['columns']) }}">
                                        @foreach ($proposal['columns'] as $index => $column)<td class="pb-1 pe-2"><input type="text" wire:model="proposal.rows.{{ $row }}.{{ $index }}" aria-label="{{ $column['name'] }}" class="{{ $field }} py-1.5"></td>@endforeach
                                        <td><button type="button" wire:click="removeRow({{ $row }})" class="p-2 text-gray-500 hover:text-red-600" aria-label="{{ __('Remove line') }}"><x-icon name="trash" class="h-4 w-4" /></button></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':count line|:count lines', count($proposal['rows'])) }}</p>
                    @if (trim((string) $proposal['body']) !== '')<div class="note-content rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-900/40">{!! $bodyHtml !!}</div>@endif
                    <label class="block text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('Save as') }}
                        <select wire:model.live="collectionId" class="{{ $field }} mt-1">
                            <option value="">＋ {{ __('New table') }}</option>
                            @foreach ($targets as $target)<option value="{{ $target->id }}">{{ __('Add to “:name”', ['name' => $target->name]) }}</option>@endforeach
                        </select>
                    </label>
                    @if ($collectionId !== '')<p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Columns with the same name go together, others are added.') }}</p>@endif
                @else
                    <div x-data="{ change: false }">
                        <div x-show="! change" class="note-content max-h-[60vh] overflow-y-auto rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">{!! $bodyHtml !!}</div>
                        <textarea x-show="change" x-cloak wire:model="proposal.body" rows="16" aria-label="{{ __('Content') }}" class="{{ $field }} font-mono"></textarea>
                        <button type="button" x-on:click="change = ! change; if (! change) $wire.$refresh()" class="mt-2 min-h-9 text-sm text-indigo-700 underline dark:text-indigo-300"><span x-show="! change">{{ __('Change the text') }}</span><span x-show="change" x-cloak>{{ __('Show it') }}</span></button>
                    </div>
                @endif

                @if ($collectionId === '')<x-private-checkbox id="convert-private" wire:model="private" />@endif
                <div class="flex flex-wrap gap-2">
                    <x-primary-button wire:loading.attr="disabled" wire:target="save">{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="startOver">{{ __('Try again') }}</x-secondary-button>
                </div>
            </form>
        @endif
    </div>
</div>
