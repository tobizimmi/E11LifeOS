<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\RealEstate\EstateLedger;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The account of a property: every movement of a year, planned against actual, report and export.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'account_year', except: 0)]
    public int $year = 0;

    #[Url(as: 'kind', except: '')]
    public string $kind = '';

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
        $this->year = $this->year >= 2000 && $this->year <= 2100 ? $this->year : (int) now()->year;
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();
        $ledger = EstateLedger::for($realEstate, $this->year);
        $kinds = array_intersect_key(EstateLedger::kinds(), array_flip(array_column($ledger['rows'], 'kind')));

        return [
            'realEstate' => $realEstate, 'ledger' => $ledger, 'kinds' => $kinds,
            'rows' => array_filter($ledger['rows'], fn (array $row): bool => ! isset($kinds[$this->kind]) || $row['kind'] === $this->kind),
            'planned' => EstateLedger::planned($realEstate, $this->year),
            'years' => range((int) now()->year, min($realEstate->purchase_date->year ?? (int) now()->year, (int) now()->year)),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 2) => number_format((float) $value, $decimals, ',', '.').' €';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $button = 'inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700';
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-center gap-2">
        <select wire:model.live="year" aria-label="{{ __('Year') }}" class="min-h-10 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">@foreach ($years as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</select>
        <a href="{{ route('real-estate.year-report', ['realEstate' => $realEstate->id, 'year' => $year]) }}" target="_blank" class="{{ $button }}">{{ __('Year report (PDF)') }}</a>
        <a href="{{ route('real-estate.ledger-csv', ['realEstate' => $realEstate->id, 'year' => $year]) }}" class="{{ $button }}">{{ __('Table (CSV)') }}</a>
        <a href="{{ route('real-estate.receipts-zip', ['realEstate' => $realEstate->id, 'year' => $year]) }}" class="{{ $button }}">{{ __('Receipts (ZIP)') }}</a>
    </div>

    <x-detail-head :label="__('Left from the letting :year, before tax', ['year' => $year])" :value="$euro($ledger['operating'], 0)"
        :facts="[__('Income') => $euro($ledger['income'], 0), __('Expenses') => $euro($ledger['expenses'], 0), __('Everything together') => $euro($ledger['balance'], 0)]" />

    @if ($planned)
        <x-detail-section :title="__('Plan and reality')" :hint="trans_choice(':count month|:count months', $planned['months'])" open>
            <ul class="divide-y divide-gray-100 text-sm dark:divide-gray-700">
                @foreach ($planned['rows'] as $row)
                    <li class="py-2.5">
                        <p @class(['flex justify-between gap-4 text-gray-900 dark:text-gray-100', 'font-semibold' => $loop->last])>
                            <span class="min-w-0">{{ $row['label'] }}</span>
                            <span class="shrink-0 whitespace-nowrap tabular-nums">{{ $euro($row['actual'], 0) }}</span>
                        </p>
                        <p class="flex justify-between gap-4 text-gray-600 dark:text-gray-400">
                            <span>{{ __('planned :amount', ['amount' => $euro($row['plan'], 0)]) }}</span>
                            <span @class(['shrink-0 whitespace-nowrap tabular-nums', 'text-red-700 dark:text-red-400' => $row['difference'] < -0.5, 'text-green-700 dark:text-green-400' => $row['difference'] > 0.5])>{{ $row['difference'] > 0 ? '+' : '' }}{{ $euro($row['difference'], 0) }}</span>
                        </p>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('The plan is the rent and the costs from the purchase details.') }}</p>
        </x-detail-section>
    @endif

    <section class="{{ $card }} overflow-hidden" aria-labelledby="ledger-heading">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
            <h3 id="ledger-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('All movements') }}</h3>
            @if (count($kinds) > 1)<select wire:model.live="kind" aria-label="{{ __('Kind') }}" class="min-h-10 min-w-0 max-w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"><option value="">{{ __('Everything') }}</option>@foreach ($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>@endif
        </div>
        @if ($rows === [])
            <p class="px-5 pb-5 text-sm text-gray-600 dark:text-gray-400">{{ __('No movements in :year.', ['year' => $year]) }}</p>
        @else
            <ul class="divide-y divide-gray-100 border-t border-gray-100 text-sm dark:divide-gray-700 dark:border-gray-700">
                @foreach ($rows as $row)
                    <li class="flex items-start justify-between gap-4 px-5 py-2.5">
                        <span class="min-w-0"><span class="block break-words text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block text-xs text-gray-600 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d.m.Y') }} · {{ $kinds[$row['kind']] }}@if ($row['planned']) · {{ __('from the plan') }}@endif</span></span>
                        <span @class(['shrink-0 whitespace-nowrap font-medium tabular-nums', 'text-green-700 dark:text-green-400' => $row['amount'] > 0, 'text-gray-900 dark:text-gray-100' => $row['amount'] <= 0])>{{ $row['amount'] > 0 ? '+' : '' }}{{ $euro($row['amount']) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
    <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('Rent and invoices count on the day they are paid. Running costs and instalments come from your entries, deposits are left out.') }}</p>
</div>
