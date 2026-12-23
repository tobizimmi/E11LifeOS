<h3 class="{{ $heading }}">{{ __('Your finance manager') }}</h3>
@php($tone = ['warn' => 'bg-amber-50 dark:bg-amber-900/25', 'todo' => 'bg-gray-50 dark:bg-gray-900/40', 'good' => 'bg-emerald-50 dark:bg-emerald-900/25'])
@if ($hints === [])
    <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">✅ {{ __('All calm. Nothing needs your attention right now.') }}</p>
@else
    <ul @class(['mt-3 grid gap-2', 'md:grid-cols-2' => $wide])>
        @foreach (array_slice($hints, 0, 8) as $hint)
            <li wire:key="hint-{{ $hint['key'] }}" class="flex items-start gap-3 rounded-xl p-3 {{ $tone[$hint['level']] }}">
                <span class="text-lg leading-6" aria-hidden="true">{{ $hint['icon'] }}</span>
                <a href="{{ $hint['url'] }}" wire:navigate class="min-w-0 flex-1 text-sm"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ $hint['title'] }}</span><span class="block text-gray-600 dark:text-gray-300">{{ $hint['text'] }}</span></a>
                <button type="button" wire:click="hideHint('{{ $hint['key'] }}')" class="-m-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-white hover:text-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-100" aria-label="{{ __('Hide this hint') }}" title="{{ __('Hide this hint') }}">✕</button>
            </li>
        @endforeach
    </ul>
@endif
