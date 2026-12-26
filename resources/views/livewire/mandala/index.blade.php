<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ReflectionEntry;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Goal planning with the Mandala Chart (a.k.a. Mandal-Art / Lotus Blossom): a central goal in the
 * middle, surrounded by eight sub-goals; each sub-goal can be broken down into eight concrete
 * actions. A clear way to turn a big goal into a plan. Entries are private to the member.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    public bool $editing = false;

    public ?int $editingId = null;

    public string $center = '';

    /**
     * @var array<int, string>
     */
    public array $themes = [];

    /**
     * @var array<int, array<int, string>>
     */
    public array $actions = [];

    public function startCreating(): void
    {
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = null;
        $this->center = '';
        $this->themes = array_fill(0, 8, '');
        $this->actions = array_fill(0, 8, array_fill(0, 8, ''));
    }

    public function edit(int $id): void
    {
        $entry = $this->ownEntry($id);
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = $entry->id;
        $this->center = (string) ($entry->data['center'] ?? '');
        $this->themes = array_map(fn ($i) => (string) ($entry->data['themes'][$i] ?? ''), range(0, 7));
        $this->actions = array_map(
            fn ($t) => array_map(fn ($a) => (string) ($entry->data['actions'][$t][$a] ?? ''), range(0, 7)),
            range(0, 7),
        );
    }

    public function cancel(): void
    {
        $this->editing = false;
        $this->editingId = null;
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->validate(['center' => ['required', 'string', 'max:150']], attributes: ['center' => __('Main goal')]);

        $themes = array_map(fn ($value) => mb_substr(trim((string) $value), 0, 150), $this->themes);
        $actions = [];
        foreach ($themes as $t => $theme) {
            $filled = array_values(array_filter(array_map(fn ($value) => mb_substr(trim((string) $value), 0, 150), $this->actions[$t] ?? []), fn (string $value) => $value !== ''));
            if ($filled !== []) {
                $actions[$t] = $filled;
            }
        }

        $data = ['center' => mb_substr(trim($this->center), 0, 150), 'themes' => $themes, 'actions' => $actions];

        if ($this->editingId !== null) {
            $this->ownEntry($this->editingId)->update(['title' => $data['center'], 'data' => $data]);
        } else {
            ReflectionEntry::create([
                'user_id' => $this->currentUser()->id,
                'household_id' => (int) $this->householdId,
                'kind' => ReflectionEntry::KIND_MANDALA,
                'title' => $data['center'],
                'data' => $data,
            ]);
        }

        $this->editing = false;
        $this->editingId = null;
        $this->dispatch('toast', message: __('Goal plan saved.'));
    }

    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->ownEntry($id), __('Goal plan deleted.'));

        if ($this->editingId === $id) {
            $this->cancel();
        }

    }

    private function ownEntry(int $id): ReflectionEntry
    {
        return ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_MANDALA)->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'charts' => ReflectionEntry::query()->forUser($this->currentUser())->where('kind', ReflectionEntry::KIND_MANDALA)->latest()->get(),
        ];
    }
}; ?>

@php($input = 'block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200')

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">🎯 {{ __('Goal plan (Mandala)') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-4 p-4 sm:p-6">
        <x-focus-way module="mandala" />
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('The Mandala Chart: put your main goal in the centre, surround it with eight sub-goals, and break each one into concrete actions. A big goal becomes a clear plan.') }}</p>

        @unless ($editing)
            <div class="flex items-center justify-between">
                <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Your goal plans') }}</h3>
                <x-primary-button wire:click="startCreating" type="button">+ {{ __('New goal plan') }}</x-primary-button>
            </div>

            @forelse ($charts as $chart)
                <div class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="mc-{{ $chart->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <p class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100">🎯 {{ $chart->title }}</p>
                        <div class="flex shrink-0 items-center gap-1">
                            <button type="button" wire:click="edit({{ $chart->id }})" class="rounded-lg px-3 py-1.5 text-sm text-indigo-600 ring-1 ring-indigo-300 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-700 dark:hover:bg-indigo-900/30">{{ __('Edit') }}</button>
                            <button type="button" wire:click="delete({{ $chart->id }})" class="rounded-lg px-2 py-1.5 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30" aria-label="{{ __('Delete this goal plan?') }}">✕</button>
                        </div>
                    </div>
                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                        @foreach (array_filter($chart->data['themes'] ?? []) as $theme)
                            <span class="rounded-md bg-gray-100 px-2 py-0.5 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-200">{{ $theme }}</span>
                        @endforeach
                    </div>
                </div>
            @empty
                <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No goal plan yet. Create one and turn a big goal into eight sub-goals.') }}</p>
            @endforelse
        @else
            <form wire:submit="save" class="space-y-4" x-data="{ open: null }">
                <label class="block rounded-2xl bg-indigo-50 p-4 dark:bg-indigo-900/30">
                    <span class="text-xs font-semibold uppercase tracking-wide text-indigo-600 dark:text-indigo-300">🎯 {{ __('Main goal (centre)') }}</span>
                    <input type="text" wire:model="center" class="{{ $input }} mt-1" placeholder="{{ __('e.g. run a half marathon this year') }}">
                    <x-input-error :messages="$errors->get('center')" />
                </label>

                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Eight sub-goals – tap one to add its actions') }}</p>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    @foreach (range(0, 7) as $t)
                        <div class="rounded-xl bg-white p-3 shadow-xs dark:bg-gray-800" wire:key="theme-{{ $t }}">
                            <div class="flex items-center gap-2">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-semibold text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-200">{{ $t + 1 }}</span>
                                <input type="text" wire:model="themes.{{ $t }}" class="{{ $input }}" placeholder="{{ __('Sub-goal :n', ['n' => $t + 1]) }}">
                                <button type="button" x-on:click="open = (open === {{ $t }} ? null : {{ $t }})" class="shrink-0 rounded-md px-2 py-1 text-xs text-indigo-600 ring-1 ring-indigo-200 dark:text-indigo-300 dark:ring-indigo-800" :aria-expanded="open === {{ $t }}">⋯</button>
                            </div>
                            <div x-show="open === {{ $t }}" x-cloak class="mt-2 space-y-1 border-t border-gray-100 pt-2 dark:border-gray-700">
                                <p class="text-[0.6875rem] uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Actions') }}</p>
                                @foreach (range(0, 7) as $a)
                                    <input type="text" wire:model="actions.{{ $t }}.{{ $a }}" class="{{ $input }} py-1" placeholder="{{ __('Action :n', ['n' => $a + 1]) }}" wire:key="act-{{ $t }}-{{ $a }}">
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="flex items-center gap-2">
                    <x-primary-button type="submit">{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
                </div>
            </form>
        @endunless
    </div>
</div>
