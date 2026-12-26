<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Support\RealEstate\AnnexV;
use App\Support\RealEstate\AnnexVDetails;
use App\Support\RealEstate\BuildingDepreciation;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\FifteenPercentLimit;
use App\Support\RealEstate\FiledYear;
use App\Support\RealEstate\PropertyTaxInput;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\SaleGain;
use App\Support\RealEstate\TaxCase;
use App\Support\RealEstate\TaxCatalogue;
use App\Support\RealEstate\TaxEntries;
use App\Support\Tax\TaxFillIn;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The tax of a property in one year: the lines of Anlage V, things depreciated on their own, the 15 %
 * limit, special cases and the next ten years.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'year', except: 0)]
    public int $year = 0;

    /** @var array<string, string>|null */
    public ?array $asset = null;

    #[Locked]
    public ?int $assetId = null;

    /** @var array<string, string> */
    public array $depreciation = [];

    /** @var array<string, mixed> */
    public array $special = [];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $realEstate = $this->realEstate($realEstateId);
        $this->realEstateId = $realEstate->id;
        $this->year = $this->year >= 2000 && $this->year <= 2100 ? $this->year : (int) now()->year;
        $this->loadDepreciation($realEstate);
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function loadDepreciation(RealEstate $realEstate): void
    {
        $this->depreciation = [
            'depreciation_method' => $realEstate->depreciation_method,
            'depreciation_rate' => PropertyTaxInput::text($realEstate->depreciation_rate),
            'special_depreciation_base' => PropertyTaxInput::text($realEstate->special_depreciation_base),
        ];
        $this->special = array_map(fn (mixed $value): mixed => is_float($value) || is_int($value) ? PropertyTaxInput::text((float) $value) : $value, TaxCase::of($realEstate)->toArray());
    }

    public function saveSpecial(): void
    {
        $this->special = PropertyTaxInput::numbers($this->special, ['predecessor_cost', 'predecessor_building', 'predecessor_written', 'report_years', 'sale_price', 'sale_costs']);
        $values = $this->validate(TaxCase::rules('special.'), attributes: TaxCase::attributes('special.'))['special'];
        $realEstate = $this->realEstate();
        TaxCase::save($realEstate, $values);
        $this->loadDepreciation($realEstate);
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * The figure another tax program shows for a line.
     */
    public function compareLine(string $key, string $value): void
    {
        $this->resetErrorBag('compare.'.$key);

        if (! AnnexVDetails::compare($this->realEstate(), $this->year, $key, $value)) {
            $this->addError('compare.'.$key, __('Please enter an amount.'));
        }
    }

    public function setEntry(string $key, string $value): void
    {
        $this->resetErrorBag('entry.'.$key);

        if (! TaxEntries::set($this->realEstate(), $this->year, $key, $value)) {
            $this->addError('entry.'.$key, __('Please enter an amount.'));
        }
    }

    public function saveDepreciation(): void
    {
        $data = PropertyTaxInput::numbers($this->depreciation, ['depreciation_rate', 'special_depreciation_base']);
        $this->depreciation = array_map(strval(...), $data);
        $values = $this->validate(PropertyTaxInput::depreciationRules('depreciation.'))['depreciation'];
        $realEstate = $this->realEstate();
        $realEstate->update(array_map(fn (mixed $value) => $value === '' ? null : $value, $values));
        $this->loadDepreciation($realEstate);
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function keepYear(): void
    {
        FiledYear::keep($this->realEstate(), $this->year);
        $this->dispatch('toast', message: __('Year :year is kept as filed.', ['year' => $this->year]));
    }

    public function releaseYear(): void
    {
        FiledYear::release($this->realEstate(), $this->year);
    }

    // ── Things depreciated on their own ──────────────────────────────────
    public function newAsset(string $kind = RealEstateAsset::ITEM): void
    {
        $this->resetValidation();
        $this->assetId = null;
        $this->asset = ['kind' => $kind, 'label' => '', 'acquired_on' => today()->toDateString(), 'cost' => '', 'useful_years' => '10', 'ends_on' => '', 'invoice_id' => '', 'in_purchase_price' => false];
    }

    public function editAsset(int $id): void
    {
        $this->resetValidation();
        $asset = $this->realEstate()->assets()->findOrFail($id);
        $this->assetId = $asset->id;
        $this->asset = [
            'kind' => $asset->kind, 'label' => $asset->label, 'acquired_on' => $asset->acquired_on->toDateString(), 'cost' => PropertyTaxInput::text($asset->cost),
            'useful_years' => (string) $asset->useful_years, 'ends_on' => (string) $asset->ends_on?->toDateString(), 'invoice_id' => (string) $asset->invoice_id, 'in_purchase_price' => $asset->in_purchase_price,
        ];
    }

    /**
     * Choosing the invoice fills in the rest.
     */
    public function updatedAssetInvoiceId(string $value): void
    {
        $invoice = $value === '' ? null : $this->realEstate()->invoices()->find((int) $value);

        if ($invoice && $this->asset) {
            $this->asset['cost'] = PropertyTaxInput::text($invoice->amount);
            $this->asset['acquired_on'] = $invoice->invoice_date->toDateString();
            $this->asset['label'] = $this->asset['label'] ?: (string) $invoice->vendor;
        }
    }

    public function saveAsset(): void
    {
        abort_if($this->asset === null, 404);
        $realEstate = $this->realEstate();
        $this->asset = PropertyTaxInput::numbers($this->asset, ['cost']);
        $data = $this->validate(PropertyTaxInput::assetRules($realEstate, 'asset.'), attributes: ['asset.label' => __('Description'), 'asset.cost' => __('Cost (gross)')])['asset'];
        PropertyTaxInput::saveAsset($realEstate, $data, Auth::id(), $this->assetId);
        $this->asset = null;
    }

    public function deleteAsset(int $id): void
    {
        $this->deleteWithUndo($this->realEstate()->assets()->findOrFail($id));
        $this->asset = null;
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();
        $tax = RealEstateTax::forYear($realEstate, $this->year);
        $firstYear = $realEstate->purchase_date->year ?? (int) now()->year;

        return [
            'realEstate' => $realEstate,
            'tax' => $tax,
            'years' => range(min($firstYear, (int) now()->year), (int) now()->year + 3),
            'lines' => $tax['rental'] ? array_map(fn (array $row): array => ['text' => TaxFillIn::text($row['value'], $row['type'])] + $row, AnnexV::filled($realEstate, $this->year, $tax['rental'])) : [],
            'details' => $tax['rental'] ? AnnexVDetails::of($realEstate, $this->year, $tax['rental']) : [],
            'outlook' => $this->year === (int) now()->year ? EstateTaxYear::forecast($realEstate) : null,
            'sale' => SaleGain::of($realEstate),
            'limit' => FifteenPercentLimit::of($realEstate),
            'filed' => $tax['rental'] ? FiledYear::compare($realEstate, $this->year, $tax['rental']) : null,
            'assets' => $realEstate->assets,
            'invoices' => $this->asset === null ? collect() : $realEstate->invoices->sortByDesc('invoice_date'),
            'entries' => TaxEntries::of($realEstate, $this->year),
            'forecast' => $tax['rental'] ? RealEstateTax::forecast($realEstate) : [],
            'rate' => BuildingDepreciation::rate($realEstate),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-600 dark:text-gray-400';
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-center gap-3">
        <select wire:model.live="year" aria-label="{{ __('Tax year') }}" class="min-h-10 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
            @foreach ($years as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
        </select>
        <p class="{{ $muted }}">
            {{ $realEstate->rentalShare() === 100 ? __('Let – rental income (Anlage V)') : ($realEstate->rentalShare() === 0 ? __('Lived in – tax reductions (§ 35a, § 35c)') : __(':share % let, the rest lived in', ['share' => $realEstate->rentalShare()])) }}
            · {{ __('personal tax rate :rate %', ['rate' => number_format($realEstate->tax_rate, 0)]) }}
        </p>
    </div>

    @foreach ($tax['warnings'] as $warning)
        <p class="rounded-xl bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="status">{{ $warning }}</p>
    @endforeach

    @if ($tax['rental'])
        @php($rental = $tax['rental'])
        <section class="{{ $card }} p-5" aria-labelledby="rental-tax-heading">
            <h3 id="rental-tax-heading" class="{{ $muted }}">{{ $rental['effect'] >= 0 ? __('Tax saving :year, about', ['year' => $year]) : __('Additional tax :year, about', ['year' => $year]) }}</h3>
            <p @class(['text-3xl font-semibold tabular-nums', 'text-green-700 dark:text-green-400' => $rental['effect'] >= 0, 'text-red-700 dark:text-red-400' => $rental['effect'] < 0])>{{ $euro(abs($rental['effect'])) }}</p>
            <dl class="mt-4 space-y-1.5 text-sm">
                @foreach ([
                    __('Rent income') => $rental['rent'] + $rental['extra_income'],
                    __('Depreciation of the building (:rate %)', ['rate' => number_format($rate, 1, ',', '')]) => -$rental['depreciation'] - $rental['special'] - $rental['monument'],
                    __('Kitchen, furniture and the like') => -$rental['items'],
                    __('Loan interest') => -$rental['interest'],
                    __('Upkeep of the property') => -$rental['maintenance'] - array_sum($rental['spread']),
                    __('Running costs') => -$rental['costs'],
                    __('Other costs') => -$rental['other'] - ($rental['entries']['financing'] ?? 0) - ($rental['entries']['annuities'] ?? 0),
                ] as $text => $amount)
                    @if (abs($amount) >= 0.005)<div class="flex justify-between gap-4"><dt class="text-gray-600 dark:text-gray-300">{{ $text }}</dt><dd class="shrink-0 whitespace-nowrap tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($amount, 2) }}</dd></div>@endif
                @endforeach
                <div class="flex justify-between gap-4 border-t border-gray-100 pt-1.5 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ $rental['result'] < 0 ? __('Loss from letting') : __('Income from letting') }}</dt><dd class="shrink-0 whitespace-nowrap tabular-nums">{{ $euro($rental['result'], 2) }}</dd></div>
            </dl>
            @if ($filed)
                <div class="mt-4 border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
                    @if ($filed['changes'] === [])
                        <p class="text-gray-700 dark:text-gray-300">✓ {{ __('Same as filed on :date.', ['date' => \Illuminate\Support\Carbon::parse($filed['filed_on'])->format('d.m.Y')]) }}</p>
                    @else
                        <p class="text-amber-800 dark:text-amber-200" role="status">{{ __('Changed since you filed it on :date. Tell the tax office if the notice is already there.', ['date' => \Illuminate\Support\Carbon::parse($filed['filed_on'])->format('d.m.Y')]) }}</p>
                        <ul class="mt-2 space-y-1.5">
                            @foreach ($filed['changes'] as $change)<li class="flex justify-between gap-4"><span class="min-w-0 text-gray-700 dark:text-gray-300">{{ $change['label'] }}</span><span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($change['filed']) }} → {{ $euro($change['now']) }}</span></li>@endforeach
                        </ul>
                        <button type="button" wire:click="keepYear" class="mt-1 me-4 min-h-10 text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Keep the new figures') }}</button>
                    @endif
                    <button type="button" wire:click="releaseYear" class="min-h-10 text-gray-600 hover:underline dark:text-gray-400">{{ __('No longer keep') }}</button>
                </div>
            @elseif ($year < now()->year)
                <button type="button" wire:click="keepYear" class="mt-3 min-h-10 text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Filed? Keep these figures') }}</button>
            @endif
        </section>

        @if ($outlook)
            <section class="{{ $card }} p-5" aria-labelledby="outlook-heading">
                <h3 id="outlook-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('By the end of the year') }}</h3>
                <p class="mt-1 text-gray-700 dark:text-gray-300">
                    @if ($outlook['result'] > 0) {{ __('About :amount of income from letting, that is :tax more tax.', ['amount' => $euro($outlook['result']), 'tax' => $euro(-$outlook['effect'])]) }}
                    @else {{ __('About :amount of loss from letting, that saves :tax of tax.', ['amount' => $euro(-$outlook['result']), 'tax' => $euro($outlook['effect'])]) }} @endif
                </p>
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-gray-600 dark:text-gray-400">{{ __('Rent received so far') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($outlook['received']) }}</dd></div>
                    <div><dt class="text-gray-600 dark:text-gray-400">{{ __('Still expected') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($outlook['expected']) }}</dd></div>
                    <div><dt class="text-gray-600 dark:text-gray-400">{{ __('Expenses until no tax is left') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($outlook['spend']) }}</dd></div>
                </dl>
                <p class="mt-3 {{ $muted }}">{{ __('1,000 € for repairs this year lower the tax by about :amount. The day you pay counts.', ['amount' => $euro($outlook['per_thousand'])]) }}</p>
                <a href="{{ route('real-estate.tax-year') }}" wire:navigate class="mt-1 inline-flex min-h-10 items-center text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('All properties and prepayments') }}</a>
            </section>
        @endif

        <x-detail-section :title="__('Anlage V line by line')" :hint="__('To type into WISO, ELSTER or another program')">
            <p class="{{ $muted }}">{{ __('Tap an amount to copy it. Line numbers are those of the 2025 form.') }}</p>
            @include('tax.fill-in', ['rows' => $lines])
            <a href="{{ route('tax-return.index', ['year' => min($year, (int) now()->year), 'tab' => 'export']) }}" wire:navigate class="mt-2 inline-flex min-h-10 items-center text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Whole tax return with official forms') }}</a>
        </x-detail-section>

        <x-detail-section :title="__('How each line comes about')" :hint="__('Calculation, single amounts and comparison')" wire:key="details-{{ $year }}">
            <p class="{{ $muted }}">{{ __('Type in what WISO or another program shows, then you see at once where it differs.') }}</p>
            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($details as $row)
                    <li wire:key="detail-{{ $year }}-{{ $row['key'] }}" class="py-3 text-sm">
                        <div class="flex items-start justify-between gap-3"><span class="min-w-0 font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }} <span class="font-normal text-gray-600 dark:text-gray-400">{{ __('Line :line', ['line' => $row['line']]) }}</span></span><span class="shrink-0 font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $row['type'] === 'percent' ? number_format($row['value'], 0, ',', '.').' %' : $euro($row['value'], 2) }}</span></div>
                        @foreach ($row['steps'] as $step)<p class="mt-0.5 text-gray-600 dark:text-gray-400">{{ $step }}</p>@endforeach
                        <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                            @if ($row['items'] !== [])
                                <details wire:ignore.self class="min-w-0 flex-1 basis-60">
                                    <summary class="flex min-h-10 cursor-pointer items-center text-indigo-600 dark:text-indigo-400">{{ trans_choice(':count single amount|:count single amounts', count($row['items']), ['count' => count($row['items'])]) }}</summary>
                                    <ul class="space-y-1 pb-1">@foreach ($row['items'] as $item)<li class="flex justify-between gap-3 text-gray-700 dark:text-gray-300"><span class="min-w-0 break-words">{{ $item['label'] }}@if ($item['date']) <span class="text-gray-600 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($item['date'])->format('d.m.Y') }}</span>@endif</span><span class="shrink-0 tabular-nums">{{ $euro($item['amount'], 2) }}</span></li>@endforeach</ul>
                                </details>
                            @endif
                            <label class="flex items-center gap-2 text-gray-600 dark:text-gray-400">{{ __('In the other program') }}<input type="text" inputmode="decimal" value="{{ PropertyTaxInput::text($row['other']) }}" wire:change="compareLine('{{ $row['key'] }}', $event.target.value)" class="min-h-10 w-28 rounded-lg border-gray-300 text-end text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"></label>
                            @if ($row['other'] !== null)<span @class(['font-medium', 'text-amber-800 dark:text-amber-300' => AnnexVDetails::differs($row['difference']), 'text-green-700 dark:text-green-400' => ! AnnexVDetails::differs($row['difference'])])>{{ AnnexVDetails::differs($row['difference']) ? __('Difference :amount', ['amount' => ($row['difference'] > 0 ? '+' : '').$euro($row['difference'], 2)]) : '✓ '.__('Same') }}</span>@endif
                        </div>
                        <x-input-error :messages="$errors->get('compare.'.$row['key'])" />
                    </li>
                @endforeach
            </ul>
        </x-detail-section>

        @if ($limit)
            <section class="{{ $card }} p-5" aria-labelledby="limit-heading">
                <h3 id="limit-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('15 % limit for renovation') }}</h3>
                <p class="mt-1 text-sm {{ $limit['over'] ? 'text-red-700 dark:text-red-400' : 'text-gray-700 dark:text-gray-300' }}">
                    @if ($limit['over']) {{ __('Exceeded by :amount. The renovation is depreciated with the building instead of counting at once, also for years already declared.', ['amount' => $euro($limit['used'] - $limit['limit'])]) }}
                    @elseif ($limit['open']) {{ __(':amount without VAT are still possible until :date.', ['amount' => $euro($limit['left']), 'date' => $limit['ends_on']->format('d.m.Y')]) }}
                    @else {{ __('Kept: the three years ended on :date.', ['date' => $limit['ends_on']->format('d.m.Y')]) }} @endif
                </p>
                <div class="mt-3 h-2.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="img" aria-label="{{ __(':used of :limit', ['used' => $euro($limit['used']), 'limit' => $euro($limit['limit'])]) }}"><div @class(['h-full rounded-full', 'bg-red-600' => $limit['over'], 'bg-indigo-600' => ! $limit['over']]) style="width: {{ min(100, $limit['limit'] > 0 ? $limit['used'] / $limit['limit'] * 100 : 0) }}%"></div></div>
                <p class="mt-1 text-xs tabular-nums text-gray-600 dark:text-gray-400">{{ __(':used of :limit', ['used' => $euro($limit['used']), 'limit' => $euro($limit['limit'])]) }} · {{ __(':percent % of the building', ['percent' => number_format($limit['percent'], 1, ',', '.')]) }}</p>
                @if ($limit['over_with_plan'])<p class="mt-3 rounded-xl bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('The budget still plans about :amount (net) within the three years. That would exceed the limit: starting part of it later can pay off.', ['amount' => $euro($limit['planned'])]) }}</p>@endif
                @if ($limit['invoices'] !== [])
                    <details class="mt-3 text-sm">
                        <summary class="flex min-h-10 cursor-pointer items-center text-indigo-600 dark:text-indigo-400">{{ trans_choice(':count invoice counts|:count invoices count', count($limit['invoices'])) }}</summary>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($limit['invoices'] as $row)
                                <li class="flex justify-between gap-4 py-2"><span class="min-w-0"><span class="block break-words text-gray-900 dark:text-gray-100">{{ $row['vendor'] }}</span><span class="block text-xs text-gray-600 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d.m.Y') }}@if ($row['assumed']) · {{ __('19 % VAT taken off') }}@endif</span></span><span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['net'], 2) }}</span></li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('Another net amount can be entered with the invoice. Yearly maintenance and extensions do not count.') }}</p>
                    </details>
                @endif
            </section>
        @endif

        <section class="{{ $card }} p-5" aria-labelledby="assets-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0"><h3 id="assets-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Kitchen, furniture and monument work') }}</h3><p class="{{ $muted }}">{{ __('Depreciated on their own, faster than the building.') }}</p></div>
                @if ($asset === null)<x-secondary-button type="button" wire:click="newAsset" class="min-h-10">{{ __('Add') }}</x-secondary-button>@endif
            </div>
            @if ($asset !== null)
                <form wire:submit="saveAsset" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <label class="{{ $label }}">{{ __('Kind') }}<select wire:model.live="asset.kind" class="{{ $input }}"><option value="item">{{ __('Kitchen, furniture, appliance') }}</option><option value="monument">{{ __('Certified work on a listed building') }}</option></select></label>
                    <label class="{{ $label }}">{{ __('Description') }}<input type="text" wire:model="asset.label" maxlength="255" placeholder="{{ __('e.g. fitted kitchen, ground floor') }}" class="{{ $input }}"><x-input-error :messages="$errors->get('asset.label')" /></label>
                    @if ($invoices->isNotEmpty())<label class="{{ $label }}">{{ __('Invoice') }}<select wire:model.live="asset.invoice_id" class="{{ $input }}"><option value="">{{ __('– none –') }}</option>@foreach ($invoices as $invoice)<option value="{{ $invoice->id }}">{{ $invoice->vendor }} · {{ $euro($invoice->amount) }}</option>@endforeach</select></label>@endif
                    <label class="{{ $label }}">{{ $asset['kind'] === 'item' ? __('Bought on') : __('Finished on') }}<input type="date" wire:model="asset.acquired_on" class="{{ $input }}"><x-input-error :messages="$errors->get('asset.acquired_on')" /></label>
                    <label class="{{ $label }}">{{ __('Cost (gross)') }}<input type="text" inputmode="decimal" wire:model="asset.cost" class="{{ $input }}"><x-input-error :messages="$errors->get('asset.cost')" /></label>
                    @if ($asset['kind'] === 'item')
                        <label class="{{ $label }}">{{ __('Useful life in years') }}<input type="number" min="1" max="50" wire:model="asset.useful_years" class="{{ $input }}"><x-input-error :messages="$errors->get('asset.useful_years')" /></label>
                        <label class="{{ $label }}">{{ __('Thrown away on') }}<input type="date" wire:model="asset.ends_on" class="{{ $input }}"><x-input-error :messages="$errors->get('asset.ends_on')" /></label>
                        @unless ($asset['invoice_id'])<label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="asset.in_purchase_price" class="size-5 rounded-sm border-gray-300 text-indigo-600"> {{ __('Included in the purchase price') }}</label>@endunless
                    @endif
                    <p class="text-xs text-gray-600 sm:col-span-2 lg:col-span-3 dark:text-gray-400">{{ $asset['kind'] === 'item' ? __('A fitted kitchen counts over ten years. Things up to 800 € without VAT count at once. Of a linked invoice only the rest counts as maintenance.') : __('Needs the certificate of the monument authority: 9 % for eight years, then 7 % for four.') }}</p>
                    <div class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-3">
                        <x-primary-button>{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('asset', null)">{{ __('Cancel') }}</x-secondary-button>
                        @if ($assetId)<button type="button" wire:click="deleteAsset({{ $assetId }})" class="ms-auto min-h-10 text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>@endif
                    </div>
                </form>
            @endif
            @if ($assets->isNotEmpty())
                <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($assets as $row)
                        <li wire:key="asset-{{ $row->id }}"><button type="button" wire:click="editAsset({{ $row->id }})" class="flex min-h-12 w-full items-center justify-between gap-4 py-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700/40">
                            <span class="min-w-0"><span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $row->label }}</span><span class="block text-xs text-gray-600 dark:text-gray-400">{{ $euro($row->cost) }} · {{ $row->acquired_on->format('m/Y') }} · {{ $row->kind === 'monument' ? __('monument') : ($row->isLowValue() ? __('at once') : trans_choice(':count year|:count years', $row->useful_years)) }}</span></span>
                            <span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row->depreciationIn($year), 2) }}</span>
                        </button></li>
                    @endforeach
                </ul>
            @endif
        </section>

        <x-detail-section :title="__('What counts how?')" :hint="__('Kitchen, bathroom, extension …')">
            @php($groups = TaxCatalogue::groups())
            <div class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach (TaxCatalogue::grouped() as $group => $rows)
                    <div class="py-3">
                        <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $groups[$group]['label'] }}</h4>
                        <p class="{{ $muted }}">{{ $groups[$group]['hint'] }}</p>
                        <ul class="mt-2 space-y-1.5 text-sm">
                            @foreach ($rows as $row)<li><span class="text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span>@if ($row['years']) <span class="text-gray-600 dark:text-gray-400">· {{ trans_choice(':count year|:count years', $row['years']) }}</span>@endif @if ($row['why'] !== '')<span class="block text-gray-600 dark:text-gray-400">{{ $row['why'] }}</span>@endif</li>@endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </x-detail-section>

        <x-detail-section :title="__('Further figures for :year', ['year' => $year])" :hint="$entries === [] ? __('Garages, trips, holiday flat, low rent …') : trans_choice(':count entry|:count entries', count($entries))" wire:key="entries-{{ $year }}">
            <p class="{{ $muted }}">{{ __('Only what belongs to the letting.') }}</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach (TaxEntries::all() as $key => $field)
                    <label class="{{ $label }}" wire:key="entry-{{ $year }}-{{ $key }}">{{ $field['label'] }} ({{ $field['unit'] }})
                        <input type="text" inputmode="decimal" value="{{ PropertyTaxInput::text($entries[$key] ?? null) }}" wire:change="setEntry('{{ $key }}', $event.target.value)" class="{{ $input }}">
                        @if ($field['hint'] !== '')<span class="mt-0.5 block text-xs font-normal text-gray-600 dark:text-gray-400">{{ $field['hint'] }}</span>@endif
                        <x-input-error :messages="$errors->get('entry.'.$key)" />
                    </label>
                @endforeach
            </div>
        </x-detail-section>

        <x-detail-section :title="__('Depreciation of the building')" :hint="BuildingDepreciation::labels()[$realEstate->depreciation_method] ?? ''">
            <form wire:submit="saveDepreciation" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <label class="{{ $label }}">{{ __('Method') }}<select wire:model.live="depreciation.depreciation_method" class="{{ $input }}">@foreach (BuildingDepreciation::labels() as $key => $text)<option value="{{ $key }}">{{ $text }}</option>@endforeach</select></label>
                @if ($depreciation['depreciation_method'] === 'own' && ! $special['report_years'])<label class="{{ $label }}">{!! \App\Support\Unit::label(__('Rate per year (%)')) !!}<span class="e11-unit" data-unit="%"><input type="text" inputmode="decimal" wire:model="depreciation.depreciation_rate" class="{{ $input }}"></span><x-input-error :messages="$errors->get('depreciation.depreciation_rate')" /></label>@endif
                <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Eligible costs for § 7b (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="depreciation.special_depreciation_base" class="{{ $input }}"></span><x-input-error :messages="$errors->get('depreciation.special_depreciation_base')" /></label>
                <div class="space-y-1 text-xs text-gray-600 sm:col-span-2 lg:col-span-3 dark:text-gray-400">
                    <p>{{ __('In equal parts: 2 % per year, 2.5 % for houses from before 1925, 3 % from 2023.') }}</p>
                    <p>{{ __('Degressive: only for new homes begun or bought between 1 October 2023 and 30 September 2029.') }}</p>
                    <p>{{ __('§ 7b: 5 % extra in the first four years for very efficient new rental homes. Enter only the costs that are eligible, the caps per m² are not checked here.') }}</p>
                </div>
                <div class="sm:col-span-2 lg:col-span-3"><x-primary-button>{{ __('Save') }}</x-primary-button></div>
            </form>
        </x-detail-section>

        <x-detail-section :title="__('Inherited, gifted, sold')" :hint="$special['sold_on'] ? __('Sold') : (TaxCase::kindLabels()[$special['kind']] ?? '')" :open="$errors->has('special.*')">
            <form wire:submit="saveSpecial" class="space-y-4">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <label class="{{ $label }}">{{ __('How did you get it?') }}<select wire:model.live="special.kind" class="{{ $input }}">@foreach (TaxCase::kindLabels() as $key => $text)<option value="{{ $key }}">{{ $text }}</option>@endforeach</select></label>
                    @if ($special['kind'] === 'bought')
                        <label class="{{ $label }}">{{ __('Notary contract of the purchase on') }}<input type="date" wire:model="special.contract_on" class="{{ $input }}"><span class="mt-0.5 block text-xs font-normal text-gray-600 dark:text-gray-400">{{ __('The ten years until a sale without tax start here.') }}</span><x-input-error :messages="$errors->get('special.contract_on')" /></label>
                    @else
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Value of the building back then (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="special.predecessor_building" class="{{ $input }}"></span><span class="mt-0.5 block text-xs font-normal text-gray-600 dark:text-gray-400">{{ __('From the tax return of the one before, without the land') }}</span><x-input-error :messages="$errors->get('special.predecessor_building')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Already depreciated (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="special.predecessor_written" class="{{ $input }}"></span><x-input-error :messages="$errors->get('special.predecessor_written')" /></label>
                        <label class="{{ $label }}">{{ __('Bought by the one before on') }}<input type="date" wire:model="special.predecessor_bought_on" class="{{ $input }}"><x-input-error :messages="$errors->get('special.predecessor_bought_on')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Paid back then with land and costs (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="special.predecessor_cost" class="{{ $input }}"></span><span class="mt-0.5 block text-xs font-normal text-gray-600 dark:text-gray-400">{{ __('Only needed for a sale') }}</span><x-input-error :messages="$errors->get('special.predecessor_cost')" /></label>
                        <p class="text-xs text-gray-600 sm:col-span-2 lg:col-span-3 dark:text-gray-400">{{ __('You continue the depreciation where the one before stopped. The purchase date of the property is the day it became yours.') }}</p>
                    @endif
                    @if ($depreciation['depreciation_method'] === 'own')<label class="{{ $label }}">{{ __('Remaining life in the expert’s report (years)') }}<input type="text" inputmode="numeric" wire:model="special.report_years" class="{{ $input }}"><span class="mt-0.5 block text-xs font-normal text-gray-600 dark:text-gray-400">{{ __('Counts exactly, instead of a rounded rate') }}</span><x-input-error :messages="$errors->get('special.report_years')" /></label>@endif
                </div>
                <fieldset>
                    <legend class="font-medium text-gray-900 dark:text-gray-100">{{ __('Sale') }}</legend>
                    <div class="mt-1 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <label class="{{ $label }}">{{ __('Notary contract on') }}<input type="date" wire:model="special.sale_contract_on" class="{{ $input }}"><x-input-error :messages="$errors->get('special.sale_contract_on')" /></label>
                        <label class="{{ $label }}">{{ __('Handed over on') }}<input type="date" wire:model="special.sold_on" class="{{ $input }}"><x-input-error :messages="$errors->get('special.sold_on')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Sale price (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="special.sale_price" class="{{ $input }}"></span><x-input-error :messages="$errors->get('special.sale_price')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Costs of the sale (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="special.sale_costs" class="{{ $input }}"></span><x-input-error :messages="$errors->get('special.sale_costs')" /></label>
                        @if ($realEstate->rentalShare() < 100)<label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 sm:col-span-2 lg:col-span-4 dark:text-gray-300"><input type="checkbox" wire:model="special.own_use" class="size-5 rounded-sm border-gray-300 text-indigo-600"> {{ __('I lived in it myself in the year of the sale and the two years before') }}</label>@endif
                    </div>
                </fieldset>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>
            @if ($sale)
                <div class="mt-4 rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-900/50">
                    <p class="{{ $muted }}">{{ __('Tax on the sale, about') }}</p>
                    <p class="text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($sale['tax']) }}</p>
                    @if ($sale['reason'])<p class="mt-1 text-gray-700 dark:text-gray-300">{{ $sale['reason'] }}</p>@endif
                    <dl class="mt-3 space-y-1.5">
                        @foreach (array_filter([[__('Sale price'), $sale['price']], [__('Costs of the sale'), -$sale['costs']], [__('Paid for it, with closing costs'), -$sale['purchase']], [__('Later work on the building'), -$sale['added']], [__('Depreciation so far, added again'), $sale['written']]], fn ($row) => abs($row[1]) >= 0.005) as [$text, $amount])<div class="flex justify-between gap-4"><dt class="text-gray-600 dark:text-gray-300">{{ $text }}</dt><dd class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($amount) }}</dd></div>@endforeach
                        <div class="flex justify-between gap-4 border-t border-gray-200 pt-1.5 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ $sale['gain'] >= 0 ? __('Gain') : __('Loss') }}</dt><dd class="shrink-0 tabular-nums">{{ $euro($sale['gain']) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="text-gray-600 dark:text-gray-300">{{ __('Left after debt :debt and tax', ['debt' => $euro($sale['debt'])]) }}</dt><dd class="shrink-0 font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($sale['left']) }}</dd></div>
                    </dl>
                    @if ($sale['taxable'] != 0)<p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('Belongs in Anlage SO of :year.', ['year' => $sale['year']]) }}</p>@endif
                </div>
            @endif
        </x-detail-section>

        @if ($forecast !== [])
            <x-detail-section :title="__('The next ten years')" :hint="__('Result and tax effect as things stand today')">
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('The next ten years') }}">
                    <table class="w-full text-sm tabular-nums">
                        <thead><tr class="text-end text-xs text-gray-600 dark:text-gray-400"><th class="py-2 text-start font-medium">{{ __('Year') }}</th><th class="font-medium">{{ __('Income') }}</th><th class="hidden font-medium sm:table-cell">{{ __('Depreciation') }}</th><th class="hidden font-medium sm:table-cell">{{ __('Interest') }}</th><th class="hidden font-medium sm:table-cell">{{ __('Costs') }}</th><th class="font-medium">{{ __('Result') }}</th><th class="font-medium">{{ __('Tax') }}</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 text-gray-900 dark:divide-gray-700 dark:text-gray-100">
                            @foreach ($forecast as $row)
                                <tr class="text-end"><th scope="row" class="py-2 text-start font-medium">{{ $row['year'] }}</th><td>{{ $euro($row['rent']) }}</td><td class="hidden sm:table-cell">{{ $euro($row['depreciation']) }}</td><td class="hidden sm:table-cell">{{ $euro($row['interest']) }}</td><td class="hidden sm:table-cell">{{ $euro($row['other']) }}</td><td>{{ $euro($row['result']) }}</td><td @class(['font-semibold', 'text-green-700 dark:text-green-400' => $row['effect'] >= 0, 'text-red-700 dark:text-red-400' => $row['effect'] < 0])>{{ ($row['effect'] > 0 ? '+' : '').$euro($row['effect']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('With today’s rents, costs and tax rate. Plus means less tax.') }}</p>
            </x-detail-section>
        @endif
    @endif

    @if ($tax['owner'])
        <section class="{{ $card }} p-5" aria-labelledby="owner-tax-heading">
            <h3 id="owner-tax-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Living in it (tax reductions)') }}</h3>
            <dl class="mt-3 space-y-1.5 text-sm text-gray-900 dark:text-gray-100">
                @foreach ([__('Labour costs of craftsmen paid') => $tax['owner']['labor'], __('§ 35a: 20 %, max. 1,200 €') => $tax['owner']['craftsman'], __('§ 35c energy renovation (7/7/6 %)') => $tax['owner']['energy']] as $text => $amount)
                    <div class="flex justify-between gap-4"><dt class="text-gray-600 dark:text-gray-300">{{ $text }}</dt><dd class="shrink-0 whitespace-nowrap tabular-nums">{{ $euro($amount, 2) }}</dd></div>
                @endforeach
            </dl>
            <p class="mt-3 text-lg font-semibold text-green-700 dark:text-green-400">{{ __('Tax reduction about :amount', ['amount' => $euro($tax['owner']['effect'])]) }}</p>
            <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('Reduces the income tax directly. Not for new buildings and not for measures that received a subsidy; § 35a and § 35c cannot be combined for the same measure.') }}</p>
        </section>
    @endif

    <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('Simplified estimate based on your entries (payment dates, labour costs, budget lines) – not tax advice. Your tax adviser or the tax office decides.') }}</p>
</div>
