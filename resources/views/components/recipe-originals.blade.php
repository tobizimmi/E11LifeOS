{{-- The photos or the PDF a recipe was imported from. --}}
@props(['originals', 'open' => false, 'removable' => false])
@if ($originals !== [])
    <details @if ($open) open @endif {{ $attributes->merge(['class' => 'rounded-lg bg-white p-5 shadow-xs dark:bg-gray-800']) }}>
        <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-300 pointer-coarse:min-h-11">📎 {{ __('Original of the import') }} ({{ count($originals) }})</summary>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('This is what the recipe was read from. If something is missing, look here.') }}</p>
        <ul class="mt-3 flex flex-wrap gap-3">
            @foreach ($originals as $original)
                <li wire:key="original-{{ $original['index'] }}" class="relative">
                    <a href="{{ $original['url'] }}" target="_blank" rel="noopener" class="block">
                        @if ($original['pdf'])
                            <span class="flex h-40 w-32 items-center justify-center rounded-md bg-gray-100 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:ring-gray-600">📄 {{ __('PDF') }}</span>
                        @else
                            <img src="{{ $original['url'] }}" alt="{{ __('Page :number', ['number' => $original['index'] + 1]) }}" loading="lazy" class="h-40 w-auto max-w-64 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-600">
                        @endif
                    </a>
                    @if ($removable)
                        <button type="button" wire:click="removeOriginal({{ $original['index'] }})" wire:confirm="{{ __('Remove this original? The recipe itself stays.') }}" class="absolute end-1 top-1 flex h-8 w-8 items-center justify-center rounded-full bg-white/90 text-gray-700 shadow-sm" aria-label="{{ __('Remove original') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif
