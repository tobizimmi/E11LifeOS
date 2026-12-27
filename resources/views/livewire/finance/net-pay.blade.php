<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Finance\AmountInput;
use App\Support\Finance\SalaryPlan;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * "My net pay": what the salary should be enough for, what it was, and month by month which goals were reached.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public bool $editing = false;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<int, array{label: string, category: string, kind: string, unit: string, value: string}> */
    public array $extra = [];

    public function mount(): void
    {
        if (request()->boolean('edit')) {
            $this->edit();
        }
    }

    public function edit(): void
    {
        $this->form = array_map(fn (?float $value): string => $value === null ? '' : str_replace('.', ',', (string) round($value, 2)), SalaryPlan::settings(Auth::user()));
        $this->extra = array_map(fn (array $row): array => ['value' => str_replace('.', ',', (string) $row['value'])] + $row, SalaryPlan::extras(Auth::user()));
        $this->resetValidation();
        $this->editing = true;
    }

    public function useTemplate(string $key): void
    {
        $template = SalaryPlan::templates()[$key] ?? abort(404);
        $this->form = array_map(fn (float $value): string => (string) $value, $template['values']) + $this->form;
        $this->resetValidation();
    }

    public function addGoal(): void
    {
        if (count($this->extra) < SalaryPlan::MAX_EXTRA) {
            $this->extra[] = ['label' => '', 'category' => 'travel', 'kind' => 'max', 'unit' => 'percent', 'value' => '10'];
        }
    }

    public function removeGoal(int $index): void
    {
        unset($this->extra[$index]);
        $this->extra = array_values($this->extra);
        $this->resetValidation();
    }

    public function save(): void
    {
        foreach (array_keys(SalaryPlan::DEFAULTS) as $key) {
            $this->form[$key] = AmountInput::normalise((string) ($this->form[$key] ?? ''), grouped: $key === 'net');
        }

        foreach ($this->extra as $index => $row) {
            $this->extra[$index]['value'] = AmountInput::normalise((string) ($row['value'] ?? ''), grouped: ($row['unit'] ?? '') === 'euro');
        }

        $this->form['net'] = $this->form['net'] === '' ? null : $this->form['net'];
        $this->validate(collect(SalaryPlan::RULES)->mapWithKeys(fn (array $rules, string $key): array => ['form.'.$key => $rules])->all() + SalaryPlan::extraRules(), attributes: [
            'extra.*.label' => __('Name'), 'extra.*.category' => __('Category'), 'extra.*.value' => __('Value'),
            'form.net' => __('Net pay'), 'form.needs' => __('Everyday life'), 'form.housing' => __('Housing'), 'form.wants' => __('Fun and wishes'), 'form.savings' => __('For later'), 'form.fund_months' => __('Emergency fund'),
        ]);

        if ($conflict = SalaryPlan::conflict($this->form)) {
            $this->addError('form.savings', $conflict);

            return;
        }

        Auth::user()->update(['salary_plan' => array_map(fn (mixed $value): ?float => $value === null ? null : (float) $value, array_intersect_key($this->form, SalaryPlan::DEFAULTS)) + ['extra' => array_map(fn (array $row): array => ['value' => (float) $row['value']] + $row, array_values($this->extra))]]);
        $this->editing = false;
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        return ['plan' => SalaryPlan::for(Auth::user(), (int) $this->householdId), 'templates' => SalaryPlan::templates(), 'categories' => SalaryPlan::categories()];
    }
}; ?>

@php
    $euro = fn (float $value) => number_format($value, 0, ',', '.').' €';
    $percent = fn (float $value) => number_format($value, floor($value) === $value ? 0 : 1, ',', '.').' %';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $muted = 'text-gray-500 dark:text-gray-400';
    $tone = ['good' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200', 'fair' => 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100', 'bad' => 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200'];
    $bar = ['good' => 'bg-emerald-500', 'fair' => 'bg-amber-500', 'bad' => 'bg-rose-500'];
    $last = $plan['months'][0] ?? null;
    $count = count($plan['months']);
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('My net pay')" :back="[route('finance.index'), __('Finances')]" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6">
            {{-- The salary --}}
            <section class="{{ $card }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-sm {{ $muted }}">{{ $plan['own'] ? __('Your net pay, entered by you') : __('Your usual net pay') }}</p>
                        <p class="text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $plan['net'] ? $euro($plan['net']) : '–' }}</p>
                        @if ($plan['next'])<p class="mt-1 text-sm {{ $muted }}">{{ __('Next expected on :date: :amount', ['date' => \Illuminate\Support\Carbon::parse($plan['next']['date'])->translatedFormat('j. F'), 'amount' => $euro($plan['next']['amount'])]) }}</p>@endif
                    </div>
                    @unless ($editing)<x-secondary-button type="button" wire:click="edit">{{ __('Change goals') }}</x-secondary-button>@endunless
                </div>
                @if (! $plan['net'])
                    <p class="mt-3 text-sm text-gray-700 dark:text-gray-300">{{ __('No salary found in your bookings yet. Give the booking the category “Salary & wages”, or enter your net pay under “Change goals”.') }}</p>
                @endif

                @if ($editing)
                    <form wire:submit="save" class="mt-5 space-y-4 border-t border-gray-100 pt-4 dark:border-gray-700">
                        <div class="grid gap-2 sm:grid-cols-2">
                            @foreach ($templates as $key => $template)
                                <button type="button" wire:click="useTemplate('{{ $key }}')" class="rounded-xl border border-gray-200 p-3 text-start text-sm hover:border-indigo-400 dark:border-gray-700"><span class="block font-semibold text-gray-900 dark:text-gray-100">{{ $template['label'] }}</span><span class="block {{ $muted }}">{{ $template['text'] }}</span></button>
                            @endforeach
                        </div>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                            @foreach (['net' => __('Net pay in € (empty = from your bookings)'), 'needs' => __('Everyday life in %'), 'housing' => __('of which housing in %'), 'wants' => __('Fun and wishes in %'), 'savings' => __('For later in %'), 'fund_months' => __('Emergency fund in months')] as $key => $label)
                                <div @class(['col-span-2 sm:col-span-3' => $key === 'net'])>
                                    <x-input-label :for="'plan-'.$key" :value="$label" />
                                    <x-text-input :id="'plan-'.$key" wire:model="form.{{ $key }}" type="text" inputmode="decimal" class="mt-1 block w-full" />
                                    <x-input-error :messages="$errors->get('form.'.$key)" class="mt-1" />
                                </div>
                            @endforeach
                        </div>
                        <fieldset class="space-y-3 border-t border-gray-100 pt-4 dark:border-gray-700">
                            <legend class="float-start w-full text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Own goals') }}</legend>
                            <p class="clear-both text-sm {{ $muted }}">{{ __('For example holidays at most 10 % or presents at most 50 €. They are checked month by month like the others.') }}</p>
                            @foreach ($extra as $index => $row)
                                <div wire:key="extra-{{ $index }}" class="grid grid-cols-2 items-end gap-3 rounded-xl bg-gray-50 p-3 sm:grid-cols-6 dark:bg-gray-900/40">
                                    <div class="col-span-2"><x-input-label :for="'extra-label-'.$index" :value="__('Name')" /><x-text-input :id="'extra-label-'.$index" wire:model="extra.{{ $index }}.label" type="text" maxlength="40" class="mt-1 block w-full" :placeholder="__('e.g. holidays')" /></div>
                                    <div class="col-span-2"><x-input-label :for="'extra-category-'.$index" :value="__('Category')" /><select id="extra-category-{{ $index }}" wire:model="extra.{{ $index }}.category" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">@foreach ($categories as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
                                    <div class="col-span-2 grid grid-cols-3 gap-2">
                                        <div><x-input-label :for="'extra-kind-'.$index" :value="__('Goal')" /><select id="extra-kind-{{ $index }}" wire:model="extra.{{ $index }}.kind" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 px-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"><option value="max">max.</option><option value="min">min.</option></select></div>
                                        <div><x-input-label :for="'extra-value-'.$index" :value="__('Value')" /><x-text-input :id="'extra-value-'.$index" wire:model="extra.{{ $index }}.value" type="text" inputmode="decimal" class="mt-1 block w-full" /></div>
                                        <div><x-input-label :for="'extra-unit-'.$index" :value="__('Unit')" /><select id="extra-unit-{{ $index }}" wire:model="extra.{{ $index }}.unit" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 px-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"><option value="percent">%</option><option value="euro">€</option></select></div>
                                    </div>
                                    <div class="col-span-2 flex items-center justify-between gap-3 sm:col-span-6"><div><x-input-error :messages="[...$errors->get('extra.'.$index.'.label'), ...$errors->get('extra.'.$index.'.category'), ...$errors->get('extra.'.$index.'.value')]" /></div><button type="button" wire:click="removeGoal({{ $index }})" class="min-h-11 shrink-0 text-sm text-gray-600 underline dark:text-gray-400">{{ __('Remove') }}</button></div>
                                </div>
                            @endforeach
                            @if (count($extra) < \App\Support\Finance\SalaryPlan::MAX_EXTRA)<x-secondary-button type="button" wire:click="addGoal">+ {{ __('Add a goal') }}</x-secondary-button>@endif
                        </fieldset>
                        <div class="flex gap-2"><x-primary-button>{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('editing', false)">{{ __('Cancel') }}</x-secondary-button></div>
                    </form>
                @endif
            </section>

            @if ($plan['net'])
                {{-- Goals and reality --}}
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What your net pay is for') }}</h3>
                    <p class="mt-1 text-sm {{ $muted }}">{{ $last ? __('Compared with :month', ['month' => $last['label']]) : __('The comparison appears after the first full month.') }}</p>
                    <ul class="mt-4 grid gap-4 sm:grid-cols-2">
                        @foreach ($plan['goals'] as $goal)
                            @php($cell = $last['cells'][$goal['key']] ?? null)
                            <li wire:key="goal-{{ $goal['key'] }}" class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
                                <div class="flex items-start justify-between gap-3">
                                    <p class="font-medium text-gray-900 dark:text-gray-100">{{ $goal['icon'] }} {{ $goal['label'] }}</p>
                                    @if ($cell)<span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold {{ $tone[$cell['status']] }}">{{ ['good' => __('reached'), 'fair' => __('close'), 'bad' => __('missed')][$cell['status']] }}</span>@endif
                                </div>
                                <p class="mt-1 text-xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $goal['atMost'] ? __('at most :amount', ['amount' => $euro($goal['target'])]) : __('at least :amount', ['amount' => $euro($goal['target'])]) }}</p>
                                <p class="text-xs {{ $muted }}">{{ $percent($goal['share']) }} · {{ $goal['text'] }}</p>
                                @if ($cell)
                                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" aria-hidden="true"><span class="block h-full rounded-full {{ $bar[$cell['status']] }}" style="width: {{ $cell['target'] > 0 ? max(0, min(100, round($cell['amount'] / $cell['target'] * 100))) : 100 }}%"></span></div>
                                    <p class="mt-1 text-sm tabular-nums text-gray-700 dark:text-gray-300">{{ __('It was :amount (:share)', ['amount' => $euro($cell['amount']), 'share' => $percent($cell['share'])]) }}</p>
                                @endif
                                @if ($goal['atMost'] && $plan['current'] && ($now = $plan['current']['cells'][$goal['key']]))
                                    <p class="text-xs tabular-nums {{ $muted }}">{{ $now['target'] - $now['amount'] >= 0 ? __('This month :amount are left', ['amount' => $euro($now['target'] - $now['amount'])]) : __('This month already :amount over', ['amount' => $euro($now['amount'] - $now['target'])]) }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($plan['buffer'] > 0)<p class="mt-4 text-sm text-gray-700 dark:text-gray-300">{{ __('The remaining :share (:amount) are your buffer, first for the emergency fund.', ['share' => $percent($plan['buffer']), 'amount' => $euro($plan['net'] * $plan['buffer'] / 100)]) }}</p>@endif
                </section>

                {{-- Month by month --}}
                @if ($count > 0)
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Reached month by month') }}</h3>
                        <div class="-mx-2 mt-3 overflow-x-auto">
                            <table class="w-full text-center text-sm">
                                <thead><tr class="text-xs {{ $muted }}"><th scope="col" class="px-2 py-2 text-start font-medium">{{ __('Month') }}</th>@foreach ($plan['goals'] as $goal)<th scope="col" class="px-1 py-2 font-medium"><span class="block text-base" aria-hidden="true">{{ $goal['icon'] }}</span><span class="sr-only sm:not-sr-only">{{ $goal['label'] }}</span></th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach ($plan['months'] as $row)
                                        <tr wire:key="month-{{ $row['month'] }}" class="border-t border-gray-100 dark:border-gray-700">
                                            <th scope="row" class="whitespace-nowrap px-2 py-2 text-start font-normal text-gray-800 dark:text-gray-200">{{ $row['label'] }}</th>
                                            @foreach ($plan['goals'] as $goal)
                                                @php($cell = $row['cells'][$goal['key']])
                                                <td class="px-1 py-1.5"><span class="inline-flex min-w-14 items-center justify-center gap-1 whitespace-nowrap rounded-lg px-1.5 py-1 text-xs font-semibold tabular-nums {{ $tone[$cell['status']] }}" title="{{ $euro($cell['amount']) }} / {{ $euro($cell['target']) }}"><span aria-hidden="true">{{ $cell['reached'] ? '✓' : '✕' }}</span><span class="sr-only">{{ $cell['reached'] ? __('reached') : __('missed') }}</span>{{ $percent(! $cell['reached'] && round($cell['share']) === round($goal['share']) ? $cell['share'] : round($cell['share'])) }}</span></td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot><tr class="border-t-2 border-gray-200 dark:border-gray-600"><th scope="row" class="px-2 py-2 text-start text-xs font-semibold text-gray-800 dark:text-gray-200">{{ __('Reached') }}</th>@foreach ($plan['goals'] as $goal)<td class="whitespace-nowrap px-1 py-2 text-xs font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ __(':reached of :count', ['reached' => $plan['reached'][$goal['key']], 'count' => $count]) }}</td>@endforeach</tr></tfoot>
                            </table>
                        </div>
                        <p class="mt-3 text-xs {{ $muted }}">{{ __('Share of the net pay of that month. Yellow means close, within a tenth of the goal. If a month has no salary, your usual net pay counts.') }}</p>
                        @if ($plan['unclear'])<p class="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/25 dark:text-amber-100">{{ __('Many bookings have no category yet and count as wishes. Sort them, then the numbers are right.') }} <a href="{{ route('finance.closing') }}" wire:navigate class="underline">{{ __('Month closing') }}</a></p>@endif
                    </section>
                @endif

                {{-- The long way --}}
                @if ($plan['expenses'] > 0)
                    <div class="grid gap-5 sm:grid-cols-2">
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">🛟 {{ __('Emergency fund') }}</h3>
                            <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($plan['fund']['target']) }}</p>
                            <p class="text-xs {{ $muted }}">{{ __(':months × :amount expenses per month', ['months' => number_format($plan['settings']['fund_months'], 0, ',', '.'), 'amount' => $euro($plan['expenses'])]) }}</p>
                            <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" aria-hidden="true"><span class="block h-full rounded-full {{ $plan['fund']['reached'] ? 'bg-emerald-500' : 'bg-indigo-500' }}" style="width: {{ max(0, min(100, round($plan['fund']['saved'] / $plan['fund']['target'] * 100))) }}%"></span></div>
                            <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $plan['fund']['reached'] ? __('Reached: :amount are on your accounts.', ['amount' => $euro($plan['fund']['saved'])]) : __(':saved are there, :missing are missing.', ['saved' => $euro($plan['fund']['saved']), 'missing' => $euro($plan['fund']['missing'])]) }}@if ($plan['fund']['months']) {{ trans_choice('With your goal for later that takes about :count month.|With your goal for later that takes about :count months.', $plan['fund']['months']) }}@endif</p>
                        </section>
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">🏝️ {{ __('Living from your wealth') }}</h3>
                            <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($plan['freedom']['expenses']) }}</p>
                            <p class="text-xs {{ $muted }}">{{ __('300 × your expenses. For your full net pay it would be :amount.', ['amount' => $euro($plan['freedom']['net'])]) }}</p>
                            <p class="mt-3 text-sm text-gray-700 dark:text-gray-300">{{ __('The 4 % rule comes from US data, before tax and without guarantee.') }}</p>
                            <a href="{{ route('wealth-plan.index') }}" wire:navigate class="mt-2 inline-flex min-h-11 items-center text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('When could you get there?') }}</a>
                        </section>
                    </div>
                @endif
                <p class="text-xs {{ $muted }}">{{ __('General rules of thumb, no investment advice.') }}</p>
            @endif
        </div>
    </div>
</div>
