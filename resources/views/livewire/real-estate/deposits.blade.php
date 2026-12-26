<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\RealEstate\Deposits;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** The deposits of all tenants in one list. */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public ?int $tenantId = null;

    /** @var array<string, string> */
    public array $form = [];

    public function mount(): void
    {
        $this->resolveHousehold();
    }

    public function edit(int $id): void
    {
        $row = collect(Deposits::all(Auth::user(), (int) $this->householdId)['rows'])->firstWhere('tenant_id', $id) ?? abort(404);
        $this->resetValidation();
        $this->tenantId = $id;
        $this->form = ['deposit_paid_on' => (string) $row['received_on'], 'deposit_account' => (string) $row['account']];
    }

    public function save(): void
    {
        $data = $this->validate(Deposits::rules('form.'), attributes: ['form.deposit_paid_on' => __('Received on')])['form'];
        Deposits::save(Auth::user(), (int) $this->householdId, (int) $this->tenantId, $data);
        $this->reset('tenantId', 'form');
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        return ['data' => Deposits::all(Auth::user(), (int) $this->householdId), 'states' => Deposits::statusLabels()];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $day = fn ($value) => \Illuminate\Support\Carbon::parse($value)->format('d.m.Y');
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Deposits')" :back="[route('real-estate.index'), __('Real estate')]" /></x-slot>
    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            @if ($data['rows'] === [])
                <p class="rounded-2xl bg-white p-8 text-center text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No deposits yet. Enter them with the tenant.') }}</p>
            @else
                <x-detail-head :label="__('Deposits with you')" :value="$euro($data['held'])" :sentence="$data['open'] > 0 ? __(':amount have not arrived yet.', ['amount' => $euro($data['open'])]) : null" sentence-tone="bad" />
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                    @foreach ($data['rows'] as $row)
                        <li wire:key="deposit-{{ $row['tenant_id'] }}" class="space-y-2 px-5 py-4 text-sm">
                            <div class="flex items-start justify-between gap-3">
                                <a href="{{ route('real-estate.tenant', $row['tenant_id']) }}" wire:navigate class="min-w-0 hover:underline"><span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $row['tenant'] }}</span><span class="block break-words text-gray-600 dark:text-gray-400">{{ implode(' · ', array_filter([$row['estate'], $row['unit']])) }}</span></a>
                                <span class="shrink-0 text-end"><span class="block font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['agreed']) }}</span><span @class(['block', 'text-amber-800 dark:text-amber-300' => in_array($row['status'], ['missing', 'settle'], true), 'text-gray-600 dark:text-gray-400' => ! in_array($row['status'], ['missing', 'settle'], true)])>{{ $states[$row['status']] }}</span></span>
                            </div>
                            <p class="text-gray-600 dark:text-gray-400">{{ implode(' · ', array_filter([$row['received_on'] ? __('received :date', ['date' => $day($row['received_on'])]) : null, $row['account'], $row['moved_out_on'] ? __('moved out :date', ['date' => $day($row['moved_out_on'])]) : null, $row['paid_back_on'] ? __(':amount paid back on :date', ['amount' => $euro($row['paid_back']), 'date' => $day($row['paid_back_on'])]) : null])) }}</p>
                            @if ($tenantId === $row['tenant_id'])
                                <form wire:submit="save" class="grid gap-3 sm:grid-cols-2">
                                    <label class="block text-gray-700 dark:text-gray-300">{{ __('Received on') }}<input type="date" wire:model="form.deposit_paid_on" class="{{ $input }}"><x-input-error :messages="$errors->get('form.deposit_paid_on')" /></label>
                                    <label class="block text-gray-700 dark:text-gray-300">{{ __('Where the deposit lies') }}<input type="text" wire:model="form.deposit_account" placeholder="{{ __('e.g. savings account at the Sparkasse') }}" class="{{ $input }}"><x-input-error :messages="$errors->get('form.deposit_account')" /></label>
                                    <div class="flex gap-2 sm:col-span-2"><x-primary-button class="min-h-10">{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('tenantId', null)" class="min-h-10">{{ __('Cancel') }}</x-secondary-button></div>
                                </form>
                            @elseif ($row['status'] === 'settle')
                                <a href="{{ route('real-estate.tenant', $row['tenant_id']) }}" wire:navigate class="inline-flex min-h-10 items-center font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Settle the deposit') }}</a>
                            @elseif ($row['status'] !== 'settled')
                                <button type="button" wire:click="edit({{ $row['tenant_id'] }})" class="min-h-10 font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $row['status'] === 'missing' ? __('Enter the receipt') : __('Edit') }}</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
                <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('You have to keep deposits apart from your own money and pay interest on them (§ 551 BGB).') }}</p>
            @endif
        </div>
    </div>
</div>
