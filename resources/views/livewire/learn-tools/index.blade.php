<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Interactive learning exercises in the spirit of Vera F. Birkenbihl's methods: an ABC-list and a
 * KaWa builder, plus a word-for-word "decoding" tool for languages. Each result can be saved into
 * the member's personal focus notes (see the impulses page).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public string $tab = 'abc';

    public string $abcTopic = '';

    /** @var array<string, string> */
    public array $abc = [];

    public string $kawaWord = '';

    /** @var array<int, string> */
    public array $kawa = [];

    public string $decodeSentence = '';

    /** @var array<int, string> */
    public array $decode = [];

    /** @var array<string, bool> */
    public array $decodeSteps = [];

    protected function requiresHousehold(): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    private function letters(): array
    {
        return range('A', 'Z');
    }

    /**
     * The letters of the KaWa word (upper case, without spaces).
     *
     * @return array<int, string>
     */
    public function kawaLetters(): array
    {
        return array_values(array_filter(
            mb_str_split(mb_strtoupper(trim($this->kawaWord))),
            fn (string $char) => trim($char) !== '',
        ));
    }

    /**
     * The words of the sentence to decode.
     *
     * @return array<int, string>
     */
    public function decodeTokens(): array
    {
        $tokens = preg_split('/\s+/u', trim($this->decodeSentence)) ?: [];

        return array_values(array_filter($tokens, fn (string $word) => $word !== ''));
    }

    /**
     * The four steps of the Birkenbihl language method, for the checklist.
     *
     * @return array<string, string>
     */
    public function decodeStepLabels(): array
    {
        return [
            'decode' => __('Decode word-for-word'),
            'active' => __('Active listening (follow along with the decoding)'),
            'passive' => __('Passive listening (in the background)'),
            'use' => __('Speak / read / apply'),
        ];
    }

    private function saveNote(string $text): void
    {
        $this->currentUser()->addFocusNote($text);
        $this->dispatch('toast', message: __('Saved to my notes.'));
    }

    /**
     * Prefill the ABC exercise with a worked example so it is clear how it works.
     */
    public function loadAbcExample(): void
    {
        $this->abcTopic = __('Holiday');
        $this->abc = [
            'A' => __('arrange arrival'),
            'B' => __('beach towel'),
            'C' => __('charger & cable'),
            'M' => __('medication'),
            'S' => __('sun cream'),
        ];
    }

    /**
     * Prefill the KaWa exercise with a worked example.
     */
    public function loadKawaExample(): void
    {
        $this->kawaWord = 'FOKUS';
        $this->kawa = [
            __('Focus on one thing'),
            __('Omit distractions'),
            __('Keep blocks short'),
            __('Undisturbed time'),
            __('Stop signals (breaks)'),
        ];
    }

    /**
     * Prefill the decoding exercise with a worked example.
     */
    public function loadDecodeExample(): void
    {
        $this->decodeSentence = "Je m'appelle Anna";
        $this->decode = ['ich', __('me-call'), 'Anna'];
        $this->decodeSteps = ['decode' => true];
    }

    public function saveAbc(): void
    {
        $topic = trim($this->abcTopic);
        $lines = [];

        foreach ($this->letters() as $letter) {
            $value = trim((string) ($this->abc[$letter] ?? ''));

            if ($value !== '') {
                $lines[] = $letter.': '.$value;
            }
        }

        if ($lines === []) {
            return;
        }

        $this->saveNote('🔤 '.__('ABC list').($topic !== '' ? ' – '.$topic : '')."\n".implode("\n", $lines));
        $this->reset('abcTopic', 'abc');
    }

    public function saveKawa(): void
    {
        $letters = $this->kawaLetters();

        if ($letters === []) {
            return;
        }

        $lines = [];

        foreach ($letters as $index => $letter) {
            $value = trim((string) ($this->kawa[$index] ?? ''));
            $lines[] = $letter.($value !== '' ? ' = '.$value : '');
        }

        $this->saveNote('🔡 KaWa – '.mb_strtoupper(trim($this->kawaWord))."\n".implode("\n", $lines));
        $this->reset('kawaWord', 'kawa');
    }

    public function saveDecode(): void
    {
        $tokens = $this->decodeTokens();

        if ($tokens === []) {
            return;
        }

        $pairs = [];

        foreach ($tokens as $index => $word) {
            $value = trim((string) ($this->decode[$index] ?? ''));
            $pairs[] = $word.($value !== '' ? ' ['.$value.']' : '');
        }

        $done = [];

        foreach ($this->decodeStepLabels() as $key => $label) {
            if (! empty($this->decodeSteps[$key])) {
                $done[] = '✓ '.$label;
            }
        }

        $text = '🗣️ '.__('Decoding').': '.trim($this->decodeSentence)."\n".implode(' ', $pairs);

        if ($done !== []) {
            $text .= "\n".implode("\n", $done);
        }

        $this->saveNote($text);
        $this->reset('decodeSentence', 'decode', 'decodeSteps');
    }
}; ?>

@php($input = 'w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100')
@php($pill = 'rounded-full px-3 py-1.5 text-sm font-medium')

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">🛠️ {{ __('Learning exercises') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-2xl space-y-4 p-4 sm:p-6">
        <div class="flex items-center justify-between gap-2">
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Hands-on exercises after Vera F. Birkenbihl. Save a result to your notes.') }}</p>
            <a href="{{ route('impulses.index') }}" wire:navigate class="shrink-0 text-sm text-indigo-600 hover:underline dark:text-indigo-400">💡 {{ __('Impulses') }}</a>
        </div>

        {{-- Tabs --}}
        <div class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            <button type="button" wire:click="$set('tab', 'abc')" @class([$pill, 'shrink-0', 'bg-indigo-600 text-white' => $tab === 'abc', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => $tab !== 'abc'])>🔤 {{ __('ABC list') }}</button>
            <button type="button" wire:click="$set('tab', 'kawa')" @class([$pill, 'shrink-0', 'bg-indigo-600 text-white' => $tab === 'kawa', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => $tab !== 'kawa'])>🔡 {{ __('KaWa') }}</button>
            <button type="button" wire:click="$set('tab', 'decode')" @class([$pill, 'shrink-0', 'bg-indigo-600 text-white' => $tab === 'decode', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => $tab !== 'decode'])>🗣️ {{ __('Decoding') }}</button>
        </div>

        {{-- ABC list --}}
        @if ($tab === 'abc')
            <form wire:submit="saveAbc" class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Pick a topic and jot one association per letter. Flow matters more than filling every letter.') }}</p>
                <div class="flex flex-wrap items-center gap-2 rounded-xl bg-emerald-50 p-3 text-sm dark:bg-emerald-900/20">
                    <span class="text-emerald-900 dark:text-emerald-100">✅ {{ __('Example') }}: {{ __('Topic "Holiday" → A = arrange arrival, B = beach towel, C = charger …') }}</span>
                    <button type="button" wire:click="loadAbcExample" class="rounded-lg bg-white px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100 dark:bg-gray-800 dark:text-emerald-200 dark:ring-emerald-800">{{ __('Load example') }}</button>
                </div>
                <input type="text" wire:model="abcTopic" maxlength="120" placeholder="{{ __('Topic (e.g. healthy living)') }}" class="{{ $input }}">
                <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                    @foreach (range('A', 'Z') as $letter)
                        <div class="flex items-center gap-2">
                            <span class="w-5 shrink-0 text-center text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $letter }}</span>
                            <input type="text" wire:model="abc.{{ $letter }}" maxlength="120" class="{{ $input }}">
                        </div>
                    @endforeach
                </div>
                <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">{{ __('Save to my notes') }}</button>
            </form>
        @endif

        {{-- KaWa --}}
        @if ($tab === 'kawa')
            <form wire:submit="saveKawa" class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Write a key word, then find a fitting term for each of its letters.') }}</p>
                <div class="flex flex-wrap items-center gap-2 rounded-xl bg-emerald-50 p-3 text-sm dark:bg-emerald-900/20">
                    <span class="text-emerald-900 dark:text-emerald-100">✅ {{ __('Example') }}: {{ __('FOKUS → F = focus on one thing, O = omit distractions, K = keep blocks short …') }}</span>
                    <button type="button" wire:click="loadKawaExample" class="rounded-lg bg-white px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100 dark:bg-gray-800 dark:text-emerald-200 dark:ring-emerald-800">{{ __('Load example') }}</button>
                </div>
                <input type="text" wire:model.live="kawaWord" maxlength="40" placeholder="{{ __('Key word (e.g. FOCUS)') }}" class="{{ $input }}">
                @if ($this->kawaLetters() !== [])
                    <div class="space-y-1.5">
                        @foreach ($this->kawaLetters() as $index => $letter)
                            <div class="flex items-center gap-2" wire:key="kawa-{{ $index }}">
                                <span class="w-5 shrink-0 text-center text-sm font-semibold text-indigo-500">{{ $letter }}</span>
                                <input type="text" wire:model="kawa.{{ $index }}" maxlength="120" class="{{ $input }}">
                            </div>
                        @endforeach
                    </div>
                    <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">{{ __('Save to my notes') }}</button>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Enter a word to start.') }}</p>
                @endif
            </form>
        @endif

        {{-- Decoding --}}
        @if ($tab === 'decode')
            <form wire:submit="saveDecode" class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Birkenbihl\'s language method: decode a foreign sentence word-for-word first, then listen actively and passively.') }}</p>
                <div class="flex flex-wrap items-center gap-2 rounded-xl bg-emerald-50 p-3 text-sm dark:bg-emerald-900/20">
                    <span class="text-emerald-900 dark:text-emerald-100">✅ {{ __('Example') }}: {{ __('"Je m\'appelle Anna" → word-for-word "I me-call Anna".') }}</span>
                    <button type="button" wire:click="loadDecodeExample" class="rounded-lg bg-white px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100 dark:bg-gray-800 dark:text-emerald-200 dark:ring-emerald-800">{{ __('Load example') }}</button>
                </div>
                <input type="text" wire:model.live="decodeSentence" maxlength="255" placeholder="{{ __('Foreign sentence (e.g. Je m\'appelle Anna)') }}" class="{{ $input }}">
                @if ($this->decodeTokens() !== [])
                    <div class="space-y-1.5">
                        @foreach ($this->decodeTokens() as $index => $word)
                            <div class="flex items-center gap-2" wire:key="decode-{{ $index }}">
                                <span class="w-24 shrink-0 truncate text-sm font-medium text-gray-700 dark:text-gray-200">{{ $word }}</span>
                                <input type="text" wire:model="decode.{{ $index }}" maxlength="120" placeholder="{{ __('literal meaning') }}" class="{{ $input }}">
                            </div>
                        @endforeach
                    </div>
                    <div class="rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('The four steps') }}</p>
                        <div class="mt-2 space-y-1.5">
                            @foreach ($this->decodeStepLabels() as $key => $label)
                                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                                    <input type="checkbox" wire:model="decodeSteps.{{ $key }}" class="h-4 w-4 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                    <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">{{ __('Save to my notes') }}</button>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Enter a sentence to start.') }}</p>
                @endif
            </form>
        @endif
    </div>
</div>
