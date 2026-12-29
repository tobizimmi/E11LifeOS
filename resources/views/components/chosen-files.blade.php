{{-- The files chosen so far in a field of a component with AddsUploads, each with a button to remove it. --}}
@props(['field', 'files'])
@if (count($files) > 0)
    <ul {{ $attributes->merge(['class' => 'mt-2 flex flex-wrap gap-2']) }}>
        @foreach ($files as $index => $file)
            <li wire:key="{{ $field }}-{{ $index }}" class="inline-flex max-w-full items-center gap-1 rounded-lg bg-gray-100 py-1 ps-2 pe-1 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                @if (method_exists($file, 'isPreviewable') && $file->isPreviewable())
                    <img src="{{ $file->temporaryUrl() }}" alt="" class="h-10 w-10 rounded-md object-cover">
                @endif
                <span class="max-w-40 truncate">{{ $file->getClientOriginalName() }}</span>
                <button type="button" wire:click="removeUpload('{{ $field }}', {{ $index }})" class="inline-flex h-7 w-7 items-center justify-center text-gray-500 hover:text-red-600 dark:text-gray-400 pointer-coarse:h-11 pointer-coarse:w-11" aria-label="{{ __('Remove') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
            </li>
        @endforeach
    </ul>
@endif
