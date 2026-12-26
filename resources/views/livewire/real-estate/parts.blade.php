<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\BuildingParts;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Roof, heating, windows: when they are due and what to put aside every month.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    #[Locked]
    public ?int $partId = null;

    /** @var array<string, string>|null */
    public ?array $part = null;

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
    }

    private function estate(): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->realEstateId);
    }

    public function add(string $kind = ''): void
    {
        $common = BuildingParts::common()[$kind] ?? null;
        $this->resetValidation();
        $this->partId = null;
        $this->part = ['name' => $common['name'] ?? '', 'built_year' => (string) ($this->estate()->construction_year ?? ''), 'lifetime' => (string) ($common['lifetime'] ?? ''), 'cost' => '', 'notes' => ''];
    }

    public function edit(int $id): void
    {
        $part = $this->estate()->parts()->findOrFail($id);
        $this->resetValidation();
        $this->partId = $part->id;
        $this->part = ['name' => $part->name, 'built_year' => (string) $part->built_year, 'lifetime' => (string) $part->lifetime, 'cost' => $part->cost === null ? '' : AmountInput::format($part->cost), 'notes' => (string) $part->notes];
    }

    public function save(): void
    {
        abort_if($this->part === null, 422);
        $typed = $this->part;
        $this->part['cost'] = trim($typed['cost']) === '' ? '' : AmountInput::normalise($typed['cost']);

        try {
            $data = $this->validate(BuildingParts::rules('part.'), attributes: ['part.name' => __('Building part'), 'part.built_year' => __('Put in (year)'), 'part.lifetime' => __('Lasts (years)'), 'part.cost' => __('Cost of a new one (€)')])['part'];
        } finally {
            $this->part = $typed;
        }

        $data = array_map(fn ($value) => $value === '' ? null : $value, $data);
        $this->partId ? $this->estate()->parts()->findOrFail($this->partId)->update($data) : $this->estate()->parts()->create($data);
        $this->reset('part', 'partId');
    }

    public function delete(): void
    {
        $this->deleteWithUndo($this->estate()->parts()->findOrFail((int) $this->partId));
        $this->reset('part', 'partId');
    }

    public function with(): array
    {
        $overview = BuildingParts::overview($this->estate());

        return ['overview' => $overview, 'common' => array_filter(BuildingParts::common(), fn (array $row): bool => ! in_array($row['name'], array_column($overview['parts'], 'name'), true))];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $label = 'block text-sm text-gray-700 dark:text-gray-300';
@endphp

<section class="space-y-4 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="parts-heading">
    <div>
        <h3 id="parts-heading" class="font-semibold text-gray-900 dark:text-gray-100">🏗 {{ __('How long do roof, heating and windows last?') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            @if ($overview['monthly'] > 0) {{ __('Put aside :amount a month, then the money is there when something is due.', ['amount' => $euro($overview['monthly'])]) }}
                @if ($overview['reserve'] > 0) {{ $overview['missing'] > 0 ? __('Your reserve is :reserve, :missing are missing.', ['reserve' => $euro($overview['reserve']), 'missing' => $euro($overview['missing'])]) : __('Your reserve of :reserve is enough.', ['reserve' => $euro($overview['reserve'])]) }} @endif
            @else {{ __('Enter the year and the cost of a new one. The app says when it is due and what to put aside.') }} @endif
        </p>
    </div>

    @if ($overview['parts'] !== [])
        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($overview['parts'] as $row)
                <li wire:key="part-{{ $row['id'] }}">
                    <button type="button" wire:click="edit({{ $row['id'] }})" class="block w-full py-3 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700/40">
                        <span class="flex items-baseline justify-between gap-3"><span class="min-w-0 break-words font-medium text-gray-900 dark:text-gray-100">{{ $row['name'] }}</span><span @class(['shrink-0', 'font-medium text-amber-800 dark:text-amber-300' => $row['due'], 'text-gray-700 dark:text-gray-300' => ! $row['due']])>{{ $row['left'] < 0 ? __('since :year due', ['year' => $row['due_year']]) : __('until about :year', ['year' => $row['due_year']]) }}</span></span>
                        <span class="mt-1.5 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="img" aria-label="{{ __(':percent % of its life is over', ['percent' => $row['used']]) }}"><span @class(['block h-full rounded-full', 'bg-amber-500' => $row['due'], 'bg-indigo-500' => ! $row['due']]) style="width: {{ $row['used'] }}%"></span></span>
                        <span class="mt-1 block text-gray-600 dark:text-gray-400">{{ implode(' · ', array_filter([__('from :year', ['year' => $row['built_year']]), $row['cost'] ? $euro($row['cost']) : null, $row['monthly'] ? __(':amount a month', ['amount' => $euro($row['monthly'])]) : null, $row['notes']])) }}</span>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($part !== null)
        <form wire:submit="save" class="grid gap-3 rounded-xl bg-gray-50 p-4 sm:grid-cols-4 dark:bg-gray-900/40">
            <label class="{{ $label }}">{{ __('Building part') }}<input type="text" wire:model="part.name" class="{{ $input }}"><x-input-error :messages="$errors->get('part.name')" /></label>
            <label class="{{ $label }}">{{ __('Put in (year)') }}<input type="text" inputmode="numeric" wire:model="part.built_year" class="{{ $input }}"><x-input-error :messages="$errors->get('part.built_year')" /></label>
            <label class="{{ $label }}">{{ __('Lasts (years)') }}<input type="text" inputmode="numeric" wire:model="part.lifetime" class="{{ $input }}"><x-input-error :messages="$errors->get('part.lifetime')" /></label>
            <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Cost of a new one (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="part.cost" class="{{ $input }}"></span><x-input-error :messages="$errors->get('part.cost')" /></label>
            <label class="{{ $label }} sm:col-span-4">{{ __('Note') }}<input type="text" wire:model="part.notes" class="{{ $input }}"><x-input-error :messages="$errors->get('part.notes')" /></label>
            <div class="flex flex-wrap items-center gap-2 sm:col-span-4">
                <x-primary-button class="min-h-10">{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('part', null)" class="min-h-10">{{ __('Cancel') }}</x-secondary-button>
                @if ($partId)<button type="button" wire:click="delete" class="ms-auto min-h-10 text-sm text-red-700 hover:underline dark:text-red-400">{{ __('Delete') }}</button>@endif
            </div>
        </form>
    @else
        <div class="flex flex-wrap gap-2">
            @foreach ($common as $key => $row)<button type="button" wire:click="add('{{ $key }}')" class="min-h-10 rounded-full px-3.5 text-sm text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">+ {{ $row['name'] }}</button>@endforeach
            <button type="button" wire:click="add" class="min-h-10 rounded-full px-3.5 text-sm text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">+ {{ __('Something else') }}</button>
        </div>
    @endif
    <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('The years are averages. Have the condition checked before you replace something.') }}</p>
</section>
