{{-- Findings and documents of a health profile (part of livewire/health/index). --}}
@php
    $kindLabels = \App\Models\HealthDocument::kindLabels();
    $words = mb_strtolower(trim($documentSearch));
    $shownDocuments = $documents
        ->when($documentKind !== '', fn ($list) => $list->where('kind', $documentKind))
        ->when($words !== '', fn ($list) => $list->filter(fn ($document) => str_contains(mb_strtolower($document->title.' '.$document->doctor.' '.$document->notes.' '.collect($document->allFiles())->pluck('original_name')->implode(' ')), $words)));
    $entryTitles = $entries->pluck('title', 'id');
@endphp

<x-drop-zone model="documentFiles" multiple :label="__('Drop findings here')" class="space-y-4">
    @if ($showDocumentForm)
        <form wire:submit="{{ $editingDocumentId ? 'updateDocument' : 'addDocuments' }}" class="grid gap-3 rounded-2xl bg-white p-5 shadow-xs sm:grid-cols-6 dark:bg-gray-800">
            <h3 class="font-semibold text-gray-900 sm:col-span-6 dark:text-gray-100">{{ $editingDocumentId ? __('Edit document') : __('Upload findings & documents') }}</h3>
            @if ($editingDocumentId && ($editing = $documents->firstWhere('id', $editingDocumentId)))
                <div class="sm:col-span-6">
                    <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('Files of this document') }}</p>
                    <ul class="mt-1 space-y-1 text-sm">
                        @foreach ($stored = $editing->allFiles() as $id => $file)
                            <li wire:key="stored-file-{{ $editing->id }}-{{ $id }}" class="flex items-center gap-2">
                                <a href="{{ route('health.documents.show', [$editing, $id]) }}" @if ($file->opensInBrowser()) target="_blank" rel="noopener" @endif class="min-w-0 truncate text-indigo-600 hover:underline dark:text-indigo-400">📎 {{ $file->original_name }}</a>
                                @if (count($stored) > 1)
                                    <button type="button" wire:click="removeStoredFile({{ $id }})" class="inline-flex items-center justify-center text-gray-500 hover:text-red-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-11" aria-label="{{ __('Remove') }}: {{ $file->original_name }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
                <div class="sm:col-span-6">
                    <label class="text-sm text-gray-700 dark:text-gray-300">{{ $editingDocumentId ? __('Add further files') : __('Files') }}
                        <input type="file" wire:model="documentFiles" multiple accept="application/pdf,image/jpeg,image/png,image/webp,.docx,.zip" class="mt-1 block w-full text-sm text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-indigo-700 dark:text-gray-300 dark:file:bg-indigo-900/40 dark:file:text-indigo-200">
                    </label>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('PDF, photo, Word or ZIP, up to 20 MB each and :count files at once. They all belong to this document.', ['count' => \App\Support\Life\HealthDocuments::MOST_FILES]) }}</p>
                    <p wire:loading wire:target="documentFiles" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Uploading …') }}</p>
                    @if ($documentFiles !== [])
                        <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                            @foreach ($documentFiles as $index => $file)
                                <li wire:key="document-file-{{ $index }}" class="flex items-center gap-2"><span class="truncate">📎 {{ $file->getClientOriginalName() }}</span><button type="button" wire:click="removeDocumentFile({{ $index }})" class="text-gray-500 hover:text-red-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-11" aria-label="{{ __('Remove') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button></li>
                            @endforeach
                        </ul>
                    @endif
                    <x-input-error :messages="array_merge($errors->get('documentFiles'), collect($errors->get('documentFiles.*'))->flatten()->all())" class="mt-1" />
                </div>
            <label class="text-sm text-gray-700 sm:col-span-4 dark:text-gray-300">{{ __('Title') }}<input type="text" wire:model="document.title" class="{{ $input }}" placeholder="{{ $editingDocumentId ? '' : __('e.g. MRI knee – empty: name of the file') }}"><x-input-error :messages="$errors->get('document.title')" /></label>
            <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Type') }}
                <select wire:model="document.kind" class="{{ $input }}">@foreach ($kindLabels as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            </label>
            <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Date') }}<input type="date" wire:model="document.document_on" max="{{ today()->toDateString() }}" class="{{ $input }}"><x-input-error :messages="$errors->get('document.document_on')" /></label>
            <label class="text-sm text-gray-700 sm:col-span-4 dark:text-gray-300">{{ __('Doctor or clinic') }}<input type="text" wire:model="document.doctor" class="{{ $input }}"><x-input-error :messages="$errors->get('document.doctor')" /></label>
            @if ($entryTitles->isNotEmpty())
                <label class="text-sm text-gray-700 sm:col-span-6 dark:text-gray-300">{{ __('Belongs to') }}
                    <select wire:model="document.health_entry_id" class="{{ $input }}"><option value="">–</option>@foreach ($entryTitles as $id => $title)<option value="{{ $id }}">{{ $title }}</option>@endforeach</select>
                    <x-input-error :messages="$errors->get('document.health_entry_id')" />
                </label>
            @endif
            <label class="text-sm text-gray-700 sm:col-span-6 dark:text-gray-300">{{ __('Note') }}<textarea wire:model="document.notes" rows="2" class="{{ $input }}"></textarea><x-input-error :messages="$errors->get('document.notes')" /></label>
            <div class="e11-actions flex items-center gap-2 sm:col-span-6">
                <x-primary-button wire:loading.attr="disabled" wire:target="documentFiles,addDocuments">{{ $editingDocumentId ? __('Save') : __('Upload') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="closeDocument">{{ __('Cancel') }}</x-secondary-button>
            </div>
        </form>
    @else
        <div class="flex flex-wrap items-center gap-2">
            <x-primary-button type="button" wire:click="newDocument">+ {{ __('Upload finding') }}</x-primary-button>
            @if ($documents->count() > 5)
                <input type="search" wire:model.live.debounce.300ms="documentSearch" placeholder="{{ __('Search') }}" aria-label="{{ __('Search') }}" class="min-w-40 flex-1 rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
            @endif
            @if ($documents->pluck('kind')->unique()->count() > 1)
                <select wire:model.live="documentKind" aria-label="{{ __('Type') }}" class="rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300"><option value="">{{ __('All') }}</option>@foreach (array_intersect_key($kindLabels, $documents->pluck('kind', 'kind')->all()) as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            @endif
        </div>
    @endif

    <section class="overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800">
        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
            @forelse ($shownDocuments as $item)
                <x-swipe-delete tag="li" :call="'deleteDocument('.$item->id.')'" inner="flex flex-wrap items-center gap-3 bg-white px-5 py-3 dark:bg-gray-800" wire:key="health-document-{{ $item->id }}">
                    <a href="{{ route('health.documents.show', $item) }}" @if ($item->opensInBrowser()) target="_blank" rel="noopener" @endif class="flex min-w-0 flex-1 items-center gap-3 hover:text-indigo-600 pointer-coarse:min-h-11">
                        <span class="text-xl" aria-hidden="true">{{ str_starts_with($item->mime_type, 'image/') ? '🖼️' : '📄' }}</span>
                        <span class="min-w-0">
                            <span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $item->title }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$kindLabels[$item->kind] ?? null, $item->document_on?->format('d.m.Y'), $item->doctor, $item->health_entry_id ? $entryTitles->get($item->health_entry_id) : null, $item->sizeLabel()])) }}</span>
                            @if ($item->files->isNotEmpty())<span class="block text-xs text-gray-500 dark:text-gray-400">{{ trans_choice(':count file|:count files', $item->files->count() + 1) }}</span>@endif
                            @if ($item->notes)<span class="block break-words text-xs text-gray-500 dark:text-gray-400">{{ $item->notes }}</span>@endif
                        </span>
                    </a>
                    <a href="{{ route('health.documents.show', ['document' => $item, 'download' => 1]) }}" class="inline-flex items-center justify-center text-gray-500 hover:text-indigo-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-8" aria-label="{{ __('Download') }}" title="{{ __('Download') }}">⬇️</a>
                    <button type="button" wire:click="editDocument({{ $item->id }})" class="inline-flex items-center justify-center text-gray-500 hover:text-indigo-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-8" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="h-4 w-4" /></button>
                    <button type="button" wire:click="deleteDocument({{ $item->id }})" class="inline-flex items-center justify-center text-gray-500 hover:text-red-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-8" aria-label="{{ __('Delete') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                    @if ($item->files->isNotEmpty())
                        <ul class="w-full space-y-1 ps-9 text-xs">
                            @foreach ($item->allFiles() as $id => $file)
                                <li wire:key="file-{{ $item->id }}-{{ $id }}"><a href="{{ route('health.documents.show', [$item, $id]) }}" @if ($file->opensInBrowser()) target="_blank" rel="noopener" @endif class="inline-flex max-w-full items-center text-indigo-600 hover:underline dark:text-indigo-400 pointer-coarse:min-h-11"><span class="truncate">📎 {{ $file->original_name }}</span></a></li>
                            @endforeach
                        </ul>
                    @endif
                </x-swipe-delete>
            @empty
                <li class="px-5 py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ $documents->isEmpty() ? __('No findings yet. Upload a PDF or a photo, or drop files here.') : __('Nothing found.') }}</li>
            @endforelse
        </ul>
    </section>
    <p class="text-xs text-gray-500 dark:text-gray-400">🔒 {{ __('Files and details are stored encrypted. Only you see them; nothing goes to Paperless or to the AI.') }}</p>
</x-drop-zone>
