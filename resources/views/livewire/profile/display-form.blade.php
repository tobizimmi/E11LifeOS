<?php

use App\Support\DisplaySettings;
use App\Support\ViewLevel;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Text size, contrast and how much the tool shows.
 */
new class extends Component
{
    public string $text = 'normal';

    public bool $contrast = false;

    public string $level = ViewLevel::ALL;

    public function mount(): void
    {
        ['text' => $this->text, 'contrast' => $this->contrast] = DisplaySettings::of(Auth::user());
        $this->level = ViewLevel::of(Auth::user());
    }

    public function setText(string $text): void
    {
        DisplaySettings::save(Auth::user(), $text, $this->contrast);
        $this->text = $text;
    }

    public function updatedContrast(): void
    {
        DisplaySettings::save(Auth::user(), $this->text, $this->contrast);
    }

    public function setLevel(string $level): void
    {
        ViewLevel::set(Auth::user(), $level);
        $this->level = $level;
    }

    public function with(): array
    {
        return [
            'sizes' => ['normal' => __('Normal'), 'large' => __('Large'), 'larger' => __('Very large')],
            'levels' => ViewLevel::levels(),
            'exceptions' => count((Auth::user()->nav_preferences ?? [])['levels'] ?? []),
        ];
    }
}; ?>

@php($option = 'flex min-h-11 flex-1 items-center justify-center rounded-lg px-3 text-center font-medium')
{{-- The page follows at once; every later page gets the attributes from the layout. --}}
<section class="space-y-6" x-effect="document.documentElement.dataset.text = $wire.text; document.documentElement.dataset.contrast = $wire.contrast ? 'more' : 'normal'">
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ __('Display and text') }}</h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Applies to you, on all your devices.') }}</p>
    </header>

    <div>
        <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Text size') }}</h3>
        <div class="mt-2 flex gap-1 rounded-xl bg-gray-100 p-1 dark:bg-gray-900" role="group" aria-label="{{ __('Text size') }}">
            @foreach ($sizes as $key => $label)
                <button type="button" wire:click="setText('{{ $key }}')" aria-pressed="{{ $text === $key ? 'true' : 'false' }}" @class([$option, ['normal' => 'text-sm', 'large' => 'text-base', 'larger' => 'text-lg'][$key], 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $text === $key, 'text-gray-600 dark:text-gray-400' => $text !== $key])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <label class="flex items-start gap-3">
        <input type="checkbox" wire:model.live="contrast" class="mt-0.5 size-5 rounded-sm border-gray-300 text-indigo-600">
        <span><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Stronger contrast') }}</span><span class="block text-sm text-gray-600 dark:text-gray-400">{{ __('Darker text and clear edges, easier to read in bright light.') }}</span></span>
    </label>

    <div>
        <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('How much to show') }}</h3>
        <div class="mt-2 space-y-1" role="group" aria-label="{{ __('How much to show') }}">
            @foreach ($levels as $key => $row)
                <button type="button" wire:click="setLevel('{{ $key }}')" aria-pressed="{{ $level === $key ? 'true' : 'false' }}" @class(['flex min-h-12 w-full items-center gap-3 rounded-xl px-4 py-2 text-start ring-1', 'bg-indigo-50 ring-indigo-300 dark:bg-indigo-900/30 dark:ring-indigo-700' => $level === $key, 'ring-gray-200 hover:bg-gray-50 dark:ring-gray-700 dark:hover:bg-gray-700/50' => $level !== $key])>
                    <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block text-sm text-gray-600 dark:text-gray-400">{{ $row['text'] }}</span></span>
                    @if ($level === $key)<x-icon name="check" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />@endif
                </button>
            @endforeach
        </div>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Each area can have its own setting, with the sliders at the top of its page.') }}@if ($exceptions > 0) {{ trans_choice(':count area differs at the moment.|:count areas differ at the moment.', $exceptions) }}@endif</p>
    </div>
</section>
