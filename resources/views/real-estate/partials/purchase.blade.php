{{-- Purchase details and closing costs (variables from real-estate/show). --}}
@php
    $purchase = $summary['purchase'];
@endphp

<div class="grid gap-5 lg:grid-cols-3">
    <form wire:submit="saveDetails" class="space-y-4 rounded-2xl bg-white p-5 shadow-xs lg:col-span-2 dark:bg-gray-800">
        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Object') }}</h3>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="text-sm text-gray-700 sm:col-span-2 lg:col-span-3 dark:text-gray-300">{{ __('Name') }}
                <input type="text" wire:model="details.name" class="{{ $input }}">
                <x-input-error :messages="$errors->get('details.name')" />
            </label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Street') }}<input type="text" wire:model="details.street" class="{{ $input }}"></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Postcode') }}<input type="text" wire:model="details.postal_code" class="{{ $input }}"></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('City') }}<input type="text" wire:model="details.city" class="{{ $input }}"></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('State') }}
                <select wire:model="details.state" class="{{ $input }}">
                    @foreach (\App\Models\RealEstate::stateNames() as $key => $label)
                        <option value="{{ $key }}">{{ $label }} ({{ number_format(\App\Models\RealEstate::TRANSFER_TAX[$key], 1, ',', '') }} %)</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Status') }}
                <select wire:model="details.status" class="{{ $input }}">
                    @foreach (\App\Models\RealEstate::statusLabels() as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Usage') }}
                <select wire:model.live="details.usage" class="{{ $input }}">
                    @foreach (\App\Models\RealEstate::usageLabels() as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if ($details['usage'] === 'mixed')
                <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Let share (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" min="0" max="100" wire:model="details.rental_share" class="{{ $input }}"></span></label>
            @endif
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Living area (m²)')) !!}<span class="e11-unit" data-unit="m²"><input type="number" step="0.1" min="0" wire:model="details.living_area" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Plot (m²)')) !!}<span class="e11-unit" data-unit="m²"><input type="number" step="1" min="0" wire:model="details.plot_area" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Year of construction') }}<input type="number" min="1000" max="2100" wire:model="details.construction_year" class="{{ $input }}"></label>
        </div>

        <h3 class="pt-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Purchase') }}</h3>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Purchase price').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="number" step="1000" min="0" wire:model="details.purchase_price" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Purchase date') }}<input type="date" wire:model="details.purchase_date" class="{{ $input }}"></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Land share of price (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="1" min="0" max="100" wire:model="details.land_share" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Transfer tax (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="0.1" min="0" wire:model="details.transfer_tax_rate" placeholder="{{ number_format($model->transferTaxRate(), 1, '.', '') }}" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Notary (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="0.1" min="0" wire:model="details.notary_rate" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Land registry (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="0.1" min="0" wire:model="details.land_registry_rate" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Broker (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="0.01" min="0" wire:model="details.broker_rate" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Equity (€)')) !!}<span class="e11-unit" data-unit="€"><input type="number" step="1000" min="0" wire:model="details.equity" class="{{ $input }}"></span></label>
        </div>

        <h3 class="pt-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Running costs & tax') }}</h3>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @if ($details['usage'] !== 'owner')
                <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Cold rent per month (€)')) !!}<span class="e11-unit" data-unit="€"><input type="number" step="10" min="0" wire:model="details.monthly_rent" class="{{ $input }}"></span></label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Local rent per m² (€)')) !!}<span class="e11-unit" data-unit="€"><input type="number" step="0.01" min="0" wire:model="details.local_rent" class="{{ $input }}"></span><span class="mt-1 block text-xs text-gray-600 dark:text-gray-400">{{ __('From the rent index. Counts for rent increases, value and mentor.') }}</span><x-input-error :messages="$errors->get('details.local_rent')" /></label>
            @endif
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Non-recoverable costs per month (€)')) !!}<span class="e11-unit" data-unit="€"><input type="number" step="10" min="0" wire:model="details.monthly_costs" class="{{ $input }}"></span>@if ($model->costs()->exists())<span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ __('Not used: your single costs under “Costs” count.') }}</span>@endif</label>
            <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Personal tax rate (%)')) !!}<span class="e11-unit" data-unit="%"><input type="number" step="1" min="0" max="60" wire:model="details.tax_rate" class="{{ $input }}"></span></label>
            <label class="text-sm text-gray-700 sm:col-span-2 lg:col-span-3 dark:text-gray-300">{{ __('Notes') }}<textarea wire:model="details.notes" rows="3" class="{{ $input }}"></textarea></label>
        </div>

        <div class="e11-actions flex flex-wrap items-center gap-3">
            <x-primary-button>{{ __('Save') }}</x-primary-button>
            @if ($model->created_by === auth()->id())
                <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400"><input type="checkbox" wire:model="details.private" class="rounded-sm border-gray-300 text-indigo-600"> 🔒 {{ __('Only for me') }}</label>
            @endif
        </div>
        <div class="border-t border-gray-100 pt-3 text-end dark:border-gray-700"><button type="button" wire:click="deleteRealEstate" wire:confirm="{{ __('Delete this property with all invoices, loans and subsidies?') }}" class="text-sm text-red-600 underline dark:text-red-400">{{ __('Delete property') }}</button></div>
    </form>

    <div class="space-y-5">
        @if ($changed !== [])
            <section class="rounded-2xl bg-indigo-50 p-5 dark:bg-indigo-950/40" role="status" aria-labelledby="changed-heading">
                <h3 id="changed-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('This is what your change does') }}</h3>
                <dl class="mt-2 space-y-2 text-sm">
                    @foreach ($changed as $row)
                        <div><dt class="text-gray-700 dark:text-gray-300">{{ $row['label'] }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $row['before'] === null ? '–' : number_format($row['before'], $row['unit'] === '%' ? 1 : 0, ',', '.').' '.$row['unit'] }} → <span @class(['font-semibold', 'text-green-700 dark:text-green-400' => $row['better'] === true, 'text-red-700 dark:text-red-400' => $row['better'] === false])>{{ $row['after'] === null ? '–' : number_format($row['after'], $row['unit'] === '%' ? 1 : 0, ',', '.').' '.$row['unit'] }}</span></dd></div>
                    @endforeach
                </dl>
            </section>
        @endif
        <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="closing-heading">
            <h3 id="closing-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Purchase costs') }}</h3>
            <dl class="mt-2 space-y-1 text-sm">
                @foreach ([
                    __('Purchase price') => $purchase['price'],
                    __('Transfer tax (:rate %)', ['rate' => number_format($model->transferTaxRate(), 1, ',', '')]) => $purchase['transfer_tax'],
                    __('Notary') => $purchase['notary'],
                    __('Land registry') => $purchase['land_registry'],
                    __('Broker') => $purchase['broker'],
                ] as $label => $value)
                    <div class="flex justify-between gap-2"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="text-gray-900 dark:text-gray-100">{{ $euro($value) }}</dd></div>
                @endforeach
                <div class="flex justify-between gap-2 border-t border-gray-100 pt-1 font-semibold dark:border-gray-700"><dt>{{ __('Total') }}</dt><dd>{{ $euro($purchase['total']) }}</dd></div>
            </dl>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Closing costs: :amount (:percent % of the price)', ['amount' => $euro($purchase['closing']), 'percent' => $purchase['price'] > 0 ? number_format($purchase['closing'] / $purchase['price'] * 100, 1, ',', '') : '0']) }}</p>
        </section>
    </div>
</div>
