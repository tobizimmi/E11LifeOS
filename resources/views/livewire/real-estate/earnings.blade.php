<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\Editing\OverwriteGuard;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EarningsValue;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * What the property is worth going by its rent, with every step of the calculation.
 */
new class extends Component
{
    use InteractsWithHousehold;

    private const NUMBERS = ['market_rent', 'area', 'land_price', 'plot', 'interest', 'construction_year', 'remaining'];

    #[Locked]
    public int $realEstateId;

    /**
     * @var array<string, mixed>
     */
    public array $form = [];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
        $this->form = EarningsValue::inputs($this->estate());
        OverwriteGuard::opened($this->getId(), $this->estate());

        foreach (self::NUMBERS as $key) {
            $this->form[$key] = $this->form[$key] === null ? '' : AmountInput::format((float) $this->form[$key]);
        }
    }

    private function estate(): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->realEstateId);
    }

    /**
     * The entries as numbers.
     *
     * @return array<string, mixed>
     */
    private function numbers(): array
    {
        $form = $this->form;

        foreach (self::NUMBERS as $key) {
            $form[$key] = trim((string) $form[$key]) === '' ? null : AmountInput::normalise((string) $form[$key]);
        }

        return $form;
    }

    public function save(): void
    {
        $typed = $this->form;
        $this->form = $this->numbers();

        try {
            $data = $this->validate(EarningsValue::rules('form.'), attributes: ['form.market_rent' => __('Usual rent per m²'), 'form.area' => __('Living area'), 'form.land_price' => __('Standard land value per m²'), 'form.plot' => __('Plot size'), 'form.interest' => __('Property interest rate'), 'form.construction_year' => __('Year of construction'), 'form.remaining' => __('Remaining life')])['form'];
        } finally {
            $this->form = $typed;
        }

        EarningsValue::save($this->estate(), $data);
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * Takes the result over into the value development.
     */
    public function adopt(): void
    {
        $this->save();
        $realEstate = $this->estate();
        $result = EarningsValue::of($realEstate, EarningsValue::inputs($realEstate));
        abort_if($result === null || $result['rounded'] <= 0, 422);
        $realEstate->valuations()->create(['valued_on' => today()->toDateString(), 'value' => $result['rounded'], 'source' => 'estimate', 'notes' => __('From the rent')]);
        $this->dispatch('valuation-added');
        $this->dispatch('toast', message: __('Added to the value development.'));
    }

    public function with(): array
    {
        $realEstate = $this->estate();
        $in = $this->numbers();

        return ['result' => EarningsValue::of($realEstate, $in), 'parking' => $realEstate->units->where('kind', 'parking')->isNotEmpty()];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $fields = [
        'market_rent' => [__('Usual rent per m²'), __('Cold rent without utilities, e.g. from the rent index')],
        'area' => [__('Living area'), 'm²'],
        'land_price' => [__('Standard land value per m²'), __('Free on the site of your state, search for “BORIS”')],
        'plot' => [__('Plot size'), __('m², for a flat only your share')],
        'interest' => [__('Property interest rate'), __('In %. The expert committee of your town publishes it.')],
        'construction_year' => [__('Year of construction'), null],
    ];
@endphp

<section class="space-y-4 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="earnings-heading">
    <div>
        <h3 id="earnings-heading" class="font-semibold text-gray-900 dark:text-gray-100">🧮 {{ __('Value from the rent') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('What would a buyer pay who looks at the rent? A rough estimate, not an appraisal.') }}</p>
    </div>

    <form wire:submit="save" class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($fields as $key => [$label, $hint])
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ $label }}
                    <input type="text" inputmode="decimal" wire:model.live.debounce.400ms="form.{{ $key }}" class="{{ $input }}">
                    @if ($hint)<span class="mt-0.5 block text-xs text-gray-600 dark:text-gray-400">{{ $hint }}</span>@endif
                    <x-input-error :messages="$errors->get('form.'.$key)" />
                </label>
            @endforeach
        </div>
        <details class="rounded-xl ring-1 ring-gray-200 dark:ring-gray-700">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('What has been renewed in the last 20 years?') }} <span class="font-normal text-gray-600 dark:text-gray-400">{{ __(':points of 20 points', ['points' => array_sum(array_map('intval', $form['points']))]) }}</span></summary>
            <div class="grid gap-3 px-4 pb-4 sm:grid-cols-2">
                @foreach (\App\Support\RealEstate\EarningsValue::pointLabels() as $key => $label)
                    @php $max = \App\Support\RealEstate\EarningsValue::MAX_POINTS[$key]; @endphp
                    <label class="flex items-center justify-between gap-3 text-sm text-gray-700 dark:text-gray-300"><span>{{ $label }}</span>
                        <select wire:model.live="form.points.{{ $key }}" class="min-h-10 w-32 shrink-0 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"><option value="0">{{ __('No') }}</option>@if ($max > 2)<option value="1">{{ __('A little') }}</option>@endif<option value="{{ $max / 2 }}">{{ __('Partly') }}</option><option value="{{ $max }}">{{ __('Fully') }}</option></select>
                    </label>
                @endforeach
                <label class="block text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Remaining life in years, if an expert has set it') }}<input type="text" inputmode="numeric" wire:model.live.debounce.400ms="form.remaining" class="{{ $input }} max-w-32"><x-input-error :messages="$errors->get('form.remaining')" /></label>
            </div>
        </details>

        @if ($result)
            <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900/50">
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Estimated value') }}</p>
                <p class="text-3xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($result['rounded']) }}</p>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __(':sqm per m², :multiple times the yearly rent', ['sqm' => $euro($result['per_sqm']), 'multiple' => number_format($result['multiple'], 1, ',', '.')]) }}</p>
                @if ($result['building_yield'] <= 0)<p class="mt-2 text-sm text-amber-800 dark:text-amber-300">{{ __('The rent does not even cover the interest on the land. Then only the land counts, minus the demolition.') }}</p>@endif
                <details class="mt-3">
                    <summary class="cursor-pointer text-sm font-medium text-indigo-600 dark:text-indigo-400">{{ __('How it is calculated') }}</summary>
                    <dl class="mt-2 divide-y divide-gray-200 text-sm text-gray-700 dark:divide-gray-700 dark:text-gray-300">
                        @foreach (array_filter([
                            [__('Rent per year'), $euro($result['gross'])],
                            $parking ? [__('of it garages and parking spaces'), $euro($result['parking'])] : null,
                            [__('Management of the building'), '− '.$euro($result['admin'])],
                            [__('Upkeep'), '− '.$euro($result['upkeep'])],
                            [__('Lost rent, 2 %'), '− '.$euro($result['loss'])],
                            [__('Net rent per year'), $euro($result['net'])],
                            [__('Interest on the land'), '− '.$euro($result['land_interest'])],
                            [__('Left for the building'), $euro($result['building_yield'])],
                            [__('times :factor for :years more years', ['factor' => number_format($result['factor'], 2, ',', '.'), 'years' => $result['remaining']]), $euro($result['building'])],
                            [__('Value of the land'), '+ '.$euro($result['land'])],
                        ]) as [$label, $amount])<div class="flex justify-between gap-3 py-1.5"><dt>{{ $label }}</dt><dd class="shrink-0 tabular-nums">{{ $amount }}</dd></div>@endforeach
                    </dl>
                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('Simplified after the German valuation ordinance (ImmoWertV) with its cost figures for 2026. Vacancy, damage and special rights are not included.') }}</p>
                </details>
            </div>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Fill in the fields above, then the value shows up here.') }}</p>
        @endif

        <div class="flex flex-wrap gap-2">
            <x-primary-button class="min-h-10">{{ __('Save') }}</x-primary-button>
            @if ($result && $result['rounded'] > 0)<x-secondary-button type="button" wire:click="adopt" class="min-h-10">{{ __('Use as current value') }}</x-secondary-button>@endif
        </div>
    </form>
</section>
