<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ChecklistTemplate;
use App\Models\Item;
use App\Support\Life\TripPlanner;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Editor for the household's own packing templates: name, icon, visibility and a list of items,
 * each with its category and a "per 7 days" quantity that scales with the length of a trip (always
 * rounded up) or stays fixed. Reached from a trip's packing tab. The templates also serve as task
 * checklists and checklist pages, so the item labels are kept as sub-items too.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    private const MAX_ITEMS = 100;

    public bool $editing = false;

    public ?int $editingId = null;

    /**
     * @var array{name: string, icon: string, private: bool, items: list<array{label: string, category: string, per7: int, scale: bool}>}
     */
    public array $form = ['name' => '', 'icon' => '🧳', 'private' => false, 'items' => []];

    private function emptyItem(): array
    {
        return ['label' => '', 'category' => 'other', 'per7' => 1, 'scale' => false];
    }

    public function startCreating(): void
    {
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = null;
        $this->form = ['name' => '', 'icon' => '🧳', 'private' => false, 'items' => [$this->emptyItem()]];
    }

    public function edit(int $id): void
    {
        $template = $this->ownTemplate($id);
        $this->resetErrorBag();
        $this->editing = true;
        $this->editingId = $template->id;
        $this->form = [
            'name' => $template->name,
            'icon' => $template->icon ?: '🧳',
            'private' => $template->isPrivate(),
            'items' => array_map(
                fn (array $item) => ['label' => $item[0], 'category' => $item[1], 'per7' => $item[2], 'scale' => $item[3]],
                $template->packingPlan(),
            ) ?: [$this->emptyItem()],
        ];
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
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:255'],
            'form.icon' => ['nullable', 'string', 'max:8'],
            'form.items' => ['array', 'min:1'],
            'form.items.*.label' => ['required', 'string', 'max:150'],
            'form.items.*.category' => ['required', Rule::in(array_keys(TripPlanner::categories()))],
            'form.items.*.per7' => ['required', 'integer', 'min:1', 'max:99'],
            'form.items.*.scale' => ['boolean'],
        ], attributes: ['form.name' => __('Name'), 'form.items.*.label' => __('Item')])['form'];

        $packing = array_values(array_map(
            fn (array $item) => [mb_substr(trim($item['label']), 0, 150), $item['category'], (int) $item['per7'], (bool) ($item['scale'] ?? false)],
            $data['items'],
        ));
        $labels = array_map(fn (array $item) => $item[0], $packing);
        $visibility = ($data['private'] ?? false) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;

        $attributes = [
            'name' => mb_substr(trim($data['name']), 0, 255),
            'icon' => mb_substr(trim((string) ($data['icon'] ?? '')), 0, 8) ?: '🧳',
            'visibility' => $visibility,
            'tasks' => [['title' => mb_substr(trim($data['name']), 0, 255), 'offset' => -1, 'subtasks' => $labels]],
            'packing' => $packing,
        ];

        if ($this->editingId !== null) {
            $this->ownTemplate($this->editingId)->update($attributes);
        } else {
            ChecklistTemplate::create($attributes + ['household_id' => (int) $this->householdId, 'created_by' => $this->currentUser()->id]);
        }

        $this->editing = false;
        $this->editingId = null;
        $this->dispatch('toast', message: __('Packing template saved.'));
    }

    public function delete(int $id): void
    {
        $this->ownTemplate($id)->delete();

        if ($this->editingId === $id) {
            $this->cancel();
        }

        $this->dispatch('toast', message: __('Packing template deleted.'));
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
            'templates' => ChecklistTemplate::query()->visibleTo($this->currentUser(), (int) $this->householdId)
                ->whereNotNull('packing')->orderBy('name')->get(),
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
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">🧳 {{ __('Packing templates') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('trips.index') }}" wire:navigate class="text-sm text-gray-500 hover:underline dark:text-gray-400">← {{ __('Trips') }}</a>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Reusable packing lists. A "per 7 days" quantity is scaled to the length of a trip (rounded up) when you add the template.') }}</p>
        </div>

        @unless ($editing)
            <div class="flex items-center justify-between">
                <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-400">{{ __('Your packing templates') }}</h3>
                <x-primary-button wire:click="startCreating" type="button">+ {{ __('New template') }}</x-primary-button>
            </div>

            @forelse ($templates as $template)
                <div class="{{ $card }} flex items-center justify-between gap-3" wire:key="tpl-{{ $template->id }}">
                    <div class="min-w-0">
                        <p class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $template->icon ?: '🧳' }} {{ $template->name }} @if ($template->isPrivate())<span class="text-xs text-gray-400">🔒 {{ __('Only for me') }}</span>@endif</p>
                        <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ trans_choice(':count item|:count items', count($template->packingPlan())) }}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1">
                        <button type="button" wire:click="edit({{ $template->id }})" class="rounded-lg px-3 py-1.5 text-sm text-indigo-600 ring-1 ring-indigo-300 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-700 dark:hover:bg-indigo-900/30">{{ __('Edit') }}</button>
                        <button type="button" wire:click="delete({{ $template->id }})" wire:confirm="{{ __('Delete the template :name?', ['name' => $template->name]) }}" class="rounded-lg px-2 py-1.5 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30" aria-label="{{ __('Delete the template :name?', ['name' => $template->name]) }}">✕</button>
                    </div>
                </div>
            @empty
                <p class="{{ $card }} text-sm text-gray-500 dark:text-gray-400">{{ __('No packing templates yet. Create one here, or save a trip\'s packing list as a template.') }}</p>
            @endforelse
        @else
            <form wire:submit="save" class="{{ $card }} space-y-4">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="w-20 text-sm text-gray-700 dark:text-gray-300">{{ __('Icon') }}<input type="text" wire:model="form.icon" maxlength="8" class="{{ $input }}"></label>
                    <label class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Name') }}<input type="text" wire:model="form.name" class="{{ $input }}" placeholder="{{ __('e.g. Camping weekend') }}"><x-input-error :messages="$errors->get('form.name')" /></label>
                </div>

                <div class="space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">{{ __('Items') }}</span>
                        <span class="text-xs text-gray-400">{{ __('Qty = per 7 days · tick "scales" so it grows with the trip') }}</span>
                    </div>
                    @foreach ($form['items'] as $index => $row)
                        <div class="flex flex-wrap items-end gap-2 rounded-lg bg-gray-50 p-2 dark:bg-gray-900/40" wire:key="row-{{ $index }}">
                            <label class="min-w-0 flex-1 basis-full text-xs text-gray-500 sm:basis-0">{{ __('Item') }}<input type="text" wire:model="form.items.{{ $index }}.label" class="{{ $input }}"><x-input-error :messages="$errors->get('form.items.'.$index.'.label')" /></label>
                            <label class="text-xs text-gray-500">{{ __('Category') }}
                                <select wire:model="form.items.{{ $index }}.category" class="{{ $input }}">
                                    @foreach ($categories as $catKey => $category)
                                        <option value="{{ $catKey }}">{{ $category['icon'] }} {{ $category['label'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="w-16 text-xs text-gray-500">{{ __('Qty') }}<input type="number" min="1" max="99" wire:model="form.items.{{ $index }}.per7" class="{{ $input }}"><x-input-error :messages="$errors->get('form.items.'.$index.'.per7')" /></label>
                            <label class="flex items-center gap-1.5 py-2 text-xs text-gray-600 dark:text-gray-300"><input type="checkbox" wire:model="form.items.{{ $index }}.scale" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('scales') }}</label>
                            <button type="button" wire:click="removeRow({{ $index }})" class="rounded-sm p-2 text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}">✕</button>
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
