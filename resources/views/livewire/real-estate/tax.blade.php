<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateTaxYear;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUnitUse;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateTaxPage;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\InvoiceKinds;
use App\Support\RealEstate\TaxProfile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The tax of a property: Anlage V line by line, invoices with their treatment, assets and the 15 %
 * limit, and the special cases (inheritance, new building, monument, own use, sale).
 */
new class extends Component
{
    use InteractsWithHousehold;

    public const SECTIONS = ['form', 'invoices', 'cases'];

    private const RATES = ['depreciation_rate'];

    private const AMOUNTS = ['previous_base', 'special_area', 'monument_amount', 'inventory_amount', 'sale_price', 'sale_costs'];

    #[Locked]
    public int $realEstateId;

    #[Locked]
    public int $year;

    #[Url(as: 'section', except: 'form')]
    public string $section = 'form';

    /** @var array<string, string> */
    public array $entries = [];

    /** @var array<string, string|bool> */
    public array $profile = [];

    /** @var array<int, array{kind: string, months: string, let_days: string, own_days: string, income: string}> */
    public array $uses = [];

    #[Locked]
    public ?int $invoiceId = null;

    public string $kind = '';

    /** @var array{tax_treatment: string, work_done_on: string, spread_years: string, useful_life: string, unit_id: string} */
    public array $invoice = ['tax_treatment' => 'auto', 'work_done_on' => '', 'spread_years' => '', 'useful_life' => '', 'unit_id' => ''];

    public function mount(int $realEstateId, int $year): void
    {
        $this->resolveHousehold();
        $this->section = in_array($this->section, self::SECTIONS, true) ? $this->section : 'form';
        $this->fill(['realEstateId' => $this->realEstate($realEstateId)->id, 'year' => $year]);
        $this->fillForms();
    }

    private function fillForms(): void
    {
        $realEstate = $this->realEstate();
        $row = $realEstate->taxYears()->where('year', $this->year)->first();

        foreach (array_keys(RealEstateTaxYear::entryLabels()) as $key) {
            $this->entries[$key] = self::text($row?->entry($key) ?: null);
        }

        foreach (TaxProfile::toArray($realEstate) as $key => $value) {
            $this->profile[$key] = is_bool($value) ? $value : (is_float($value) ? self::text($value, in_array($key, self::RATES, true) ? 3 : 2) : (string) $value);
        }

        foreach ($realEstate->units()->with('uses')->get() as $unit) {
            $use = $unit->useIn($this->year);
            $this->uses[$unit->id] = ['kind' => (string) $use?->kind, 'months' => (string) $use?->months, 'let_days' => (string) $use?->let_days, 'own_days' => (string) $use?->own_days, 'income' => self::text($use?->income)];
        }
    }

    public function updatedSection(): void
    {
        $this->section = in_array($this->section, self::SECTIONS, true) ? $this->section : 'form';
        $this->reset('invoiceId', 'kind');
        $this->resetValidation();
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private static function text(?float $value, int $decimals = 2): string
    {
        return $value === null ? '' : AmountInput::format($value, $decimals);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $amounts
     * @param  list<string>  $rates
     * @return array<string, mixed>
     */
    private static function numbers(array $data, array $amounts, array $rates = []): array
    {
        foreach ([...$amounts, ...$rates] as $field) {
            $data[$field] = AmountInput::normalise((string) ($data[$field] ?? ''), in_array($field, $amounts, true));
        }

        return array_map(fn (mixed $value) => $value === '' ? null : $value, $data);
    }

    // ── Year ─────────────────────────────────────────────────────────────

    public function saveEntries(): void
    {
        $this->resetValidation();
        $data = Validator::validate(['entries' => self::numbers($this->entries, array_keys(RealEstateTaxYear::entryLabels()))], EstateTaxYear::entryRules('entries.'), attributes: collect(RealEstateTaxYear::entryLabels())->mapWithKeys(fn ($label, $key) => ['entries.'.$key => $label])->all());
        EstateTaxYear::saveEntries($this->realEstate(), $this->year, $data['entries']);
        $this->fillForms();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function closeYear(): void
    {
        abort_if($this->year > (int) today()->year, 422);
        EstateTaxYear::close($this->realEstate(), $this->year);
        $this->dispatch('toast', message: __('Year :year is closed. Later changes are shown here.', ['year' => $this->year]));
    }

    public function reopenYear(): void
    {
        EstateTaxYear::reopen($this->realEstate(), $this->year);
    }

    // ── Invoices ─────────────────────────────────────────────────────────

    private function findInvoice(?int $id): RealEstateInvoice
    {
        return RealEstateInvoice::where('real_estate_id', $this->realEstateId)->findOrFail($id);
    }

    public function editInvoice(int $id): void
    {
        $this->resetValidation();
        $this->kind = '';

        if ($this->invoiceId === $id) {
            $this->invoiceId = null;

            return;
        }

        $this->realEstate();
        $row = $this->findInvoice($id);
        $this->invoiceId = $row->id;
        $this->invoice = [
            'tax_treatment' => $row->tax_treatment, 'work_done_on' => (string) $row->work_done_on?->toDateString(),
            'spread_years' => (string) $row->spread_years, 'useful_life' => (string) $row->useful_life, 'unit_id' => (string) $row->unit_id,
        ];
    }

    public function updatedKind(): void
    {
        if ($this->kind !== '') {
            $suggestion = InvoiceKinds::suggest($this->kind, $this->findInvoice($this->invoiceId)->amount);
            $this->invoice['tax_treatment'] = $suggestion['treatment'];
            $this->invoice['useful_life'] = (string) $suggestion['life'];
        }
    }

    public function saveInvoice(): void
    {
        $realEstate = $this->realEstate();
        $data = $this->validate(EstateTaxPage::invoiceRules($realEstate, 'invoice.'), attributes: ['invoice.useful_life' => __('Useful life (years)'), 'invoice.work_done_on' => __('Work done on')]);
        EstateTaxPage::saveInvoice($this->findInvoice($this->invoiceId), $data['invoice']);
        $this->reset('invoiceId', 'kind');
        $this->dispatch('toast', message: __('Saved.'));
    }

    // ── Special cases ────────────────────────────────────────────────────

    public function saveProfile(): void
    {
        $this->resetValidation();
        $data = Validator::validate(['profile' => self::numbers($this->profile, self::AMOUNTS, self::RATES)], TaxProfile::rules('profile.'), attributes: TaxProfile::attributeNames('profile.'));
        TaxProfile::save($this->realEstate(), $data['profile']);
        $this->fillForms();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function saveUse(int $unitId): void
    {
        $this->resetValidation();
        $unit = RealEstateUnit::where('real_estate_id', $this->realEstate()->id)->findOrFail($unitId);
        $data = Validator::validate(['uses' => [$unitId => self::numbers($this->uses[$unitId] ?? [], ['income'])]], EstateTaxPage::useRules('uses.'.$unitId.'.'));
        EstateTaxPage::saveUse($unit, $this->year, $data['uses'][$unitId]);
        $this->fillForms();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();

        return [
            'realEstate' => $realEstate,
            'page' => EstateTaxPage::for($realEstate, $this->year),
            'treatments' => RealEstateInvoice::taxTreatmentLabels(),
            'kinds' => InvoiceKinds::all(),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $day = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d.m.Y') : '';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $strong = 'text-gray-900 dark:text-gray-100';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
    $rental = $page['rental'];
    $fifteen = $page['fifteen'];
    $lines = collect($page['lines']);
    $isClosed = $page['closed_on'] !== null;
    $sections = $rental ? ['form' => ['🏛', __('Anlage V')], 'invoices' => ['🧾', __('Invoices & assets')], 'cases' => ['✨', __('Special cases')]] : ['form' => ['🏛', __('Overview')], 'cases' => ['✨', __('Special cases')]];
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-center gap-3">
        <select wire:change="$parent.$set('taxYear', parseInt($event.target.value))" aria-label="{{ __('Tax year') }}" class="min-h-11 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
            @foreach (collect($page['years'])->push($year)->unique()->sort() as $option)<option value="{{ $option }}" @selected($option === $year)>{{ $option }}</option>@endforeach
        </select>
        <a href="{{ route('real-estate.taxes', ['year' => $year]) }}" wire:navigate class="{{ $textLink }}">{{ __('All properties') }}</a>
        @if ($rental)
            <a href="{{ route('real-estate.tax-pdf', [$realEstate, $year]) }}" target="_blank" class="{{ $textLink }} ms-auto">📄 {{ __('Fill-in help (PDF)') }}</a>
        @endif
    </div>

    <x-section-nav tab-property="section" :label="__('Tax')" :active="$section" :groups="['' => $sections]" />

    @if ($section === 'form')
        @if ($rental)
            <section class="{{ $card }} p-5">
                <p class="{{ $muted }}">{{ $rental['result'] < 0 ? __('Loss from letting :year', ['year' => $year]) : __('Income from letting :year', ['year' => $year]) }}</p>
                <p class="mt-1 text-3xl font-semibold tabular-nums {{ $strong }}">{{ $euro($rental['result']) }}</p>
                <p @class(['mt-1 text-sm font-medium', 'text-green-700 dark:text-green-400' => $rental['effect'] >= 0, 'text-gray-700 dark:text-gray-300' => $rental['effect'] < 0])>
                    {{ $rental['effect'] >= 0 ? __('Tax saving about :amount', ['amount' => $euro($rental['effect'])]) : __('Additional tax about :amount', ['amount' => $euro(-$rental['effect'])]) }} · {{ __('personal tax rate :rate %', ['rate' => number_format($page['tax_rate'], 0)]) }}
                </p>
                @if ($page['forecast'] && ($page['forecast']['rent_open'] > 0 || $page['forecast']['invoices_open'] > 0))
                    <p class="mt-3 rounded-xl bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:bg-gray-900/40 dark:text-gray-300">
                        <span class="font-medium {{ $strong }}">{{ __('Expected by 31 December: :amount', ['amount' => $euro($page['forecast']['result'])]) }}</span><br>
                        {{ __('With :rent rent still to come and :invoices of open invoices.', ['rent' => $euro($page['forecast']['rent_open']), 'invoices' => $euro($page['forecast']['invoices_open'])]) }}
                    </p>
                @endif
                @if ($page['owners'] !== [])
                    <p class="mt-3 {{ $muted }}">{{ collect($page['owners'])->map(fn ($owner) => $owner['name'].' ('.number_format($owner['share'], 0).' %): '.$euro($owner['result']))->implode(' · ') }}</p>
                @endif
            </section>
        @endif

        @foreach ($page['warnings'] as $warning)
            <p class="rounded-xl bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="status">⚠ {{ $warning }}</p>
        @endforeach

        @if ($page['changes'] !== [])
            <section class="{{ $card }} p-5" aria-labelledby="tax-changes">
                <h3 id="tax-changes" class="font-semibold {{ $strong }}">{{ __('Changed since you handed it in') }}</h3>
                <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                    @foreach ($page['changes'] as $change)
                        <li class="flex justify-between gap-3 py-2"><span class="text-gray-700 dark:text-gray-300">{{ $change['label'] }}</span><span class="shrink-0 tabular-nums {{ $strong }}">{{ $euro($change['before'], 2) }} → {{ $euro($change['now'], 2) }}</span></li>
                    @endforeach
                </ul>
                <p class="mt-2 {{ $muted }}">{{ __('If the tax office does not know this yet, correct the return or object to the assessment in time.') }}</p>
            </section>
        @endif

        @if ($rental)
            <section class="{{ $card }} p-5" aria-label="{{ __('Anlage V') }}">
                @foreach (['income' => [__('Total income'), $rental['rent'] + $rental['other_income']], 'costs' => [__('Deductible costs'), $rental['expenses']], 'reduction' => [__('Cheap letting'), null], 'info' => [__('Grants'), null]] as $group => [$title, $sum])
                    @if ($lines->where('group', $group)->isNotEmpty())
                        <h3 @class(['font-semibold '.$strong, 'mt-6' => ! $loop->first])>{{ $title }}</h3>
                        <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($lines->where('group', $group) as $line)
                                <li class="flex items-start gap-3 py-2.5 text-sm">
                                    <span class="w-10 shrink-0 text-gray-500 tabular-nums dark:text-gray-400" title="{{ __('Line of the form :year', ['year' => \App\Support\RealEstate\AnlageV::FORM_YEAR]) }}">{{ $line['line'] }}</span>
                                    <span class="min-w-0 flex-1"><span class="block text-gray-900 dark:text-gray-100">{{ $line['label'] }}</span>@if ($line['hint'])<span class="block {{ $muted }}">{{ $line['hint'] }}</span>@endif</span>
                                    <span class="shrink-0 tabular-nums {{ $strong }}">{{ $euro($line['value'], 2) }}</span>
                                </li>
                            @endforeach
                            @if ($sum !== null)
                                <li class="flex justify-between gap-3 py-2.5 text-sm font-semibold {{ $strong }}"><span>{{ __('Total') }}</span><span class="tabular-nums">{{ $euro($sum, 2) }}</span></li>
                            @endif
                        </ul>
                    @endif
                @endforeach
                <p class="mt-3 {{ $muted }}">{{ __('The numbers in front are the lines of Anlage V :year.', ['year' => \App\Support\RealEstate\AnlageV::FORM_YEAR]) }}</p>
            </section>
        @endif

        @if ($page['owner'])
            <section class="{{ $card }} p-5" aria-labelledby="owner-tax-heading">
                <h3 id="owner-tax-heading" class="font-semibold {{ $strong }}">{{ __('Living in it (tax reductions)') }}</h3>
                <dl class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                    @foreach ([[__('Labour costs of craftsmen paid'), 'labor'], [__('§ 35a: 20 %, max. 1,200 €'), 'craftsman'], [__('§ 35c energy renovation (7/7/6 %)'), 'energy']] as [$label, $key])
                        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($page['owner'][$key], 2) }}</dd></div>
                    @endforeach
                </dl>
                <p class="mt-3 text-lg font-semibold text-green-700 dark:text-green-400">{{ __('Tax reduction about :amount', ['amount' => $euro($page['owner']['effect'])]) }}</p>
                <p class="mt-1 {{ $muted }}">{{ __('Reduces the income tax directly. Not for new buildings and not for measures that received a subsidy; § 35a and § 35c cannot be combined for the same measure.') }}</p>
            </section>
        @endif

        @if ($page['sale'])
            @php $sale = $page['sale']; @endphp
            <section class="{{ $card }} p-5" aria-labelledby="sale-heading">
                <h3 id="sale-heading" class="font-semibold {{ $strong }}">{{ __('Sale on :date', ['date' => $day($sale['sold_on'])]) }}</h3>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $strong }}">{{ $euro($sale['gain']) }} <span class="text-base font-normal {{ $muted }}">{{ $sale['gain'] < 0 ? __('loss') : __('gain') }}</span></p>
                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                    @if ($sale['tax_free']) ✓ {{ __('Tax-free.') }} {{ $sale['reason'] }}
                    @elseif ($sale['gain'] > 0) {{ __('Taxable in Anlage SO, about :amount of tax. It would have been tax-free from :date.', ['amount' => $euro(-$sale['effect']), 'date' => $day($sale['tax_free_from'])]) }}
                    @else {{ __('The loss counts against gains of other private sales (Anlage SO).') }} @endif
                </p>
                <dl class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                    @foreach ([[__('Sale price'), $sale['price']], [__('Costs of the sale'), -$sale['costs']], [__('Purchase with closing costs'), -$sale['purchase']], [__('Later building costs'), -$sale['additions']], [__('Depreciation deducted'), $sale['depreciation']]] as [$label, $value])
                        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($value, 2) }}</dd></div>
                    @endforeach
                </dl>
            </section>
        @endif

        @if ($rental)
            <details class="{{ $card }} group" @if ($errors->any()) open @endif>
                <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 px-5 py-3">
                    <span><span class="block font-semibold {{ $strong }}">{{ __('Further figures') }}</span><span class="block {{ $muted }}">{{ __('Trips, settlement of utilities, grants – what the app cannot know') }}</span></span>
                    <x-icon name="chevron-down" class="size-5 text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
                </summary>
                <form wire:submit="saveEntries" class="space-y-4 border-t border-gray-100 p-5 dark:border-gray-700">
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach (\App\Models\RealEstateTaxYear::entryLabels() as $key => $label)
                            <div>
                                <x-input-label for="entry-{{ $key }}" :value="$label.($key === 'travel_km' ? '' : ' (€)')" />
                                <input id="entry-{{ $key }}" inputmode="decimal" wire:model="entries.{{ $key }}" class="{{ $input }}">
                                <x-input-error :messages="$errors->get('entries.'.$key)" class="mt-1" />
                            </div>
                        @endforeach
                    </div>
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                </form>
            </details>

            <section class="{{ $card }} flex flex-wrap items-center justify-between gap-3 p-5">
                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold {{ $strong }}">{{ $isClosed ? __('Closed on :date', ['date' => $day($page['closed_on'])]) : __('Handed in the tax return?') }}</h3>
                    <p class="{{ $muted }}">{{ $isClosed ? ($page['changes'] === [] ? __('Nothing has changed since then.') : __('Some figures have changed since then.')) : __('Close the year. If a figure changes afterwards, you see it here.') }}</p>
                </div>
                @if ($isClosed)
                    <x-secondary-button type="button" wire:click="closeYear" wire:confirm="{{ __('Take over today’s figures as handed in? The earlier ones are lost.') }}" class="min-h-11">{{ __('Close again') }}</x-secondary-button>
                    <button type="button" wire:click="reopenYear" class="{{ $textLink }}">{{ __('Reopen') }}</button>
                @elseif ($year <= today()->year)
                    <x-primary-button type="button" wire:click="closeYear" class="min-h-11">{{ __('Close :year', ['year' => $year]) }}</x-primary-button>
                @endif
            </section>
        @endif
    @endif

    {{-- ── Invoices and assets ───────────────────────────────────── --}}
    @if ($section === 'invoices')
        @if ($fifteen)
            @php $percent = $fifteen['limit'] > 0 ? min(100, round($fifteen['used'] / $fifteen['limit'] * 100)) : 0; @endphp
            <section class="{{ $card }} p-5" aria-labelledby="fifteen-heading">
                <h3 id="fifteen-heading" class="font-semibold {{ $strong }}">{{ __('15 % limit after the purchase') }}</h3>
                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                    @if ($fifteen['exceeded']) {{ __('Exceeded: the renovation until :date is depreciated with the building.', ['date' => $day($fifteen['until'])]) }}
                    @elseif ($fifteen['open']) {{ __(':amount net left until :date', ['amount' => $euro($fifteen['left']), 'date' => $day($fifteen['until'])]) }}
                    @else {{ __('Kept – the three years ended on :date.', ['date' => $day($fifteen['until'])]) }} @endif
                </p>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100" aria-labelledby="fifteen-heading"><div @class(['h-full rounded-full', 'bg-red-500' => $fifteen['exceeded'], 'bg-amber-500' => ! $fifteen['exceeded'] && $percent >= 80, 'bg-emerald-500' => ! $fifteen['exceeded'] && $percent < 80]) style="width: {{ $percent }}%"></div></div>
                <p class="mt-2 {{ $muted }}">{{ __(':used of :limit net. The day of the work counts, not the date of the invoice.', ['used' => $euro($fifteen['used']), 'limit' => $euro($fifteen['limit'])]) }}</p>
            </section>
        @endif

        <section class="{{ $card }} p-5" aria-labelledby="depreciation-heading">
            <h3 id="depreciation-heading" class="font-semibold {{ $strong }}">{{ __('Depreciation :year', ['year' => $year]) }}</h3>
            <ul class="mt-1 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                @foreach ($lines->whereIn('key', ['afa', 'special', 'monument']) as $line)
                    <li class="flex items-start justify-between gap-3 py-2.5"><span><span class="block {{ $strong }}">{{ $line['label'] }}</span><span class="block {{ $muted }}">{{ $line['hint'] }}</span></span><span class="shrink-0 tabular-nums {{ $strong }}">{{ $euro($line['value'], 2) }}</span></li>
                @endforeach
                @foreach ($page['assets'] as $asset)
                    <li class="flex items-start justify-between gap-3 py-2.5"><span><span class="block {{ $strong }}">{{ $asset['label'] }}</span><span class="block {{ $muted }}">{{ __(':cost over :years years, :left left', ['cost' => $euro($asset['cost']), 'years' => $asset['life'], 'left' => $euro($asset['left'])]) }}</span></span><span class="shrink-0 tabular-nums {{ $strong }}">{{ $euro($asset['amount'], 2) }}</span></li>
                @endforeach
            </ul>
            @if ($page['depreciation'])<p class="mt-2 {{ $muted }}">{{ __('Value of the building left to depreciate: :amount', ['amount' => $euro($page['depreciation']['left'])]) }}</p>@endif
        </section>

        <section class="{{ $card }}" aria-labelledby="tax-invoices-heading">
            <h3 id="tax-invoices-heading" class="px-5 pt-5 font-semibold {{ $strong }}">{{ __('How the invoices count') }}</h3>
            @if ($page['invoices'] === [])
                <p class="px-5 pb-5 pt-1 {{ $muted }}">{{ __('No invoices yet. Add them under “Invoices” – here you decide how each one counts for the tax.') }}</p>
            @else
                <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($page['invoices'] as $row)
                        <li wire:key="tax-invoice-{{ $row['id'] }}">
                            <button type="button" wire:click="editInvoice({{ $row['id'] }})" aria-expanded="{{ $invoiceId === $row['id'] ? 'true' : 'false' }}" class="flex w-full items-start justify-between gap-3 px-5 py-3 text-start hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                <span class="min-w-0"><span class="block font-medium {{ $strong }}">{{ $row['vendor'] }}</span><span class="block {{ $muted }}">{{ $row['treatment_label'] }}{{ $row['spread_years'] ? ' · '.__('over :count years', ['count' => $row['spread_years']]) : '' }}</span></span>
                                <span class="shrink-0 text-end"><span class="block tabular-nums {{ $strong }}">{{ $euro($row['amount'], 2) }}</span><span class="block {{ $muted }}">{{ $row['paid_on'] ? $day($row['paid_on']) : __('not paid yet') }}</span></span>
                            </button>
                            @if ($invoiceId === $row['id'])
                                <form wire:submit="saveInvoice" class="space-y-3 bg-gray-50 px-5 py-4 dark:bg-gray-900/40">
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <div>
                                            <x-input-label for="tax-kind" :value="__('What is it?')" />
                                            <select id="tax-kind" wire:model.live="kind" class="{{ $input }}"><option value="">{{ __('Choose for a suggestion') }}</option>@foreach ($kinds as $key => $option)<option value="{{ $key }}">{{ $option['label'] }}</option>@endforeach</select>
                                        </div>
                                        <div>
                                            <x-input-label for="tax-treatment" :value="__('Tax treatment')" />
                                            <select id="tax-treatment" wire:model.live="invoice.tax_treatment" class="{{ $input }}">@foreach ($treatments as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                                        </div>
                                        @if ($invoice['tax_treatment'] === 'asset')
                                            <div>
                                                <x-input-label for="tax-life" :value="__('Useful life (years)')" />
                                                <input id="tax-life" type="number" min="1" max="50" wire:model="invoice.useful_life" placeholder="10" class="{{ $input }}">
                                                <x-input-error :messages="$errors->get('invoice.useful_life')" class="mt-1" />
                                            </div>
                                        @elseif (in_array($invoice['tax_treatment'], ['auto', 'maintenance', 'craftsman', 'energy'], true))
                                            <div>
                                                <x-input-label for="tax-spread" :value="__('Deduct over')" />
                                                <select id="tax-spread" wire:model="invoice.spread_years" class="{{ $input }}"><option value="">{{ __('at once') }}</option>@foreach ([2, 3, 4, 5] as $years)<option value="{{ $years }}">{{ trans_choice(':count year|:count years', $years) }}</option>@endforeach</select>
                                            </div>
                                        @endif
                                        <div>
                                            <x-input-label for="tax-work" :value="__('Work done on')" />
                                            <input id="tax-work" type="date" wire:model="invoice.work_done_on" class="{{ $input }}">
                                            <x-input-error :messages="$errors->get('invoice.work_done_on')" class="mt-1" />
                                        </div>
                                        @if ($page['units'] !== [])
                                            <div>
                                                <x-input-label for="tax-unit" :value="__('Flat')" />
                                                <select id="tax-unit" wire:model="invoice.unit_id" class="{{ $input }}"><option value="">{{ __('Whole property') }}</option>@foreach ($page['units'] as $unit)<option value="{{ $unit['id'] }}">{{ $unit['name'] }}</option>@endforeach</select>
                                            </div>
                                        @endif
                                    </div>
                                    @if ($kind !== '')<p class="{{ $muted }}">{{ $kinds[$kind]['hint'] ?? '' }}</p>@endif
                                    <div class="flex flex-wrap gap-2"><x-primary-button>{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="editInvoice({{ $row['id'] }})">{{ __('Cancel') }}</x-secondary-button></div>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    {{-- ── Special cases ─────────────────────────────────────────── --}}
    @if ($section === 'cases')
        @php
            $field = fn (string $key, string $label, string $type = 'decimal') => compact('key', 'label', 'type');
            $names = \App\Support\RealEstate\TaxProfile::attributeNames();
            $groups = [
                ['🔑', __('Purchase'), __('Notary contract, own rate, furniture in the price'), [$field('contract_on', $names['contract_on'], 'date'), $field('depreciation_rate', $names['depreciation_rate']), $field('inventory_amount', $names['inventory_amount'].' (€)'), $field('inventory_life', $names['inventory_life'], 'number'), $field('reference', $names['reference'], 'text')], ['contract_on', 'depreciation_rate', 'inventory_amount', 'reference']],
                ['🎁', __('Inheritance or gift'), __('The figures of the previous owner go on'), [], ['previous_base', 'previous_bought_on']],
                ['🏗', __('New building'), __('Declining depreciation of 5 % and special depreciation § 7b'), [], ['degressive', 'special_7b', 'completed_on']],
                ['🏛', __('Monument or redevelopment area'), __('9 % for eight years, then 7 % for four'), [], ['monument']],
                ['🤝', __('Sale'), __('Gain, ten-year period and Anlage SO'), [$field('sale_contract_on', $names['sale_contract_on'], 'date'), $field('sold_on', $names['sold_on'], 'date'), $field('sale_price', $names['sale_price'].' (€)'), $field('sale_costs', $names['sale_costs'].' (€)')], ['sold_on', 'sale_contract_on']],
            ];
        @endphp

        @if ($page['units'] !== [])
            <section class="{{ $card }} p-5" aria-labelledby="uses-heading">
                <h3 id="uses-heading" class="font-semibold {{ $strong }}">{{ __('Use of the flats in :year', ['year' => $year]) }}</h3>
                <p class="{{ $muted }}">{{ __('Only for flats that were not simply let. Their costs and repairs are then left out.') }}</p>
                <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($page['units'] as $unit)
                        <li wire:key="use-{{ $unit['id'] }}">
                            <form wire:submit="saveUse({{ $unit['id'] }})" class="flex flex-wrap items-end gap-3 py-3">
                                <div class="min-w-48 flex-1">
                                    <x-input-label for="use-{{ $unit['id'] }}" :value="$unit['name'].' · '.__(':share % let', ['share' => $unit['let_percent']])" />
                                    <select id="use-{{ $unit['id'] }}" wire:model.live="uses.{{ $unit['id'] }}.kind" class="{{ $input }}"><option value="">{{ __('Let') }}</option>@foreach (\App\Models\RealEstateUnitUse::kindLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                                </div>
                                @php $useKind = $uses[$unit['id']]['kind'] ?? ''; @endphp
                                @foreach (match (true) { $useKind === '' => [], $useKind === 'holiday' => [['let_days', __('Days let')], ['own_days', __('Days used yourself')], ['income', __('Income (€)')]], default => [['months', __('Months (empty: all year)')]] } as [$key, $label])
                                    <div class="w-36">
                                        <x-input-label for="use-{{ $unit['id'] }}-{{ $key }}" :value="$label" />
                                        <input id="use-{{ $unit['id'] }}-{{ $key }}" inputmode="{{ $key === 'income' ? 'decimal' : 'numeric' }}" wire:model="uses.{{ $unit['id'] }}.{{ $key }}" class="{{ $input }}">
                                        <x-input-error :messages="$errors->get('uses.'.$unit['id'].'.'.$key)" class="mt-1" />
                                    </div>
                                @endforeach
                                @if ($useKind !== '' || $unit['use'])<x-secondary-button type="submit" class="min-h-10">{{ __('Save') }}</x-secondary-button>@endif
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <form wire:submit="saveProfile" class="space-y-3">
            @foreach ($groups as [$icon, $title, $text, $fields, $watch])
                @php $isUsed = collect($watch)->contains(fn ($key) => ($profile[$key] ?? '') !== '' && ($profile[$key] ?? false) !== false); @endphp
                <details class="{{ $card }} group" wire:key="case-{{ $loop->index }}" @if ($isUsed || collect($watch)->contains(fn ($key) => $errors->has('profile.'.$key))) open @endif>
                    <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 px-5 py-3">
                        <span aria-hidden="true">{{ $icon }}</span>
                        <span class="min-w-0 flex-1"><span class="block font-semibold {{ $strong }}">{{ $title }}</span><span class="block {{ $muted }}">{{ $text }}</span></span>
                        <x-icon name="chevron-down" class="size-5 text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
                    </summary>
                    <div class="grid gap-3 border-t border-gray-100 p-5 sm:grid-cols-2 dark:border-gray-700">
                        @if ($loop->index === 1)
                            <div>
                                <x-input-label for="profile-acquired_by" :value="__('How did you get the property?')" />
                                <select id="profile-acquired_by" wire:model.live="profile.acquired_by" class="{{ $input }}">@foreach (\App\Support\RealEstate\EstateTaxPage::acquisitionLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                            </div>
                            @if (($profile['acquired_by'] ?? 'purchase') !== 'purchase')
                                @php $fields = [$field('previous_bought_on', $names['previous_bought_on'], 'date'), $field('previous_base', $names['previous_base'].' (€)')]; @endphp
                            @endif
                        @elseif ($loop->index === 2)
                            @php $fields = [$field('completed_on', $names['completed_on'], 'date')]; @endphp
                            <div class="space-y-2 self-center text-sm text-gray-700 dark:text-gray-300">
                                <label class="flex min-h-9 items-center gap-2"><input type="checkbox" wire:model="profile.degressive" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Declining depreciation (5 % of the value left)') }}</label>
                                <label class="flex min-h-9 items-center gap-2"><input type="checkbox" wire:model.live="profile.special_7b" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Special depreciation § 7b (5 % for four years)') }}</label>
                            </div>
                            @if ($profile['special_7b'] ?? false)
                                @php $fields[] = $field('special_area', $names['special_area'].' (m²)'); @endphp
                            @endif
                        @elseif ($loop->index === 3)
                            <div>
                                <x-input-label for="profile-monument" :value="__('Kind of protection')" />
                                <select id="profile-monument" wire:model.live="profile.monument" class="{{ $input }}"><option value="">{{ __('None') }}</option>@foreach (\App\Support\RealEstate\EstateTaxPage::monumentLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                            </div>
                            @if (($profile['monument'] ?? '') !== '')
                                @php $fields = [$field('monument_year', $names['monument_year'], 'number'), $field('monument_amount', $names['monument_amount'].' (€)')]; @endphp
                            @endif
                        @endif
                        @foreach ($fields as $row)
                            <div>
                                <x-input-label for="profile-{{ $row['key'] }}" :value="$row['label']" />
                                <input id="profile-{{ $row['key'] }}" @if ($row['type'] === 'date') type="date" @elseif ($row['type'] === 'number') inputmode="numeric" @elseif ($row['type'] === 'decimal') inputmode="decimal" @endif wire:model="profile.{{ $row['key'] }}" class="{{ $input }}">
                                <x-input-error :messages="$errors->get('profile.'.$row['key'])" class="mt-1" />
                            </div>
                        @endforeach
                        @if ($loop->index === 1)
                            <p class="{{ $muted }} sm:col-span-2">{{ __('You find the figures in the tax return of the previous owner. If they bought less than three years ago, the 15 % limit goes on for you.') }}</p>
                        @elseif ($loop->index === 2)
                            <p class="{{ $muted }} sm:col-span-2">{{ __('Declining for building starts or purchases from October 2023 to September 2029. § 7b needs an Efficiency House 40 with the QNG seal, at most 5,200 € per m² and ten years of letting.') }}</p>
                        @elseif ($loop->index === 3)
                            <p class="{{ $muted }} sm:col-span-2">{{ __('The amount of the certificate without grants. The work must be agreed with the authority beforehand.') }}</p>
                        @elseif ($loop->index === 4)
                            <p class="{{ $muted }} sm:col-span-2">{{ __('The days of both notary contracts decide about the ten years. Depreciation runs until the month of the handover. Enter the price without furniture sold with it.') }}</p>
                        @endif
                    </div>
                </details>
            @endforeach
            <x-primary-button>{{ __('Save special cases') }}</x-primary-button>
        </form>
    @endif

    <p class="{{ $muted }}">{{ __('Simplified estimate based on your entries (payment dates, labour costs, budget lines) – not tax advice. Your tax adviser or the tax office decides.') }}</p>
</div>
