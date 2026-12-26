<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateCost;
use App\Models\RealEstateMaintenance;
use App\Models\RealEstateMeter;
use App\Models\RealEstateMeterReading;
use App\Models\RealEstateRepair;
use App\Support\RealEstate\Metering;
use App\Support\RealEstate\RunningCosts;
use App\Support\RealEstate\Upkeep;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * What a property costs after the purchase: running costs with their period, repairs, regular
 * maintenance and the meters.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    public const SECTIONS = ['running', 'repairs', 'maintenance', 'meters'];

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'section', except: 'running')]
    public string $section = 'running';

    #[Url(as: 'cost_year', except: 0)]
    public int $year = 0;

    /** @var array<string, mixed>|null */
    public ?array $cost = null;

    #[Locked]
    public ?int $costId = null;

    /** @var array<string, mixed>|null */
    public ?array $repair = null;

    #[Locked]
    public ?int $repairId = null;

    /** @var array<string, mixed>|null */
    public ?array $maintenance = null;

    #[Locked]
    public ?int $maintenanceId = null;

    /**
     * What is being ticked off: "repair" or "maintenance" with its id.
     *
     * @var array{kind: string, id: int}|null
     */
    #[Locked]
    public ?array $finishing = null;

    /** @var array<string, mixed> */
    public array $done = [];

    /** @var array<string, mixed>|null */
    public ?array $meter = null;

    #[Locked]
    public ?int $meterId = null;

    #[Locked]
    public ?int $openMeterId = null;

    /** @var array{read_on: string, value: string} */
    public array $reading = ['read_on' => '', 'value' => ''];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
        $this->section = in_array($this->section, self::SECTIONS, true) ? $this->section : 'running';
        $this->year = $this->year >= 2000 && $this->year <= 2100 ? $this->year : (int) now()->year;
    }

    public function updatedSection(): void
    {
        $this->reset('cost', 'repair', 'maintenance', 'meter', 'finishing', 'openMeterId');
        $this->resetValidation();
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private static function number(mixed $value): string
    {
        $value = str_replace(['€', ' '], '', trim((string) $value));

        return str_contains($value, ',') ? str_replace(['.', ','], ['', '.'], $value) : (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $value) ? str_replace('.', '', $value) : $value);
    }

    private static function text(?float $value): string
    {
        return $value ? number_format($value, 2, ',', '') : '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function blankToNull(array $data): array
    {
        return array_map(fn (mixed $value) => $value === '' ? null : $value, $data);
    }

    // ── Running costs ────────────────────────────────────────────────────

    private function findCost(int $id): RealEstateCost
    {
        return RealEstateCost::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    public function newCost(): void
    {
        $this->resetValidation();
        $this->costId = null;
        $this->cost = ['type' => 'property_tax', 'label' => '', 'amount' => '', 'frequency' => 'yearly', 'starts_on' => '', 'ends_on' => '', 'recoverable' => $this->realEstate()->isLet() ? '1' : '0', 'notes' => ''];
    }

    public function editCost(int $id): void
    {
        $this->resetValidation();
        $cost = $this->findCost($id);
        $this->costId = $cost->id;
        $this->cost = ['type' => $cost->type, 'label' => $cost->label, 'amount' => self::text($cost->amount), 'frequency' => $cost->frequency, 'starts_on' => (string) $cost->starts_on?->toDateString(), 'ends_on' => (string) $cost->ends_on?->toDateString(), 'recoverable' => $cost->recoverable ? '1' : '0', 'notes' => (string) $cost->notes];
    }

    public function saveCost(): void
    {
        abort_if($this->cost === null, 422);
        $this->cost['amount'] = self::number($this->cost['amount'] ?? '');
        $this->cost['label'] = trim((string) ($this->cost['label'] ?? '')) ?: (RealEstateCost::typeLabels()[$this->cost['type'] ?? ''] ?? '');
        $this->cost['recoverable'] = (bool) ($this->cost['recoverable'] ?? false);
        $data = $this->validate(RunningCosts::rules('cost.'), attributes: ['cost.label' => __('Description'), 'cost.amount' => __('Amount'), 'cost.starts_on' => __('First payment'), 'cost.ends_on' => __('Last payment')])['cost'];
        RunningCosts::save($this->realEstate(), self::blankToNull($data), Auth::id(), $this->costId ? $this->findCost($this->costId) : null);
        $this->reset('cost', 'costId');
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function deleteCost(): void
    {
        abort_if($this->costId === null, 422);
        $this->deleteWithUndo($this->findCost($this->costId));
        $this->reset('cost', 'costId');
    }

    public function decide(int $id, string $decision): void
    {
        abort_unless(in_array($decision, ['own', 'recoverable', 'ends'], true), 422);
        RunningCosts::decide($this->findCost($id), $decision);
    }

    public function adoptFlatAmount(): void
    {
        RunningCosts::adoptFlatAmount($this->realEstate(), Auth::id());
    }

    // ── Repairs ──────────────────────────────────────────────────────────

    private function findRepair(int $id): RealEstateRepair
    {
        return RealEstateRepair::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    public function newRepair(): void
    {
        $this->reset('finishing');
        $this->resetValidation();
        $this->repairId = null;
        $this->repair = ['title' => '', 'description' => '', 'unit_id' => '', 'status' => 'reported', 'reported_on' => today()->toDateString(), 'contractor' => ''];
    }

    public function editRepair(int $id): void
    {
        $this->reset('finishing');
        $this->resetValidation();
        $repair = $this->findRepair($id);
        $this->repairId = $repair->id;
        $this->repair = ['title' => $repair->title, 'description' => (string) $repair->description, 'unit_id' => (string) $repair->unit_id, 'status' => $repair->status === 'done' ? 'ordered' : $repair->status, 'reported_on' => $repair->reported_on->toDateString(), 'contractor' => (string) $repair->contractor];
    }

    public function saveRepair(): void
    {
        abort_if($this->repair === null, 422);
        $realEstate = $this->realEstate();
        $data = self::blankToNull($this->validate(Upkeep::repairRules($realEstate->id, 'repair.'), attributes: ['repair.title' => __('What is broken?'), 'repair.reported_on' => __('Reported on')])['repair']);

        if ($this->repairId) {
            $repair = $this->findRepair($this->repairId);
            $repair->update($repair->status === RealEstateRepair::DONE ? collect($data)->except('status')->all() : $data);
        } else {
            $realEstate->repairs()->create($data + ['created_by' => Auth::id()]);
        }

        $this->reset('repair', 'repairId');
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function reopenRepair(): void
    {
        abort_if($this->repairId === null, 422);
        $this->findRepair($this->repairId)->update(['status' => RealEstateRepair::ORDERED, 'done_on' => null]);
        $this->reset('repair', 'repairId');
    }

    public function deleteRepair(): void
    {
        abort_if($this->repairId === null, 422);
        $repair = $this->findRepair($this->repairId);
        $this->deleteWithUndo($repair, $repair->invoice_id ? __('Deleted. The invoice stays under “Invoices”.') : null);
        $this->reset('repair', 'repairId');
    }

    // ── Maintenance ──────────────────────────────────────────────────────

    private function findMaintenance(int $id): RealEstateMaintenance
    {
        return RealEstateMaintenance::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    public function newMaintenance(string $title = '', int $months = 12): void
    {
        $this->reset('finishing');
        $this->resetValidation();
        $this->maintenanceId = null;
        $this->maintenance = ['title' => mb_substr($title, 0, 255), 'unit_id' => '', 'interval_months' => (string) $months, 'due_on' => today()->addMonth()->endOfMonth()->toDateString(), 'contractor' => '', 'notes' => ''];
    }

    public function editMaintenance(int $id): void
    {
        $this->reset('finishing');
        $this->resetValidation();
        $row = $this->findMaintenance($id);
        $this->maintenanceId = $row->id;
        $this->maintenance = ['title' => $row->title, 'unit_id' => (string) $row->unit_id, 'interval_months' => (string) $row->interval_months, 'due_on' => $row->due_on->toDateString(), 'contractor' => (string) $row->contractor, 'notes' => (string) $row->notes];
    }

    public function saveMaintenance(): void
    {
        abort_if($this->maintenance === null, 422);
        $realEstate = $this->realEstate();
        $data = self::blankToNull($this->validate(Upkeep::maintenanceRules($realEstate->id, 'maintenance.'), attributes: ['maintenance.title' => __('What has to be done?'), 'maintenance.interval_months' => __('Every … months'), 'maintenance.due_on' => __('Next due')])['maintenance']);
        $this->maintenanceId ? $this->findMaintenance($this->maintenanceId)->update($data) : $realEstate->maintenances()->create($data + ['created_by' => Auth::id()]);
        $this->reset('maintenance', 'maintenanceId');
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function deleteMaintenance(): void
    {
        abort_if($this->maintenanceId === null, 422);
        $this->deleteWithUndo($this->findMaintenance($this->maintenanceId));
        $this->reset('maintenance', 'maintenanceId');
    }

    // ── Ticking off ──────────────────────────────────────────────────────

    public function startDone(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['repair', 'maintenance'], true), 422);
        $record = $kind === 'repair' ? $this->findRepair($id) : $this->findMaintenance($id);
        $this->reset('repair', 'maintenance');
        $this->resetValidation();
        $this->finishing = ['kind' => $kind, 'id' => $record->id];
        $this->done = ['done_on' => today()->toDateString(), 'contractor' => (string) $record->contractor, 'amount' => '', 'labor_amount' => '', 'paid' => true];
    }

    public function saveDone(): void
    {
        abort_if($this->finishing === null, 422);

        foreach (['amount', 'labor_amount'] as $field) {
            $this->done[$field] = self::number($this->done[$field] ?? '');
        }

        // Only a given amount can be compared with the labour costs.
        $rules = Upkeep::doneRules('done.');
        $data = self::blankToNull($this->validate($this->done['labor_amount'] === '' ? collect($rules)->except('done.labor_amount')->all() : $rules, attributes: ['done.done_on' => __('Done on'), 'done.amount' => __('Amount'), 'done.labor_amount' => __('Labour costs')])['done']);

        $this->finishing['kind'] === 'repair'
            ? Upkeep::finishRepair($this->findRepair($this->finishing['id']), $data, Auth::id())
            : Upkeep::finishMaintenance($this->findMaintenance($this->finishing['id']), $data, Auth::id());

        $this->reset('finishing', 'done');
        $this->dispatch('toast', message: ($data['amount'] ?? 0) > 0 ? __('Done. The amount is under “Invoices”, where you can attach the receipt.') : __('Done.'));
    }

    // ── Meters ───────────────────────────────────────────────────────────

    private function findMeter(int $id): RealEstateMeter
    {
        return RealEstateMeter::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    public function newMeter(): void
    {
        $this->resetValidation();
        $this->meterId = null;
        $this->meter = ['name' => '', 'kind' => 'water', 'unit_id' => (string) $this->realEstate()->units()->value('id'), 'number' => ''];
    }

    public function editMeter(int $id): void
    {
        $this->resetValidation();
        $meter = $this->findMeter($id);
        $this->meterId = $meter->id;
        $this->meter = ['name' => $meter->name, 'kind' => $meter->kind, 'unit_id' => (string) $meter->unit_id, 'number' => (string) $meter->number];
    }

    public function saveMeter(): void
    {
        abort_if($this->meter === null, 422);
        $realEstate = $this->realEstate();
        $this->meter['name'] = trim((string) ($this->meter['name'] ?? '')) ?: (RealEstateMeter::kindLabels()[$this->meter['kind'] ?? '']['label'] ?? '');
        $data = self::blankToNull($this->validate(Metering::rules($realEstate->id, 'meter.'), attributes: ['meter.name' => __('Name')])['meter']);

        if ($this->meterId) {
            $this->findMeter($this->meterId)->update($data);
        } else {
            $this->openMeterId = $realEstate->meters()->create($data)->id;
            $this->reading = ['read_on' => today()->toDateString(), 'value' => ''];
        }

        $this->reset('meter', 'meterId');
    }

    public function deleteMeter(): void
    {
        abort_if($this->meterId === null, 422);
        $this->deleteWithUndo($this->findMeter($this->meterId));
        $this->reset('meter', 'meterId', 'openMeterId');
    }

    public function openMeter(int $id): void
    {
        $this->resetValidation();
        $this->openMeterId = $this->openMeterId === $id ? null : $this->findMeter($id)->id;
        $this->reading = ['read_on' => today()->toDateString(), 'value' => ''];
    }

    public function saveReading(): void
    {
        abort_if($this->openMeterId === null, 422);
        $typed = $this->reading['value'];
        $this->reading['value'] = self::number($typed);

        try {
            $data = $this->validate(['reading.read_on' => ['required', 'date', 'before_or_equal:today'], 'reading.value' => ['required', 'numeric', 'min:0', 'max:9999999999']], attributes: ['reading.read_on' => __('Date'), 'reading.value' => __('Meter reading')])['reading'];
            Metering::read($this->findMeter($this->openMeterId), $data['read_on'], (float) $data['value'], 'reading.value');
        } catch (ValidationException $exception) {
            // Three decimals would otherwise be read as thousands the next time.
            $this->reading['value'] = $typed;

            throw $exception;
        }

        $this->reading['value'] = '';
        $this->dispatch('toast', message: __('Reading saved.'));
    }

    public function deleteReading(int $id): void
    {
        abort_if($this->openMeterId === null, 422);
        $this->deleteWithUndo(RealEstateMeterReading::where('meter_id', $this->findMeter($this->openMeterId)->id)->findOrFail($id));
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();
        $maintenances = $realEstate->maintenances()->with('unit')->get();
        $openRepairs = $realEstate->repairs()->where('status', '!=', RealEstateRepair::DONE)->count();

        return [
            'realEstate' => $realEstate,
            'units' => $realEstate->units()->get(),
            'summary' => RunningCosts::summary($realEstate, $this->year),
            'costs' => $realEstate->costs,
            'toCheck' => RunningCosts::toCheck($realEstate),
            'letOn' => RunningCosts::firstLetOn($realEstate),
            'repairs' => $this->section === 'repairs' ? $realEstate->repairs()->with(['unit', 'invoice'])->get()->sortBy(fn (RealEstateRepair $repair) => $repair->status === RealEstateRepair::DONE)->values() : collect(),
            'openRepairs' => $openRepairs,
            'maintenances' => $maintenances,
            'dueCount' => $maintenances->filter(fn (RealEstateMaintenance $row) => $row->isDue())->count(),
            'suggestions' => $this->section === 'maintenance' ? Upkeep::suggestions($realEstate->setRelation('maintenances', $maintenances)) : [],
            'meters' => $this->section === 'meters' ? Metering::overview($realEstate) : [],
            'years' => range((int) now()->year + 1, max(2000, min((int) now()->year - 4, (int) ($realEstate->purchase_date?->year ?? now()->year)))),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 2) => number_format((float) $value, $decimals, ',', '.').' €';
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
    $remove = 'ms-auto inline-flex min-h-11 items-center text-sm text-red-600 hover:underline dark:text-red-400';
    $types = \App\Models\RealEstateCost::typeLabels();
    $frequencies = \App\Models\RealEstateCost::frequencyLabels();
    $kinds = \App\Models\RealEstateMeter::kindLabels();
    $repairStates = \App\Models\RealEstateRepair::statusLabels();
    $number = fn ($value) => \App\Support\RealEstate\Metering::number((float) $value);
    $every = fn (int $months) => $months === 12 ? __('every year') : ($months % 12 === 0 ? __('every :count years', ['count' => $months / 12]) : trans_choice('every month|every :count months', $months));
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-section-nav area="real_estate" class="w-full md:w-auto" tab-property="section" :label="__('Costs')" :active="$section" :groups="['' => [
            'running' => ['💶', __('Running')],
            'repairs' => ['🛠️', __('Repairs'), null, $openRepairs ?: null],
            'maintenance' => ['🔧', __('Maintenance'), null, $dueCount ?: null],
            'meters' => ['🔢', __('Meters')],
        ]]" />
        @if ($section === 'running')
            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                {{ __('Year') }}
                <select wire:model.live="year" class="min-h-11 rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                    @foreach ($years as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
                </select>
            </label>
        @endif
    </div>

    {{-- ── Running costs ─────────────────────────────────────────── --}}
    @if ($section === 'running')
        @if ($toCheck->isNotEmpty())
            <section class="{{ $card }} p-5" aria-labelledby="check-heading">
                <h3 id="check-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Who pays now that the property is let?') }}</h3>
                <p class="{{ $muted }}">{{ __('The first lease starts on :date. Decide once for every cost from before.', ['date' => $letOn->format('d.m.Y')]) }}</p>
                <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($toCheck as $row)
                        <li wire:key="check-{{ $row->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3">
                            <div class="min-w-0 flex-1 basis-48">
                                <p class="font-medium text-gray-900 dark:text-gray-100">{{ $row->label }}</p>
                                <p class="{{ $muted }}">{{ $euro($row->amount) }} {{ $frequencies[$row->frequency] }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                @unless (in_array($row->type, \App\Models\RealEstateCost::OWN_TYPES, true))
                                    <x-secondary-button type="button" class="min-h-11" wire:click="decide({{ $row->id }}, 'recoverable')">{{ __('The tenants') }}</x-secondary-button>
                                @endunless
                                <x-secondary-button type="button" class="min-h-11" wire:click="decide({{ $row->id }}, 'own')">{{ __('Still me') }}</x-secondary-button>
                                <x-secondary-button type="button" class="min-h-11" wire:click="decide({{ $row->id }}, 'ends')">{{ __('It ends') }}</x-secondary-button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($costs->isEmpty() && ! $cost)
            <x-empty-state icon="banknotes" :title="__('What does the property cost every year?')" :text="__('Add property tax, insurance or management once. Then you see what stays with you, and the utility statement and the tax estimate fill themselves.')">
                <x-primary-button type="button" wire:click="newCost">{{ __('Add a cost') }}</x-primary-button>
                @if ($realEstate->monthly_costs > 0)
                    <x-secondary-button type="button" wire:click="adoptFlatAmount">{{ __('Take over :amount per month', ['amount' => $euro($realEstate->monthly_costs)]) }}</x-secondary-button>
                @endif
            </x-empty-state>
        @else
            <section class="{{ $card }} p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($summary['monthly_own']) }}</p>
                        <p class="mt-1 {{ $muted }}">{{ __('stay with you per month') }}@if ($summary['monthly_recoverable'] > 0) · {{ __('the tenants pay :amount', ['amount' => $euro($summary['monthly_recoverable'])]) }}@endif</p>
                    </div>
                    @unless ($cost)
                        <x-primary-button type="button" wire:click="newCost" class="min-h-11">{{ __('Add a cost') }}</x-primary-button>
                    @endunless
                </div>
                <dl class="mt-4 space-y-1.5 border-t border-gray-100 pt-4 text-sm dark:border-gray-700">
                    @foreach ([__('Running costs of your own') => $summary['own'], __('Paid by the tenants') => $summary['recoverable'], __('Repairs') => $summary['repairs'], __('Maintenance') => $summary['maintenance']] as $label => $value)
                        @if ($value > 0)
                            <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($value) }}</dd></div>
                        @endif
                    @endforeach
                    <div class="flex justify-between gap-3 font-semibold"><dt class="text-gray-900 dark:text-gray-100">{{ __('Total :year', ['year' => $year]) }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($summary['total']) }}</dd></div>
                </dl>
            </section>
        @endif

        @if ($cost)
            <form wire:submit="saveCost" class="{{ $card }} space-y-4 p-5" x-data x-init="$el.querySelector('select')?.focus()">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $costId ? __('Edit cost') : __('Add a cost') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="lg:col-span-2">
                        <x-input-label for="cost-type" :value="__('Kind')" />
                        <select id="cost-type" wire:model.live="cost.type" class="{{ $input }}">
                            @foreach ($types as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div class="lg:col-span-2">
                        <x-input-label for="cost-label" :value="__('Description')" />
                        <input id="cost-label" wire:model="cost.label" placeholder="{{ $types[$cost['type']] ?? '' }}" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('cost.label')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label unit for="cost-amount" :value="__('Amount (€)')" />
                        <span class="e11-unit" data-unit="€"><input id="cost-amount" inputmode="decimal" wire:model="cost.amount" class="{{ $input }}"></span>
                        <x-input-error :messages="$errors->get('cost.amount')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="cost-frequency" :value="__('Payment')" />
                        <select id="cost-frequency" wire:model="cost.frequency" class="{{ $input }}">
                            @foreach ($frequencies as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="cost-start" :value="__('First payment')" />
                        <input id="cost-start" type="date" wire:model="cost.starts_on" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('cost.starts_on')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="cost-end" :value="__('Last payment')" />
                        <input id="cost-end" type="date" wire:model="cost.ends_on" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('cost.ends_on')" class="mt-1" />
                    </div>
                </div>
                <p class="{{ $muted }}">{{ __('The first payment sets the month it is due. Leave both dates empty for a cost that has always been there.') }}</p>
                @if (in_array($cost['type'], \App\Models\RealEstateCost::OWN_TYPES, true))
                    <p class="{{ $muted }}">{{ __('This cost always stays with you, it must not be passed on to tenants.') }}</p>
                @else
                    <fieldset>
                        <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Who pays?') }}</legend>
                        <div class="mt-1 flex flex-wrap gap-x-6">
                            <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="radio" value="0" wire:model="cost.recoverable" class="border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ __('I pay it') }}</label>
                            <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="radio" value="1" wire:model="cost.recoverable" class="border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ __('The tenants, through the utility statement') }}</label>
                        </div>
                    </fieldset>
                @endif
                <div>
                    <x-input-label for="cost-notes" :value="__('Notes')" />
                    <input id="cost-notes" wire:model="cost.notes" maxlength="500" class="{{ $input }}">
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('cost', null)">{{ __('Cancel') }}</x-secondary-button>
                    @if ($costId)<button type="button" wire:click="deleteCost" class="{{ $remove }}">{{ __('Delete') }}</button>@endif
                </div>
            </form>
            @if ($costId)
                <section class="{{ $card }} p-5"><livewire:documents-panel type="real_estate_cost" :id="$costId" :wire:key="'documents-cost-'.$costId" /></section>
            @endif
        @endif

        @foreach ([[__('You pay'), $costs->reject->isRecoverableOn(today())], [__('The tenants pay'), $costs->filter->isRecoverableOn(today())]] as [$heading, $rows])
            @if ($rows->isNotEmpty())
                <section class="{{ $card }}">
                    <h3 class="px-5 pt-4 font-semibold text-gray-900 dark:text-gray-100">{{ $heading }}</h3>
                    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <li wire:key="cost-{{ $row->id }}">
                                <button type="button" wire:click="editCost({{ $row->id }})" class="flex w-full items-center justify-between gap-4 px-5 py-3 text-start hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $row->label }}</span>
                                        <span class="block {{ $muted }}">{{ collect([$row->label === $types[$row->type] ? null : $types[$row->type], $row->starts_on ? __('from :date', ['date' => $row->starts_on->format('d.m.Y')]) : null, $row->ends_on ? ($row->ends_on->lt(today()) ? __('ended :date', ['date' => $row->ends_on->format('d.m.Y')]) : __('until :date', ['date' => $row->ends_on->format('d.m.Y')])) : null, $row->recoverable && $row->recoverable_from?->isFuture() ? __('the tenants from :date', ['date' => $row->recoverable_from->format('d.m.Y')]) : null, $row->notes])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <span @class(['shrink-0 text-end', 'opacity-50' => ! $row->isActiveOn(today())])>
                                        <span class="block font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row->amount) }}</span>
                                        <span class="block {{ $muted }}">{{ $frequencies[$row->frequency] }}</span>
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @endforeach
    @endif

    {{-- ── Ticking off a repair or a service ────────────────────────── --}}
    @if ($finishing)
        <form wire:submit="saveDone" class="{{ $card }} space-y-4 p-5" x-data x-init="$el.scrollIntoView({ block: 'nearest' })">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $finishing['kind'] === 'repair' ? __('Repair finished') : __('Maintenance done') }}</h3>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <x-input-label for="done-on" :value="__('Done on')" />
                    <input id="done-on" type="date" max="{{ today()->toDateString() }}" wire:model="done.done_on" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('done.done_on')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="done-contractor" :value="__('Company')" />
                    <input id="done-contractor" wire:model="done.contractor" class="{{ $input }}">
                </div>
                <div>
                    <x-input-label unit for="done-amount" :value="__('Invoice amount (€)')" />
                    <span class="e11-unit" data-unit="€"><input id="done-amount" inputmode="decimal" wire:model="done.amount" class="{{ $input }}"></span>
                    <x-input-error :messages="$errors->get('done.amount')" class="mt-1" />
                </div>
                <div>
                    <x-input-label unit for="done-labor" :value="__('of which labour costs (€)')" />
                    <span class="e11-unit" data-unit="€"><input id="done-labor" inputmode="decimal" wire:model="done.labor_amount" class="{{ $input }}"></span>
                    <x-input-error :messages="$errors->get('done.labor_amount')" class="mt-1" />
                </div>
            </div>
            <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="done.paid" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ __('Already paid') }}</label>
            <p class="{{ $muted }}">{{ __('With an amount, it counts for the tax in the year it is paid. It does not count in the renovation budget.') }}</p>
            <div class="flex flex-wrap items-center gap-2">
                <x-primary-button>{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('finishing', null)">{{ __('Cancel') }}</x-secondary-button>
            </div>
        </form>
    @endif

    {{-- ── Repairs ───────────────────────────────────────────────── --}}
    @if ($section === 'repairs')
        @if ($repair)
            <form wire:submit="saveRepair" class="{{ $card }} space-y-4 p-5">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $repairId ? __('Edit repair') : __('Report a repair') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2">
                        <x-input-label for="repair-title" :value="__('What is broken?')" />
                        <input id="repair-title" wire:model="repair.title" placeholder="{{ __('e.g. tap in the bathroom drips') }}" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('repair.title')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="repair-unit" :value="__('Where')" />
                        <select id="repair-unit" wire:model="repair.unit_id" class="{{ $input }}">
                            <option value="">{{ __('Whole house') }}</option>
                            @foreach ($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="repair-reported" :value="__('Reported on')" />
                        <input id="repair-reported" type="date" max="{{ today()->toDateString() }}" wire:model="repair.reported_on" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('repair.reported_on')" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="repair-contractor" :value="__('Company')" />
                        <input id="repair-contractor" wire:model="repair.contractor" class="{{ $input }}">
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="repair-status" :value="__('Status')" />
                        <select id="repair-status" wire:model="repair.status" class="{{ $input }}">
                            @foreach (collect($repairStates)->except('done') as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div class="sm:col-span-2 lg:col-span-4">
                        <x-input-label for="repair-description" :value="__('Notes')" />
                        <textarea id="repair-description" rows="2" wire:model="repair.description" class="{{ $input }}"></textarea>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('repair', null)">{{ __('Cancel') }}</x-secondary-button>
                    @if ($repairId)
                        @if ($repairs->firstWhere('id', $repairId)?->status === 'done')<button type="button" wire:click="reopenRepair" class="{{ $textLink }}">{{ __('Open again') }}</button>@endif
                        <button type="button" wire:click="deleteRepair" @if ($question = \App\Support\UndoDelete::question($repairs->firstWhere('id', $repairId), __('Delete this repair?'))) wire:confirm="{{ $question }}" @endif class="{{ $remove }}">{{ __('Delete') }}</button>
                    @endif
                </div>
            </form>
            @if ($repairId)
                <section class="{{ $card }} p-5"><livewire:documents-panel type="real_estate_repair" :id="$repairId" :wire:key="'documents-repair-'.$repairId" /></section>
            @endif
        @endif

        @if ($repairs->isEmpty() && ! $repair)
            <x-empty-state icon="wrench-screwdriver" :title="__('Is something broken?')" :text="__('Note the damage as soon as it is reported. When it is fixed, add the amount – it goes straight into the tax estimate.')">
                <x-primary-button type="button" wire:click="newRepair">{{ __('Report a repair') }}</x-primary-button>
            </x-empty-state>
        @elseif ($repairs->isNotEmpty())
            <section class="{{ $card }}">
                <div class="flex items-center justify-between gap-3 px-5 pt-4">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $openRepairs > 0 ? trans_choice(':count repair open|:count repairs open', $openRepairs) : __('Everything fixed') }}</h3>
                    @unless ($repair)<x-primary-button type="button" wire:click="newRepair" class="min-h-11">{{ __('Report a repair') }}</x-primary-button>@endunless
                </div>
                <ul class="divide-y divide-gray-100 pb-1 dark:divide-gray-700">
                    @foreach ($repairs as $row)
                        <li wire:key="repair-{{ $row->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3">
                            <button type="button" wire:click="editRepair({{ $row->id }})" class="min-w-0 flex-1 basis-56 text-start">
                                <span class="block font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $row->title }}</span>
                                <span class="block {{ $muted }}">{{ collect([$row->unit?->name ?? __('Whole house'), $row->status === 'done' ? __('fixed :date', ['date' => $row->done_on?->format('d.m.Y')]) : __('reported :date', ['date' => $row->reported_on->format('d.m.Y')]), $row->status === 'ordered' ? $repairStates['ordered'] : null, $row->contractor])->filter()->implode(' · ') }}</span>
                            </button>
                            @if ($row->status !== 'done')
                                <x-secondary-button type="button" class="min-h-11" wire:click="startDone('repair', {{ $row->id }})">{{ __('Fixed') }}</x-secondary-button>
                            @elseif ($row->invoice)
                                <a href="{{ route('real-estate.show', ['realEstate' => $realEstateId, 'tab' => 'invoices']) }}" wire:navigate class="font-medium tabular-nums text-gray-900 hover:underline dark:text-gray-100">{{ $euro($row->invoice->amount) }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif

    {{-- ── Maintenance ───────────────────────────────────────────── --}}
    @if ($section === 'maintenance')
        @if ($maintenance)
            <form wire:submit="saveMaintenance" class="{{ $card }} space-y-4 p-5">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $maintenanceId ? __('Edit maintenance') : __('Plan maintenance') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2">
                        <x-input-label for="maintenance-title" :value="__('What has to be done?')" />
                        <input id="maintenance-title" wire:model="maintenance.title" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('maintenance.title')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="maintenance-interval" :value="__('Every … months')" />
                        <input id="maintenance-interval" type="number" min="1" max="240" wire:model="maintenance.interval_months" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('maintenance.interval_months')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="maintenance-due" :value="__('Next due')" />
                        <input id="maintenance-due" type="date" wire:model="maintenance.due_on" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('maintenance.due_on')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="maintenance-unit" :value="__('Where')" />
                        <select id="maintenance-unit" wire:model="maintenance.unit_id" class="{{ $input }}">
                            <option value="">{{ __('Whole house') }}</option>
                            @foreach ($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="maintenance-contractor" :value="__('Company')" />
                        <input id="maintenance-contractor" wire:model="maintenance.contractor" class="{{ $input }}">
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="maintenance-notes" :value="__('Notes')" />
                        <input id="maintenance-notes" wire:model="maintenance.notes" class="{{ $input }}">
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('maintenance', null)">{{ __('Cancel') }}</x-secondary-button>
                    @if ($maintenanceId)<button type="button" wire:click="deleteMaintenance" @if ($question = \App\Support\UndoDelete::question($maintenances->firstWhere('id', $maintenanceId), __('Delete this entry?'))) wire:confirm="{{ $question }}" @endif class="{{ $remove }}">{{ __('Delete') }}</button>@endif
                </div>
            </form>
            @if ($maintenanceId)
                <section class="{{ $card }} space-y-3 p-5">
                    @if ($dates = $maintenances->firstWhere('id', $maintenanceId)?->done_dates)
                        <p class="text-sm text-gray-700 dark:text-gray-300"><span class="font-medium">{{ __('Done on') }}:</span> {{ collect($dates)->map(fn ($date) => \Illuminate\Support\Carbon::parse($date)->format('d.m.Y'))->implode(', ') }}</p>
                    @endif
                    <livewire:documents-panel type="real_estate_maintenance" :id="$maintenanceId" :wire:key="'documents-maintenance-'.$maintenanceId" />
                </section>
            @endif
        @endif

        @if ($maintenances->isEmpty() && ! $maintenance)
            <x-empty-state icon="calendar-days" :title="__('What has to be checked regularly?')" :text="__('The app reminds you a week before, the day before and on the day. Every date stays on record, for example for the insurance.')">
                <x-primary-button type="button" wire:click="newMaintenance">{{ __('Plan maintenance') }}</x-primary-button>
            </x-empty-state>
        @elseif ($maintenances->isNotEmpty())
            <section class="{{ $card }}">
                <div class="flex items-center justify-between gap-3 px-5 pt-4">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $dueCount > 0 ? trans_choice(':count check due|:count checks due', $dueCount) : __('Nothing due') }}</h3>
                    @unless ($maintenance)<x-primary-button type="button" wire:click="newMaintenance" class="min-h-11">{{ __('Plan maintenance') }}</x-primary-button>@endunless
                </div>
                <ul class="divide-y divide-gray-100 pb-1 dark:divide-gray-700">
                    @foreach ($maintenances as $row)
                        <li wire:key="maintenance-{{ $row->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3">
                            <button type="button" wire:click="editMaintenance({{ $row->id }})" class="min-w-0 flex-1 basis-56 text-start">
                                <span class="block font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $row->title }}</span>
                                <span class="block {{ $muted }}">
                                    <span @class(['font-medium text-amber-700 dark:text-amber-300' => $row->isDue()])>{{ $row->isDue() ? __('due since :date', ['date' => $row->due_on->format('d.m.Y')]) : __('due :date', ['date' => $row->due_on->format('d.m.Y')]) }}</span>
                                    · {{ collect([$every($row->interval_months), $row->unit?->name, $row->contractor, ($row->done_dates[0] ?? null) ? __('last done :date', ['date' => \Illuminate\Support\Carbon::parse($row->done_dates[0])->format('d.m.Y')]) : null])->filter()->implode(' · ') }}
                                </span>
                            </button>
                            <x-secondary-button type="button" class="min-h-11" wire:click="startDone('maintenance', {{ $row->id }})">{{ __('Done') }}</x-secondary-button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($suggestions !== [] && ! $maintenance)
            <section class="px-1">
                <h3 class="{{ $muted }}">{{ __('Often needed') }}</h3>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($suggestions as $row)
                        <button type="button" wire:click="newMaintenance({{ \Illuminate\Support\Js::from($row['title']) }}, {{ $row['interval_months'] }})" class="min-h-11 rounded-full bg-white px-4 text-sm text-gray-700 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">＋ {{ $row['title'] }}</button>
                    @endforeach
                </div>
            </section>
        @endif
        <livewire:real-estate.parts :real-estate-id="$realEstateId" wire:key="parts" />
    @endif

    {{-- ── Meters ────────────────────────────────────────────────── --}}
    @if ($section === 'meters')
        @if ($meter)
            <form wire:submit="saveMeter" class="{{ $card }} space-y-4 p-5">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $meterId ? __('Edit meter') : __('Add a meter') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <x-input-label for="meter-kind" :value="__('Kind')" />
                        <select id="meter-kind" wire:model.live="meter.kind" class="{{ $input }}">
                            @foreach ($kinds as $key => $kind)<option value="{{ $key }}">{{ $kind['label'] }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="meter-unit" :value="__('Where')" />
                        <select id="meter-unit" wire:model="meter.unit_id" class="{{ $input }}">
                            <option value="">{{ __('Whole house') }}</option>
                            @foreach ($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="meter-name" :value="__('Name')" />
                        <input id="meter-name" wire:model="meter.name" placeholder="{{ $kinds[$meter['kind']]['label'] ?? '' }}" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('meter.name')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="meter-number" :value="__('Meter number')" />
                        <input id="meter-number" wire:model="meter.number" class="{{ $input }}">
                    </div>
                </div>
                <p class="{{ $muted }}">{{ __('After an exchange, add the new meter as a meter of its own. The use of both adds up.') }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('meter', null)">{{ __('Cancel') }}</x-secondary-button>
                    @if ($meterId)<button type="button" wire:click="deleteMeter" class="{{ $remove }}">{{ __('Delete') }}</button>@endif
                </div>
            </form>
        @endif

        @if ($meters === [] && ! $meter)
            <x-empty-state icon="chart-bar" :title="__('Split costs by consumption')" :text="__('Add the water and heating meters of every flat and note the readings at the end of the year and when tenants change. The utility statement does the rest.')">
                <x-primary-button type="button" wire:click="newMeter">{{ __('Add a meter') }}</x-primary-button>
            </x-empty-state>
        @elseif ($meters !== [])
            <section class="{{ $card }}">
                <div class="flex items-center justify-between gap-3 px-5 pt-4">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Meters') }}</h3>
                    @unless ($meter)<x-primary-button type="button" wire:click="newMeter" class="min-h-11">{{ __('Add a meter') }}</x-primary-button>@endunless
                </div>
                @foreach (collect($meters)->groupBy(fn ($row) => $row['meter']->unit?->name ?? __('Whole house')) as $place => $rows)
                    <h4 class="px-5 pt-4 {{ $muted }}">{{ $place }}</h4>
                    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            @php($gauge = $row['meter'])
                            <li wire:key="meter-{{ $gauge->id }}">
                                <button type="button" wire:click="openMeter({{ $gauge->id }})" aria-expanded="{{ $openMeterId === $gauge->id ? 'true' : 'false' }}" class="flex w-full items-center justify-between gap-4 px-5 py-3 text-start hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $gauge->name }}</span>
                                        <span class="block {{ $muted }}">{{ collect([$gauge->name === $kinds[$gauge->kind]['label'] ? null : $kinds[$gauge->kind]['label'], $gauge->number ? __('No. :number', ['number' => $gauge->number]) : null, $row['used'] !== null ? __(':value :unit used since :date', ['value' => $number($row['used']), 'unit' => $gauge->measure(), 'date' => $row['since']->read_on->format('d.m.Y')]) : null])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <span class="shrink-0 text-end">
                                        @if ($row['last'])
                                            <span class="block font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $number($row['last']->value) }} {{ $gauge->measure() }}</span>
                                            <span class="block {{ $muted }}">{{ $row['last']->read_on->format('d.m.Y') }}</span>
                                        @else
                                            <span class="{{ $muted }}">{{ __('Not read yet') }}</span>
                                        @endif
                                    </span>
                                </button>
                                @if ($openMeterId === $gauge->id)
                                    <div class="space-y-3 px-5 pb-4">
                                        <form wire:submit="saveReading" class="flex flex-wrap items-end gap-3">
                                            <label class="{{ $muted }}">{{ __('Date') }}<input type="date" max="{{ today()->toDateString() }}" wire:model="reading.read_on" class="{{ $input }}"></label>
                                            <label class="{{ $muted }} w-36">{{ __('Meter reading') }}<input inputmode="decimal" wire:model="reading.value" class="{{ $input }}"></label>
                                            <x-primary-button class="min-h-11">{{ __('Save reading') }}</x-primary-button>
                                            <button type="button" wire:click="editMeter({{ $gauge->id }})" class="{{ $textLink }}">{{ __('Edit meter') }}</button>
                                        </form>
                                        <x-input-error :messages="array_merge($errors->get('reading.value'), $errors->get('reading.read_on'))" />
                                        <ul class="text-sm">
                                            @foreach ($gauge->readings->reverse() as $entry)
                                                <li wire:key="reading-{{ $entry->id }}" class="flex items-center gap-4">
                                                    <span class="w-24 text-gray-500 dark:text-gray-400">{{ $entry->read_on->format('d.m.Y') }}</span>
                                                    <span class="tabular-nums text-gray-900 dark:text-gray-100">{{ $number($entry->value) }} {{ $gauge->measure() }}</span>
                                                    <button type="button" wire:click="deleteReading({{ $entry->id }})" class="flex size-11 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Delete the reading of :date', ['date' => $entry->read_on->format('d.m.Y')]) }}">×</button>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endforeach
            </section>
        @endif
    @endif
</div>
