<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateTaxYear;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The result of all let properties in a year, and whether the prepayments fit. */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: 0)]
    public int $year = 0;

    public string $assumed = '';

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->year = $this->year >= 2000 && $this->year <= 2100 ? $this->year : (int) now()->year;
        $income = Auth::user()->estate_prepayment['income'] ?? null;
        $this->assumed = $income === null ? '' : AmountInput::format((float) $income);
    }

    public function savePrepayment(): void
    {
        $value = trim(str_replace(['€', ' '], '', $this->assumed));
        $number = $value === '' ? null : (str_starts_with($value, '-') ? '-' : '').AmountInput::normalise(ltrim($value, '-'));

        if ($number !== null && (! is_numeric($number) || abs((float) $number) > 100000000)) {
            $this->addError('assumed', __('Please enter an amount.'));

            return;
        }

        $this->resetErrorBag();
        EstateTaxYear::savePrepayment(Auth::user(), $number === null ? null : (float) $number);
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        return ['data' => EstateTaxYear::all(Auth::user(), (int) $this->householdId, $this->year)];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $check = $data['prepayment'];
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Tax year')" :back="[route('real-estate.index'), __('Real estate')]" /></x-slot>
    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            <select wire:model.live.number="year" aria-label="{{ __('Tax year') }}" class="min-h-10 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">@foreach (range((int) now()->year + 1, (int) now()->year - 5) as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</select>

            @if ($data['rows'] === [])
                <p class="rounded-2xl bg-white p-8 text-center text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No let property in this year.') }}</p>
            @else
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <h3 class="text-sm text-gray-600 dark:text-gray-400">{{ $data['effect'] >= 0 ? __('Tax saving :year, about', ['year' => $year]) : __('Additional tax :year, about', ['year' => $year]) }}</h3>
                    <p @class(['text-3xl font-semibold tabular-nums', 'text-green-700 dark:text-green-400' => $data['effect'] >= 0, 'text-red-700 dark:text-red-400' => $data['effect'] < 0])>{{ $euro(abs($data['effect'])) }}</p>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @foreach ($data['rows'] as $row)
                            <li><a href="{{ route('real-estate.show', ['realEstate' => $row['id'], 'tab' => 'tax', 'year' => $year]) }}" wire:navigate class="flex min-h-12 items-center justify-between gap-3 py-2 hover:underline"><span class="min-w-0"><span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $row['name'] }}</span>@if ($row['filed'])<span class="block text-xs text-gray-600 dark:text-gray-400">✓ {{ __('Filed') }}</span>@endif</span><span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['result']) }}</span></a></li>
                        @endforeach
                        <li class="flex min-h-12 items-center justify-between gap-3 py-2 font-semibold text-gray-900 dark:text-gray-100"><span>{{ $data['total'] >= 0 ? __('Income from letting') : __('Loss from letting') }}</span><span class="tabular-nums">{{ $euro($data['total']) }}</span></li>
                    </ul>
                    @if ($year === (int) now()->year)<p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('With the rents that are still expected this year.') }}</p>@endif
                </section>

                @if ($year === (int) now()->year)
                    <section class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Do the prepayments fit?') }}</h3>
                        <form wire:submit="savePrepayment" class="flex flex-wrap items-end gap-2">
                            <label class="block min-w-0 flex-1 basis-60 text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Income from letting in the prepayment notice (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="text" wire:model="assumed" placeholder="{{ __('e.g. 3,000, a loss with minus') }}" class="mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"></span></label>
                            <x-primary-button class="min-h-10">{{ __('Check them') }}</x-primary-button>
                        </form>
                        <x-input-error :messages="$errors->get('assumed')" />
                        @if ($check)
                            <p role="status" @class(['rounded-xl px-4 py-3 text-sm', 'bg-green-50 text-green-900 dark:bg-green-950/40 dark:text-green-200' => $check['advice'] !== 'reserve', 'bg-amber-50 text-amber-900 dark:bg-amber-950/40 dark:text-amber-200' => $check['advice'] === 'reserve'])>
                                @if ($check['advice'] === 'fits') {{ __('They fit. The difference is only about :amount of tax.', ['amount' => $euro(abs($check['tax']))]) }}
                                @elseif ($check['advice'] === 'lower') {{ __('You pay about :amount too much. Ask the tax office informally to lower the prepayments.', ['amount' => $euro(-$check['tax'])]) }} @if ($check['quarters'] !== []) {{ __('That is about :amount less per remaining date.', ['amount' => $euro($check['per_quarter'])]) }} @endif
                                @else {{ __('Put about :amount aside, that much will be asked for later.', ['amount' => $euro($check['tax'])]) }} @endif
                            </p>
                            @if ($check['quarters'] !== [])<p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Next dates: :dates', ['dates' => implode(', ', array_map(fn ($day) => \Illuminate\Support\Carbon::parse($day)->format('d.m.'), $check['quarters']))]) }}</p>@endif
                            @if (collect($data['rows'])->contains('counts', false))<p class="text-xs text-gray-600 dark:text-gray-400">{{ __('A loss in the year of the purchase does not lower the prepayments, it only counts with the tax return.') }}</p>@endif
                        @endif
                    </section>
                @endif
            @endif
            <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('Simplified estimate based on your entries (payment dates, labour costs, budget lines) – not tax advice. Your tax adviser or the tax office decides.') }}</p>
        </div>
    </div>
</div>
