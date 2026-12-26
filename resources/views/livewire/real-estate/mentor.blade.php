<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateMentor;
use App\Support\RealEstate\StressTest;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** The next step with one's properties, from one's own figures, and the stress test. */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    private const NUMBERS = ['funds', 'extra', 'rate', 'repair'];

    /** @var array<string, string> */
    public array $form = [];

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->form = array_map(fn ($value): string => $value === null ? '' : AmountInput::format((float) $value), StressTest::inputs(Auth::user()));
    }

    public function save(): void
    {
        $typed = $this->form;

        foreach (self::NUMBERS as $key) {
            $value = trim($typed[$key]);
            $this->form[$key] = $value === '' ? '' : (str_starts_with($value, '-') ? '-' : '').AmountInput::normalise(ltrim($value, '-'), $key !== 'rate');
        }

        try {
            $data = $this->validate(StressTest::rules('form.'), attributes: ['form.funds' => __('Money at hand (€)'), 'form.extra' => __('Added from your income each month (€)'), 'form.rate' => __('Interest of a follow-up loan (%)'), 'form.vacant_months' => __('Months without rent'), 'form.repair' => __('Big repair (€)')])['form'];
        } finally {
            $this->form = $typed;
        }

        StressTest::save(Auth::user(), $data);
        $this->dispatch('toast', message: __('Calculated anew.'));
    }

    public function with(): array
    {
        return ['mentor' => EstateMentor::for(Auth::user(), (int) $this->householdId)];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $label = 'block text-sm text-gray-700 dark:text-gray-300';
    $current = collect($mentor['steps'] ?? [])->firstWhere('current', true);
    $stress = $mentor['stress'] ?? null;
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Mentor')" :back="[route('real-estate.index'), __('Real estate')]" /></x-slot>
    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            @if ($mentor === null)
                <p class="rounded-2xl bg-white p-8 text-center text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('As soon as a property is bought, the next steps show up here.') }}</p>
            @else
                @if ($current)
                    <section class="rounded-2xl bg-indigo-600 p-6 text-white shadow-xs" aria-labelledby="next-heading">
                        <p class="text-sm text-indigo-100">{{ __('Your next step') }}</p>
                        <h3 id="next-heading" class="mt-1 text-2xl font-bold">{{ $current['title'] }}</h3>
                        <p class="mt-2">{{ $current['text'] }}</p>
                        <p class="mt-2 text-sm text-indigo-100">{{ $current['why'] }}</p>
                        @if ($current['url'])<a href="{{ $current['url'] }}" wire:navigate class="mt-4 inline-flex min-h-11 items-center rounded-lg bg-white px-4 font-semibold text-indigo-700 hover:bg-indigo-50">{{ $current['action'] }}</a>
                        @elseif (in_array($current['key'], ['cushion', 'stress'], true))<a href="#stress" class="mt-4 inline-flex min-h-11 items-center rounded-lg bg-white px-4 font-semibold text-indigo-700 hover:bg-indigo-50">{{ __('To the stress test') }}</a>@endif
                    </section>
                @endif

                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="steps-heading">
                    <h3 id="steps-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __(':done of :total steps done', ['done' => $mentor['done'], 'total' => count($mentor['steps'])]) }}</h3>
                    <ol class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($mentor['steps'] as $step)
                            <li wire:key="step-{{ $step['key'] }}" class="flex gap-3 py-3 text-sm">
                                <span @class(['mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold', 'bg-green-600 text-white' => $step['done'], 'bg-indigo-600 text-white' => $step['current'], 'bg-gray-200 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => ! $step['done'] && ! $step['current']]) aria-hidden="true">{{ $step['done'] ? '✓' : $loop->iteration }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium text-gray-900 dark:text-gray-100">{{ $step['title'] }}<span class="sr-only"> {{ $step['done'] ? __('done') : __('open') }}</span></p>
                                    <p class="text-gray-600 dark:text-gray-400">{{ $step['text'] }}</p>
                                    @if (! $step['done'] && ! $step['current'] && $step['url'])<a href="{{ $step['url'] }}" wire:navigate class="inline-flex min-h-10 items-center font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $step['action'] }}</a>@endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>

                <section id="stress" class="scroll-mt-20 space-y-4 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="stress-heading">
                    <div>
                        <h3 id="stress-heading" class="font-semibold text-gray-900 dark:text-gray-100">🌩 {{ __('Stress test') }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('How far does your money reach in the next two years if things go wrong? You start with :funds.', ['funds' => $euro($stress['funds'])]) }}</p>
                    </div>
                    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($stress['rows'] as $row)
                            <li wire:key="stress-{{ $row['key'] }}" @class(['flex flex-col justify-between gap-1 py-3 text-sm sm:flex-row sm:gap-3', 'font-medium' => $row['key'] === 'all'])>
                                <span class="min-w-0"><span class="block text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block font-normal text-gray-600 dark:text-gray-400">{{ $row['text'] }}</span></span>
                                <span class="flex shrink-0 gap-x-3 sm:block sm:text-end">@if ($row['empty_after'] === null)<span class="block text-green-700 dark:text-green-400">✓ {{ __('holds') }}</span>@else<span class="block text-red-700 dark:text-red-400">{{ $row['empty_after'] === 0 ? __('not enough from the first month') : trans_choice('empty after :count month|empty after :count months', $row['empty_after'], ['count' => $row['empty_after']]) }}</span>@endif<span class="block font-normal tabular-nums text-gray-600 dark:text-gray-400">{{ __('lowest :amount', ['amount' => $euro($row['lowest'])]) }}</span></span>
                            </li>
                        @endforeach
                    </ul>
                    @unless ($stress['passed'])<p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">{{ __('With :amount at hand you would get through all of it.', ['amount' => $euro($stress['needed'])]) }}</p>@endunless
                    @if ($stress['loans'] === [] && $stress['next_loan_on'])<p class="text-sm text-gray-600 dark:text-gray-400">{{ __('The next fixed interest ends on :date.', ['date' => \Illuminate\Support\Carbon::parse($stress['next_loan_on'])->format('d.m.Y')]) }}</p>@endif

                    <form wire:submit="save" class="grid gap-3 border-t border-gray-100 pt-4 sm:grid-cols-2 dark:border-gray-700">
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Money at hand (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.funds" placeholder="{{ $stress['funds_known'] ? number_format($stress['funds'], 0, ',', '.') : '' }}" class="{{ $input }}"></span><span class="mt-0.5 block text-xs text-gray-600 dark:text-gray-400">{{ __('Empty: the balance of your accounts in the app') }}</span><x-input-error :messages="$errors->get('form.funds')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Added from your income each month (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="text" wire:model="form.extra" class="{{ $input }}"></span><x-input-error :messages="$errors->get('form.extra')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Interest of a follow-up loan (%)')) !!}<span class="e11-unit" data-unit="%"><input type="text" inputmode="decimal" wire:model="form.rate" class="{{ $input }}"></span><x-input-error :messages="$errors->get('form.rate')" /></label>
                        <label class="{{ $label }}">{{ __('Months without rent') }}<input type="text" inputmode="numeric" wire:model="form.vacant_months" class="{{ $input }}"><x-input-error :messages="$errors->get('form.vacant_months')" /></label>
                        <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Big repair (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.repair" placeholder="{{ number_format($stress['repair'], 0, ',', '.') }}" class="{{ $input }}"></span><span class="mt-0.5 block text-xs text-gray-600 dark:text-gray-400">{{ __('Empty: the dearest building part of the next five years') }}</span><x-input-error :messages="$errors->get('form.repair')" /></label>
                        <div class="self-end"><x-primary-button class="min-h-10">{{ __('Calculate') }}</x-primary-button></div>
                    </form>
                </section>
                <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('All of it comes from your own entries. It is no financial advice.') }}</p>
            @endif
        </div>
    </div>
</div>
