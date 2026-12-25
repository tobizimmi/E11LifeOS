<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\RealEstate\EstateBankFolder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** All properties, loans and rents for a talk with the bank. */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public bool $names = false;

    public bool $worth = true;

    public function mount(): void
    {
        $this->resolveHousehold();
    }

    public function with(): array
    {
        return ['data' => EstateBankFolder::data(Auth::user(), (int) $this->householdId), 'checklist' => EstateBankFolder::checklist()];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $total = $data['total'];
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Papers for the bank')" :back="[route('real-estate.index'), __('Real estate')]" /></x-slot>
    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            @if ($data['rows'] === [])
                <p class="rounded-2xl bg-white p-8 text-center text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('As soon as a property is bought, its figures show up here.') }}</p>
            @else
                <x-detail-head :label="__('Value minus debt')" :value="$euro($total['value'] - $total['debt'])"
                    :facts="[__('Value') => $euro($total['value']), __('Debt') => $euro($total['debt']), __('Cold rent per month') => $euro($total['rent']), __('Left per month before tax') => $euro($total['left'])]" />

                <section class="space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Overview as PDF') }}</h3>
                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ trans_choice(':count property with its loans and rents|:count properties with their loans and rents', count($data['rows']), ['count' => count($data['rows'])]) }}</p>
                    <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model.live="worth" class="rounded-sm border-gray-300 text-indigo-600">{{ __('With my accounts, investments and debts') }}</label>
                    <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model.live="names" class="rounded-sm border-gray-300 text-indigo-600">{{ __('With the names of the tenants') }}</label>
                    <a href="{{ route('real-estate.bank-pdf', ['names' => $names ? 1 : 0, 'worth' => $worth ? 1 : 0]) }}" target="_blank" rel="noopener" class="inline-flex min-h-10 items-center rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700">{{ __('Open PDF') }}</a>
                </section>
            @endif

            <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What the bank wants to see besides') }}</h3>
                <ul class="mt-2 list-disc space-y-1.5 ps-5 text-sm text-gray-700 dark:text-gray-300">@foreach ($checklist as $item)<li>{{ $item }}</li>@endforeach</ul>
            </section>
        </div>
    </div>
</div>
