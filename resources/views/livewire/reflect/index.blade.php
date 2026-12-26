<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ReflectionEntry;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Personal reflection tools for continuous improvement: "Aufreger & reframing" (write down what
 * upset you, then reframe it brain-friendly) and the ABC list (collect associations A–Z for a
 * topic). Entries are private to the member.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Url(except: 'aufreger')]
    public string $tab = 'aufreger';

    /**
     * @var array{trigger: string, control: string, learn: string, advice: string}
     */
    public array $aufreger = ['trigger' => '', 'control' => '', 'learn' => '', 'advice' => ''];

    public string $abcTopic = '';

    /**
     * @var array<string, string>
     */
    public array $abc = [];

    /**
     * @var array{good: string, keep: string, change: string}
     */
    public array $retro = ['good' => '', 'keep' => '', 'change' => ''];

    public string $retroPeriod = 'week';

    /**
     * @var array{g1: string, g2: string, g3: string}
     */
    public array $gratitude = ['g1' => '', 'g2' => '', 'g3' => ''];

    public function updatedTab(string $value): void
    {
        $this->tab = in_array($value, ['aufreger', 'abc', 'retro', 'gratitude'], true) ? $value : 'aufreger';
    }

    public function saveAufreger(): void
    {
        $data = $this->validate([
            'aufreger.trigger' => ['required', 'string', 'max:2000'],
            'aufreger.control' => ['nullable', 'string', 'max:2000'],
            'aufreger.learn' => ['nullable', 'string', 'max:2000'],
            'aufreger.advice' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['aufreger.trigger' => __('What upset you?')])['aufreger'];

        ReflectionEntry::create([
            'user_id' => $this->currentUser()->id,
            'household_id' => (int) $this->householdId,
            'kind' => ReflectionEntry::KIND_AUFREGER,
            'title' => Str::limit(trim($data['trigger']), 80),
            'data' => array_map(fn ($value) => mb_substr(trim((string) $value), 0, 2000), $data),
        ]);

        $this->reset('aufreger');
        $this->dispatch('toast', message: __('Saved – you turned a trigger into a lesson.'));
    }

    public function saveAbc(): void
    {
        $this->validate(['abcTopic' => ['required', 'string', 'max:120']], attributes: ['abcTopic' => __('Topic')]);

        $items = collect($this->abc)
            ->map(fn ($value) => mb_substr(trim((string) $value), 0, 120))
            ->filter(fn (string $value) => $value !== '')
            ->all();

        ReflectionEntry::create([
            'user_id' => $this->currentUser()->id,
            'household_id' => (int) $this->householdId,
            'kind' => ReflectionEntry::KIND_ABC,
            'title' => mb_substr(trim($this->abcTopic), 0, 120),
            'data' => ['topic' => mb_substr(trim($this->abcTopic), 0, 120), 'items' => $items],
        ]);

        $this->reset('abcTopic', 'abc');
        $this->dispatch('toast', message: trans_choice(':count association saved.|:count associations saved.', count($items)));
    }

    public function saveRetro(): void
    {
        $data = $this->validate([
            'retro.good' => ['required', 'string', 'max:2000'],
            'retro.keep' => ['nullable', 'string', 'max:2000'],
            'retro.change' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['retro.good' => __('What went well?')])['retro'];

        $period = $this->retroPeriod === 'month'
            ? now()->isoFormat('MMMM YYYY')
            : __('Week :week / :year', ['week' => now()->isoWeek(), 'year' => now()->year]);

        ReflectionEntry::create([
            'user_id' => $this->currentUser()->id,
            'household_id' => (int) $this->householdId,
            'kind' => ReflectionEntry::KIND_RETRO,
            'title' => $period,
            'data' => array_map(fn ($value) => mb_substr(trim((string) $value), 0, 2000), $data) + ['period' => $this->retroPeriod],
        ]);

        $this->reset('retro');
        $this->dispatch('toast', message: __('Review saved.'));
    }

    public function saveGratitude(): void
    {
        $data = $this->validate([
            'gratitude.g1' => ['required', 'string', 'max:500'],
            'gratitude.g2' => ['nullable', 'string', 'max:500'],
            'gratitude.g3' => ['nullable', 'string', 'max:500'],
        ], attributes: ['gratitude.g1' => __('Good thing #1')])['gratitude'];

        $items = array_values(array_filter(
            array_map(fn ($value) => mb_substr(trim((string) $value), 0, 500), $data),
            fn (string $value) => $value !== '',
        ));

        ReflectionEntry::create([
            'user_id' => $this->currentUser()->id,
            'household_id' => (int) $this->householdId,
            'kind' => ReflectionEntry::KIND_GRATITUDE,
            'title' => now()->isoFormat('DD.MM.YYYY'),
            'data' => ['items' => $items],
        ]);

        $this->reset('gratitude');
        $this->dispatch('toast', message: __('Saved – noticing the good trains your focus.'));
    }

    public function deleteEntry(int $id): void
    {
        $this->deleteWithUndo(ReflectionEntry::query()->forUser($this->currentUser())->whereKey($id)->first());
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'aufregerEntries' => ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_AUFREGER)->latest()->limit(50)->get(),
            'abcEntries' => ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_ABC)->latest()->limit(50)->get(),
            'retroEntries' => ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_RETRO)->latest()->limit(50)->get(),
            'gratitudeEntries' => ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_GRATITUDE)->latest()->limit(50)->get(),
            'letters' => range('A', 'Z'),
        ];
    }
}; ?>

@php($input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200')

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">🪞 {{ __('Reflection') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-2xl space-y-5 p-4 sm:p-6">
        <x-focus-way module="reflect" />
        <div class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            @foreach (['aufreger' => '😤 '.__('Upset & reframe'), 'gratitude' => '🙏 '.__('Three good things'), 'retro' => '🔄 '.__('Review'), 'abc' => '🔤 '.__('ABC list')] as $key => $label)
                <button type="button" wire:click="$set('tab', '{{ $key }}')" @class(['shrink-0 whitespace-nowrap rounded-full px-3 py-1.5 text-sm font-medium', 'bg-indigo-600 text-white' => $tab === $key, 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' => $tab !== $key])>{{ $label }}</button>
            @endforeach
        </div>

        @if ($tab === 'aufreger')
            <form wire:submit="saveAufreger" class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Write down what upset you – then reframe it calmly. Getting it out of your head and looking at it is half the solution.') }}</p>
                <label class="block text-sm text-gray-700 dark:text-gray-300">😤 {{ __('What upset you?') }}
                    <textarea wire:model="aufreger.trigger" rows="3" class="{{ $input }}" placeholder="{{ __('e.g. a colleague cancelled last minute again') }}"></textarea>
                    <x-input-error :messages="$errors->get('aufreger.trigger')" />
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">🎯 {{ __('What can I actually influence here?') }}
                    <textarea wire:model="aufreger.control" rows="2" class="{{ $input }}"></textarea>
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">💡 {{ __('What can I learn or take from it?') }}
                    <textarea wire:model="aufreger.learn" rows="2" class="{{ $input }}"></textarea>
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">🤝 {{ __('What would I advise a good friend?') }}
                    <textarea wire:model="aufreger.advice" rows="2" class="{{ $input }}"></textarea>
                </label>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>

            <div class="space-y-2">
                @forelse ($aufregerEntries as $entry)
                    <x-swipe-delete :call="'deleteEntry('.$entry->id.')'" class="rounded-2xl shadow-xs" inner="bg-white p-4 dark:bg-gray-800" wire:key="auf-{{ $entry->id }}">
                        <div class="flex items-start justify-between gap-2">
                            <p class="min-w-0 flex-1 font-medium text-gray-900 dark:text-gray-100">😤 {{ $entry->data['trigger'] ?? $entry->title }}</p>
                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->isoFormat('DD.MM.YY') }}</span>
                        </div>
                        @foreach (['control' => '🎯', 'learn' => '💡', 'advice' => '🤝'] as $field => $icon)
                            @if (trim((string) ($entry->data[$field] ?? '')) !== '')
                                <p class="mt-1.5 text-sm text-gray-600 dark:text-gray-300">{{ $icon }} {{ $entry->data[$field] }}</p>
                            @endif
                        @endforeach
                        <button type="button" aria-label="{{ __('Delete') }}" wire:click="deleteEntry({{ $entry->id }})" class="mt-2 text-xs text-gray-500 dark:text-gray-400 hover:text-red-600">🗑 {{ __('Delete') }}</button>
                    </x-swipe-delete>
                @empty
                    <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No entries yet. Next time something bugs you, write it down here and reframe it.') }}</p>
                @endforelse
            </div>
        @elseif ($tab === 'gratitude')
            <form wire:submit="saveGratitude" class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Write down three good things from today – small counts. Noticing the good trains your focus (the positive counterpart to "Upset & reframe").') }}</p>
                @foreach (['g1' => __('Good thing #1'), 'g2' => __('Good thing #2'), 'g3' => __('Good thing #3')] as $field => $label)
                    <label class="block text-sm text-gray-700 dark:text-gray-300">🙏 {{ $label }}
                        <input type="text" wire:model="gratitude.{{ $field }}" class="{{ $input }}">
                        @if ($field === 'g1')<x-input-error :messages="$errors->get('gratitude.g1')" />@endif
                    </label>
                @endforeach
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>

            <div class="space-y-2">
                @forelse ($gratitudeEntries as $entry)
                    <x-swipe-delete :call="'deleteEntry('.$entry->id.')'" class="rounded-2xl shadow-xs" inner="bg-white p-4 dark:bg-gray-800" wire:key="grat-{{ $entry->id }}">
                        <div class="flex items-start justify-between gap-2">
                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->isoFormat('DD.MM.YY') }}</span>
                            <button type="button" aria-label="{{ __('Delete') }}" wire:click="deleteEntry({{ $entry->id }})" class="text-xs text-gray-500 dark:text-gray-400 hover:text-red-600">🗑</button>
                        </div>
                        <ul class="mt-1 space-y-0.5 text-sm text-gray-700 dark:text-gray-300">
                            @foreach (($entry->data['items'] ?? []) as $good)
                                <li>🙏 {{ $good }}</li>
                            @endforeach
                        </ul>
                    </x-swipe-delete>
                @empty
                    <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('Nothing here yet. Each evening, note three good things – it slowly shifts where your attention goes.') }}</p>
                @endforelse
            </div>
        @elseif ($tab === 'retro')
            <form wire:submit="saveRetro" class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Look back on your week or month: what went well, what you keep, and what you change.') }}</p>
                <div class="inline-flex rounded-lg p-0.5 ring-1 ring-gray-200 dark:ring-gray-700" role="group">
                    <button type="button" wire:click="$set('retroPeriod', 'week')" @class(['rounded-md px-3 py-1 text-sm', 'bg-indigo-600 text-white' => $retroPeriod === 'week', 'text-gray-600 dark:text-gray-300' => $retroPeriod !== 'week'])>{{ __('Week') }}</button>
                    <button type="button" wire:click="$set('retroPeriod', 'month')" @class(['rounded-md px-3 py-1 text-sm', 'bg-indigo-600 text-white' => $retroPeriod === 'month', 'text-gray-600 dark:text-gray-300' => $retroPeriod !== 'month'])>{{ __('Month') }}</button>
                </div>
                <label class="block text-sm text-gray-700 dark:text-gray-300">✅ {{ __('What went well?') }}
                    <textarea wire:model="retro.good" rows="2" class="{{ $input }}"></textarea>
                    <x-input-error :messages="$errors->get('retro.good')" />
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">🔁 {{ __('What do I keep doing?') }}
                    <textarea wire:model="retro.keep" rows="2" class="{{ $input }}"></textarea>
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">🔧 {{ __('What will I change?') }}
                    <textarea wire:model="retro.change" rows="2" class="{{ $input }}"></textarea>
                </label>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>

            <div class="space-y-2">
                @forelse ($retroEntries as $entry)
                    <x-swipe-delete :call="'deleteEntry('.$entry->id.')'" class="rounded-2xl shadow-xs" inner="bg-white p-4 dark:bg-gray-800" wire:key="retro-{{ $entry->id }}">
                        <div class="flex items-start justify-between gap-2">
                            <p class="min-w-0 flex-1 font-medium text-gray-900 dark:text-gray-100">🔄 {{ $entry->title }}</p>
                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->isoFormat('DD.MM.YY') }}</span>
                        </div>
                        @foreach (['good' => '✅', 'keep' => '🔁', 'change' => '🔧'] as $field => $icon)
                            @if (trim((string) ($entry->data[$field] ?? '')) !== '')
                                <p class="mt-1.5 text-sm text-gray-600 dark:text-gray-300">{{ $icon }} {{ $entry->data[$field] }}</p>
                            @endif
                        @endforeach
                        <button type="button" aria-label="{{ __('Delete') }}" wire:click="deleteEntry({{ $entry->id }})" class="mt-2 text-xs text-gray-500 dark:text-gray-400 hover:text-red-600">🗑 {{ __('Delete') }}</button>
                    </x-swipe-delete>
                @empty
                    <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No reviews yet. A short weekly look back makes the next week clearer.') }}</p>
                @endforelse
            </div>
        @else
            <form wire:submit="saveAbc" class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Pick a topic and jot an association for as many letters as you can. It activates what you already know (after Vera F. Birkenbihl).') }}</p>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Topic') }}
                    <input type="text" wire:model="abcTopic" class="{{ $input }}" placeholder="{{ __('e.g. a good morning routine') }}">
                    <x-input-error :messages="$errors->get('abcTopic')" />
                </label>
                <div class="grid grid-cols-2 gap-x-3 gap-y-1 sm:grid-cols-3">
                    @foreach ($letters as $letter)
                        <label class="flex items-center gap-2 text-sm">
                            <span class="w-4 shrink-0 font-semibold text-gray-500 dark:text-gray-400">{{ $letter }}</span>
                            <input type="text" wire:model="abc.{{ $letter }}" class="min-w-0 flex-1 rounded-md border-gray-300 py-1 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        </label>
                    @endforeach
                </div>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>

            <div class="space-y-2">
                @forelse ($abcEntries as $entry)
                    <x-swipe-delete :call="'deleteEntry('.$entry->id.')'" class="rounded-2xl shadow-xs" inner="bg-white p-4 dark:bg-gray-800" wire:key="abc-{{ $entry->id }}">
                        <div class="flex items-start justify-between gap-2">
                            <p class="min-w-0 flex-1 font-medium text-gray-900 dark:text-gray-100">🔤 {{ $entry->title }}</p>
                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->isoFormat('DD.MM.YY') }}</span>
                        </div>
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            @foreach (($entry->data['items'] ?? []) as $letter => $text)
                                <span class="rounded-md bg-gray-100 px-2 py-0.5 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-200"><span class="font-semibold text-gray-500 dark:text-gray-400">{{ $letter }}</span> {{ $text }}</span>
                            @endforeach
                        </div>
                        <button type="button" aria-label="{{ __('Delete') }}" wire:click="deleteEntry({{ $entry->id }})" class="mt-2 text-xs text-gray-500 dark:text-gray-400 hover:text-red-600">🗑 {{ __('Delete') }}</button>
                    </x-swipe-delete>
                @empty
                    <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No ABC lists yet. Pick a topic and fill in three minutes – you know more than you think.') }}</p>
                @endforelse
            </div>
        @endif
    </div>
</div>
