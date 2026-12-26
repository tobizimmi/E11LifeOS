<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ChecklistTemplate;
use App\Models\Item;
use App\Support\Life\TripPlanner;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Editor for the household's own checklist templates. Each template is either a simple checklist
 * (items are just ticked off) or a packing list with quantities (each item has a category and a
 * count; a "per 7 days" count can scale with the trip length, always rounded up). The templates
 * also serve as trip packing lists, task checklists and checklist pages.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    private const MAX_ITEMS = 100;

    public bool $editing = false;

    public ?int $editingId = null;

    /** simple = tick off · quantity = pack a number of each. */
    public string $mode = 'quantity';

    /**
     * @var array{name: string, icon: string, private: bool, items: list<array{label: string, category: string, quantity: int, scale: bool}>}
     */
    public array $form = ['name' => '', 'icon' => '🧳', 'private' => false, 'items' => []];

    private function emptyItem(): array
    {
        return ['label' => '', 'category' => 'other', 'quantity' => 1, 'scale' => false];
    }

    public function startCreating(string $mode = 'quantity'): void
    {
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = null;
        $this->mode = $mode === 'simple' ? 'simple' : 'quantity';
        $this->form = ['name' => '', 'icon' => $this->mode === 'simple' ? '📋' : '🧳', 'private' => false, 'items' => [$this->emptyItem()]];
    }

    public function edit(int $id): void
    {
        $template = $this->ownTemplate($id);
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = $template->id;
        $this->mode = $template->packing ? 'quantity' : 'simple';

        if ($this->mode === 'quantity') {
            $items = array_map(
                fn (array $item) => ['label' => $item[0], 'category' => $item[1], 'quantity' => $item[2], 'scale' => $item[3]],
                $template->packingPlan(),
            );
        } else {
            $items = array_map(
                fn (string $label) => ['label' => $label, 'category' => 'other', 'quantity' => 1, 'scale' => false],
                collect($template->taskPlan())->flatMap(fn (array $task) => $task['subtasks'])->all(),
            );
        }

        $this->form = [
            'name' => $template->name,
            'icon' => $template->icon ?: ($this->mode === 'simple' ? '📋' : '🧳'),
            'private' => $template->isPrivate(),
            'items' => $items ?: [$this->emptyItem()],
        ];
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode === 'simple' ? 'simple' : 'quantity';
    }

    public function addRow(): void
    {
        if (count($this->form['items']) < self::MAX_ITEMS) {
            $this->form['items'][] = $this->emptyItem();
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->form['items'][$index]);
        $this->form['items'] = array_values($this->form['items']);
    }

    public function cancel(): void
    {
        $this->editing = false;
        $this->editingId = null;
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $rules = [
            'form.name' => ['required', 'string', 'max:255'],
            'form.icon' => ['nullable', 'string', 'max:8'],
            'form.items' => ['array', 'min:1'],
            'form.items.*.label' => ['required', 'string', 'max:150'],
        ];

        if ($this->mode === 'quantity') {
            $rules['form.items.*.category'] = ['required', Rule::in(array_keys(TripPlanner::categories()))];
            $rules['form.items.*.quantity'] = ['required', 'integer', 'min:1', 'max:99'];
            $rules['form.items.*.scale'] = ['boolean'];
        }

        $data = $this->validate($rules, attributes: ['form.name' => __('Name'), 'form.items.*.label' => __('Item')])['form'];

        $name = mb_substr(trim($data['name']), 0, 255);
        $labels = array_values(array_map(fn (array $item) => mb_substr(trim($item['label']), 0, 150), $data['items']));
        $visibility = ($data['private'] ?? false) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;

        $attributes = [
            'name' => $name,
            'icon' => mb_substr(trim((string) ($data['icon'] ?? '')), 0, 8) ?: ($this->mode === 'simple' ? '📋' : '🧳'),
            'visibility' => $visibility,
            'tasks' => [['title' => $name, 'offset' => -1, 'subtasks' => $labels]],
            'packing' => $this->mode === 'quantity'
                ? array_values(array_map(
                    fn (array $item) => [mb_substr(trim($item['label']), 0, 150), $item['category'], (int) $item['quantity'], (bool) ($item['scale'] ?? false)],
                    $data['items'],
                ))
                : null,
        ];

        if ($this->editingId !== null) {
            $this->ownTemplate($this->editingId)->update($attributes);
        } else {
            ChecklistTemplate::create($attributes + ['household_id' => (int) $this->householdId, 'created_by' => $this->currentUser()->id]);
        }

        $this->editing = false;
        $this->editingId = null;
        $this->dispatch('toast', message: __('Checklist template saved.'));
    }

    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->ownTemplate($id), __('Checklist template deleted.'));

        if ($this->editingId === $id) {
            $this->cancel();
        }
    }

    private function ownTemplate(int $id): ChecklistTemplate
    {
        return ChecklistTemplate::query()->visibleTo($this->currentUser(), (int) $this->householdId)->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'templates' => ChecklistTemplate::query()->visibleTo($this->currentUser(), (int) $this->householdId)->orderBy('name')->get(),
            'categories' => TripPlanner::categories(),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
@endphp

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">📋 {{ __('Checklist templates') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('trips.index') }}" wire:navigate class="text-sm text-gray-500 hover:underline dark:text-gray-400">← {{ __('Trips') }}</a>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Reusable checklists. Pick a simple list to tick off, or a packing list with a count per item (a "per 7 days" count scales with the trip length, rounded up).') }}</p>
        </div>

        @unless ($editing)
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Your checklist templates') }}</h3>
                <div class="flex gap-2">
                    <x-secondary-button wire:click="startCreating('simple')" type="button">+ {{ __('Simple checklist') }}</x-secondary-button>
                    <x-primary-button wire:click="startCreating('quantity')" type="button">+ {{ __('Packing list with quantities') }}</x-primary-button>
                </div>
            </div>

            @forelse ($templates as $template)
                <div class="{{ $card }} flex items-center justify-between gap-3" wire:key="tpl-{{ $template->id }}">
                    <div class="min-w-0">
                        <p class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $template->icon ?: '📋' }} {{ $template->name }} @if ($template->isPrivate())<span class="text-xs text-gray-500 dark:text-gray-400">🔒</span>@endif</p>
                        <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 dark:bg-gray-700">{{ $template->packing ? __('With quantities') : __('Simple') }}</span>
                            · {{ trans_choice(':count item|:count items', count($template->taskPlan()[0]['subtasks'] ?? [])) }}
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1">
                        <button type="button" wire:click="edit({{ $template->id }})" class="rounded-lg px-3 py-1.5 text-sm text-indigo-600 ring-1 ring-indigo-300 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-700 dark:hover:bg-indigo-900/30">{{ __('Edit') }}</button>
                        <button type="button" wire:click="delete({{ $template->id }})" class="rounded-lg px-2 py-1.5 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30" aria-label="{{ __('Delete the template :name?', ['name' => $template->name]) }}">✕</button>
                    </div>
                </div>
            @empty
                <p class="{{ $card }} text-sm text-gray-500 dark:text-gray-400">{{ __('No checklist templates yet. Create one here, or save a trip\'s packing list as a template.') }}</p>
            @endforelse
        @else
            <form wire:submit="save" class="{{ $card }} space-y-4">
                <div class="inline-flex rounded-lg p-0.5 ring-1 ring-gray-200 dark:ring-gray-700" role="group" aria-label="{{ __('Type') }}">
                    <button type="button" wire:click="setMode('simple')" @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-indigo-600 text-white' => $mode === 'simple', 'text-gray-600 dark:text-gray-300' => $mode !== 'simple'])>☑ {{ __('Simple') }}</button>
                    <button type="button" wire:click="setMode('quantity')" @class(['rounded-md px-3 py-1.5 text-sm font-medium', 'bg-indigo-600 text-white' => $mode === 'quantity', 'text-gray-600 dark:text-gray-300' => $mode !== 'quantity'])>🔢 {{ __('With quantities') }}</button>
                </div>

                <div class="flex flex-wrap items-end gap-2">
                    <label class="w-20 text-sm text-gray-700 dark:text-gray-300">{{ __('Icon') }}<input type="text" wire:model="form.icon" maxlength="8" class="{{ $input }}"></label>
                    <label class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Name') }}<input type="text" wire:model="form.name" class="{{ $input }}" placeholder="{{ __('e.g. Camping weekend') }}"><x-input-error :messages="$errors->get('form.name')" /></label>
                </div>

                <div class="space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Items') }}</span>
                        @if ($mode === 'quantity')
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Qty = per 7 days · tick "scales" so it grows with the trip') }}</span>
                        @endif
                    </div>
                    @foreach ($form['items'] as $index => $row)
                        <div class="flex flex-wrap items-end gap-2 rounded-lg bg-gray-50 p-2 dark:bg-gray-900/40" wire:key="row-{{ $index }}">
                            <label class="min-w-0 flex-1 basis-full text-xs text-gray-500 sm:basis-0">{{ __('Item') }}<input type="text" wire:model="form.items.{{ $index }}.label" class="{{ $input }}"><x-input-error :messages="$errors->get('form.items.'.$index.'.label')" /></label>
                            @if ($mode === 'quantity')
                                <label class="text-xs text-gray-500">{{ __('Category') }}
                                    <select wire:model="form.items.{{ $index }}.category" class="{{ $input }}">
                                        @foreach ($categories as $catKey => $category)
                                            <option value="{{ $catKey }}">{{ $category['icon'] }} {{ $category['label'] }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="w-16 text-xs text-gray-500">{{ __('Qty') }}<input type="number" min="1" max="99" wire:model="form.items.{{ $index }}.quantity" class="{{ $input }}"><x-input-error :messages="$errors->get('form.items.'.$index.'.quantity')" /></label>
                                <label class="flex items-center gap-1.5 py-2 text-xs text-gray-600 dark:text-gray-300"><input type="checkbox" wire:model="form.items.{{ $index }}.scale" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('scales') }}</label>
                            @endif
                            <button type="button" wire:click="removeRow({{ $index }})" class="rounded-sm p-2 text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}">✕</button>
                        </div>
                    @endforeach
                    <x-input-error :messages="$errors->get('form.items')" />
                    <button type="button" wire:click="addRow" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">+ {{ __('Add item') }}</button>
                </div>

                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="form.private" class="rounded-sm border-gray-300 text-indigo-600"> 🔒 {{ __('Only for me') }}</label>

                <div class="flex items-center gap-2">
                    <x-primary-button type="submit">{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
                </div>
            </form>
        @endunless
    </div>
</div>
