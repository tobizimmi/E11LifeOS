<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateOwner;
use App\Models\RealEstateUnit;
use App\Support\Editing\OverwriteGuard;
use App\Support\RealEstate\RentIncrease;
use App\Support\RealEstate\Units;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The flats of a property with their tenants, the empty ones, and the co-owners with their share.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    /** @var array<string, mixed>|null */
    public ?array $unit = null;

    #[Locked]
    public ?int $unitId = null;

    /** @var list<array{name: string, address: string, share: string}>|null */
    public ?array $owners = null;

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function findUnit(int $id): RealEstateUnit
    {
        return $this->realEstate()->units()->find($id) ?? abort(404);
    }

    private static function number(mixed $value): string
    {
        $value = str_replace(['€', ' '], '', trim((string) $value));

        return str_contains($value, ',') ? str_replace(['.', ','], ['', '.'], $value) : $value;
    }

    public function newUnit(): void
    {
        $this->resetValidation();
        $this->unitId = null;
        $this->unit = ['name' => '', 'kind' => RealEstateUnit::FLAT, 'floor' => '', 'area' => '', 'rooms' => '', 'target_rent' => '', 'notes' => ''];
    }

    public function editUnit(int $id): void
    {
        $unit = $this->findUnit($id);
        $this->resetValidation();
        $this->unitId = $unit->id;
        $number = fn (?float $value) => $value === null ? '' : str_replace('.', ',', (string) $value);
        $this->unit = ['name' => $unit->name, 'kind' => $unit->kind, 'floor' => (string) $unit->floor, 'area' => $number($unit->area), 'rooms' => $number($unit->rooms), 'target_rent' => $number($unit->target_rent), 'notes' => (string) $unit->notes];
    }

    public function saveUnit(): void
    {
        abort_if($this->unit === null, 422);

        foreach (['area', 'rooms', 'target_rent'] as $field) {
            $this->unit[$field] = self::number($this->unit[$field] ?? '');
        }

        $data = $this->validate(Units::rules($this->realEstateId, $this->unitId, 'unit.'), ['unit.name.unique' => __('There is already a flat with this name.')], ['unit.name' => __('Name'), 'unit.area' => __('Living area (m²)'), 'unit.rooms' => __('Rooms in the flat'), 'unit.target_rent' => __('Target rent')])['unit'];
        $data = array_map(fn ($value) => $value === '' ? null : $value, $data);

        if ($this->unitId) {
            $this->findUnit($this->unitId)->update($data);
        } else {
            $this->realEstate()->units()->create($data + ['position' => (int) $this->realEstate()->units()->max('position') + 1]);
        }

        $this->reset('unit', 'unitId');
    }

    public function deleteUnit(): void
    {
        $unit = $this->findUnit((int) $this->unitId);

        if ($unit->tenants()->exists()) {
            $this->addError('unit.name', __('This flat has tenants. Rename it or move the tenants first.'));

            return;
        }

        $this->deleteWithUndo($unit);
        $this->reset('unit', 'unitId');
    }

    public function toggleTightMarket(): void
    {
        $realEstate = $this->realEstate();
        $realEstate->update(['tight_market' => ! $realEstate->tight_market]);
    }

    // ── Co-owners ────────────────────────────────────────────────────────

    public function editOwners(): void
    {
        $this->resetValidation();
        $owners = $this->realEstate()->owners;
        OverwriteGuard::openedList($this->getId(), $this->realEstate(), 'owners', Units::ownerRows($owners));
        $this->owners = $owners->isEmpty()
            ? [['name' => (string) ($this->realEstate()->landlord_name ?: Auth::user()->name), 'address' => '', 'share' => '50'], ['name' => '', 'address' => '', 'share' => '50']]
            : array_values($owners->map(fn (RealEstateOwner $owner) => ['name' => $owner->name, 'address' => (string) $owner->address, 'share' => str_replace('.', ',', (string) $owner->share)])->all());
    }

    public function addOwner(): void
    {
        $this->owners[] = ['name' => '', 'address' => '', 'share' => ''];
    }

    public function removeOwner(int $index): void
    {
        unset($this->owners[$index]);
        $this->owners = array_values($this->owners ?? []);
    }

    public function saveOwners(): void
    {
        $this->owners = array_values(array_map(fn (array $owner) => ['share' => self::number($owner['share'])] + $owner, array_filter($this->owners ?? [], fn (array $owner) => trim((string) $owner['name']) !== '')));
        $data = $this->validate([
            'owners' => ['array', 'max:20', fn ($attribute, $value, $fail) => Units::sharesAddUp($value) ? null : $fail(__('The shares have to add up to 100 %.'))],
            'owners.*.name' => ['required', 'string', 'max:255'],
            'owners.*.address' => ['nullable', 'string', 'max:255'],
            'owners.*.share' => ['required', 'numeric', 'gt:0', 'max:100'],
        ], attributes: ['owners.*.share' => __('Share')]);
        Units::saveOwners($this->realEstate(), $data['owners'] ?? []);
        $this->owners = null;
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();

        return Units::overview($realEstate) + [
            'realEstate' => $realEstate,
            'coOwners' => Units::rentPerOwner($realEstate, (int) now()->year),
            'kinds' => RealEstateUnit::kindLabels(),
            'caps' => [RentIncrease::CAP_TIGHT, RentIncrease::CAP],
        ];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $decimal = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',');
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
@endphp

<div class="space-y-5">
    @if ($units === [] && ! $unit)
        <x-empty-state icon="home" :title="__('Which flats are in the house?')" :text="__('Add every flat once. Then you see who lives where, what is empty and what each flat brings in.')">
            <x-primary-button type="button" wire:click="newUnit">{{ __('Add a flat') }}</x-primary-button>
        </x-empty-state>
    @else
        <section class="{{ $card }} p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($rent) }}</p>
                    <p class="mt-1 {{ $muted }}">{{ __('cold rent per month') }} · {{ $vacant === 0 ? __('everything let') : trans_choice(':count flat empty|:count flats empty', $vacant) }}</p>
                </div>
                @unless ($unit)
                    <x-primary-button type="button" wire:click="newUnit">{{ __('Add a flat') }}</x-primary-button>
                @endunless
            </div>
        </section>
    @endif

    @if ($unit)
        <form wire:submit="saveUnit" class="{{ $card }} space-y-4 p-5">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $unitId ? __('Edit flat') : __('Add a flat') }}</h3>
            <div class="grid gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <x-input-label for="unit-name" :value="__('Name')" />
                    <input id="unit-name" wire:model="unit.name" placeholder="{{ __('e.g. ground floor left') }}" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('unit.name')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="unit-kind" :value="__('Kind')" />
                    <select id="unit-kind" wire:model="unit.kind" class="{{ $input }}">
                        @foreach ($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <x-input-label unit for="unit-area" :value="__('Living area (m²)')" />
                    <span class="e11-unit" data-unit="m²"><input id="unit-area" inputmode="decimal" wire:model="unit.area" class="{{ $input }}"></span>
                    <x-input-error :messages="$errors->get('unit.area')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="unit-rooms" :value="__('Rooms in the flat')" />
                    <input id="unit-rooms" inputmode="decimal" wire:model="unit.rooms" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('unit.rooms')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="unit-floor" :value="__('Floor')" />
                    <input id="unit-floor" wire:model="unit.floor" class="{{ $input }}">
                </div>
                <div>
                    <x-input-label for="unit-target" :value="__('Target rent (cold, €)')" />
                    <input id="unit-target" inputmode="decimal" wire:model="unit.target_rent" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('unit.target_rent')" class="mt-1" />
                </div>
                <div class="sm:col-span-2">
                    <x-input-label for="unit-notes" :value="__('Notes')" />
                    <input id="unit-notes" wire:model="unit.notes" class="{{ $input }}">
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-primary-button>{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('unit', null)">{{ __('Cancel') }}</x-secondary-button>
                @if ($unitId)<button type="button" wire:click="deleteUnit" class="ms-auto min-h-11 text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>@endif
            </div>
        </form>
    @endif

    @if ($units !== [])
        <ul class="{{ $card }} divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($units as $row)
                <li wire:key="unit-{{ $row['unit']->id }}" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-5 py-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_9rem]">
                    <div class="min-w-0">
                        <button type="button" wire:click="editUnit({{ $row['unit']->id }})" class="text-start font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $row['unit']->name }}</button>
                        <p class="{{ $muted }}">
                            {{ collect([$row['unit']->kind === 'flat' ? null : $kinds[$row['unit']->kind], $row['unit']->area ? $decimal($row['unit']->area).' m²' : null, $row['unit']->rooms ? __(':count rooms', ['count' => $decimal($row['unit']->rooms)]) : null, $row['unit']->floor])->filter()->implode(' · ') ?: __('No details yet') }}
                        </p>
                    </div>
                    <div class="col-span-2 row-start-2 min-w-0 text-sm sm:col-span-1 sm:row-start-auto">
                        @if ($row['tenant'])
                            <a href="{{ route('real-estate.tenant', $row['tenant']) }}" wire:navigate class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $row['tenant']->name }}</a>
                            @if ($row['status'] === 'leaving')<p class="text-amber-700 dark:text-amber-300">{{ __('moves out :date', ['date' => $row['tenant']->move_out_on->format('d.m.Y')]) }}</p>@endif
                        @elseif ($row['status'] === 'own')
                            <p class="{{ $muted }}">{{ __('Used by myself') }}</p>
                        @else
                            <p class="font-medium text-amber-700 dark:text-amber-300">{{ $row['vacant_since'] ? __('empty since :date', ['date' => $row['vacant_since']->format('d.m.Y')]) : __('standing empty') }}</p>
                        @endif
                        @if ($row['next'])<p class="{{ $muted }}">{{ __(':tenant from :date', ['tenant' => $row['next']->name, 'date' => $row['next']->move_in_on->format('d.m.Y')]) }}</p>@endif
                    </div>
                    <div class="text-end">
                        @if ($row['rent'] > 0)
                            <p class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['rent']) }}</p>
                            @if ($row['per_area'])<p class="{{ $muted }} tabular-nums">{{ $euro($row['per_area']) }}/m²</p>@endif
                        @elseif ($row['status'] === 'vacant')
                            <button type="button" wire:click="$parent.newTenant({{ $row['unit']->id }})" class="{{ $textLink }}">{{ __('Add tenant') }}</button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($without_unit > 0)<p class="{{ $muted }}">{{ trans_choice(':count tenant has no flat yet. Choose it under “Edit”.|:count tenants have no flat yet. Choose it under “Edit”.', $without_unit) }}</p>@endif
    @endif

    <section class="{{ $card }} p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Owners') }}</h3>
            @if ($owners === null)<button type="button" wire:click="editOwners" class="{{ $textLink }}">{{ $coOwners === [] ? __('Add co-owners') : __('Edit') }}</button>@endif
        </div>
        @if ($owners !== null)
            <form wire:submit="saveOwners" class="mt-2 space-y-3">
                @foreach ($owners as $index => $owner)
                    <div wire:key="owner-{{ $index }}" class="grid grid-cols-[minmax(0,1fr)_6rem_2.75rem] items-end gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_6rem_2.75rem]">
                        <label class="{{ $muted }}">{{ __('Name') }}<input wire:model="owners.{{ $index }}.name" class="{{ $input }}"></label>
                        <label class="{{ $muted }} col-span-3 row-start-2 sm:col-span-1 sm:row-start-auto">{{ __('Address') }}<input wire:model="owners.{{ $index }}.address" class="{{ $input }}"></label>
                        <label class="{{ $muted }}">{{ __('Share %') }}<input inputmode="decimal" wire:model="owners.{{ $index }}.share" class="{{ $input }}"></label>
                        <button type="button" wire:click="removeOwner({{ $index }})" class="flex size-11 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}">×</button>
                    </div>
                @endforeach
                <x-input-error :messages="array_merge($errors->get('owners'), \Illuminate\Support\Arr::flatten($errors->get('owners.*')))" />
                <button type="button" wire:click="addOwner" class="{{ $textLink }}">{{ __('Another owner') }}</button>
                <div class="flex gap-2"><x-primary-button>{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('owners', null)">{{ __('Cancel') }}</x-secondary-button></div>
            </form>
        @elseif ($coOwners === [])
            <p class="{{ $muted }}">{{ __('If the house belongs to several people, they all appear as landlords in the lease, and the rent is split by their shares.') }}</p>
        @else
            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($coOwners as $row)
                    <li class="flex items-baseline justify-between gap-3 py-2 text-sm">
                        <span class="text-gray-900 dark:text-gray-100">{{ $row['owner']->name }} <span class="text-gray-500 dark:text-gray-400">{{ $decimal($row['owner']->share) }} %</span></span>
                        <span class="tabular-nums text-gray-700 dark:text-gray-300">{{ __(':amount rent :year', ['amount' => $euro($row['received']), 'year' => now()->year]) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="{{ $card }} p-5">
        <label class="flex cursor-pointer items-start justify-between gap-4">
            <span>
                <span class="block font-medium text-gray-900 dark:text-gray-100">{{ __('Tight housing market') }}</span>
                <span class="{{ $muted }}">{{ __('Switch it on if your state has set the lower cap for the town: rents may then rise by :tight % instead of :normal % within three years.', ['tight' => $caps[0], 'normal' => $caps[1]]) }}</span>
            </span>
            <input type="checkbox" role="switch" @checked($realEstate->tight_market) wire:click="toggleTightMarket" class="mt-1 size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
        </label>
    </section>
</div>
