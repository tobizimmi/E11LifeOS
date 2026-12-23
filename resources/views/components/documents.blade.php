{{-- Folded documents of a record (paperless, mails, files). The panel is only loaded when it is opened. --}}
@props(['type', 'id'])
@php($count = \App\Support\ExternalLinks::count($type, (int) $id))
<details {{ $attributes->merge(['class' => 'w-full min-w-0 text-sm']) }} wire:key="documents-{{ $type }}-{{ $id }}">
    <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 rounded-md py-1 text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400 pointer-coarse:min-h-11">📎 {{ $count > 0 ? trans_choice(':count document|:count documents', $count) : __('Add document') }}</summary>
    <div class="mt-2 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
        <livewire:documents-panel :type="$type" :id="$id" lazy :wire:key="'documents-panel-'.$type.'-'.$id" />
    </div>
</details>
