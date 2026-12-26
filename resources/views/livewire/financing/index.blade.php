<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Financing;
use App\Models\Vehicle;
use App\Support\Finance\AmountInput;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\NetWorth;
use App\Support\Finance\SubscriptionMatcher;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Loans and leasing: what is still owed, what it costs per month, when it ends and what an extra
 * repayment would save. Loans on properties are shown too but are maintained with the property.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    private const EMPTY = [
        'kind' => 'car', 'name' => '', 'lender' => '', 'contract_number' => '', 'amount' => '', 'down_payment' => '', 'interest_rate' => '', 'monthly_rate' => '',
        'final_payment' => '', 'starts_on' => '', 'term_months' => '', 'balance' => '', 'balance_on' => '', 'km_per_year' => '', 'km_start' => '', 'km_extra_cost' => '',
        'vehicle_id' => '', 'cancel_by' => '', 'remind_days' => '60', 'payment_key' => '', 'notes' => '',
    ];

    private const NUMBERS = ['amount', 'down_payment', 'interest_rate', 'monthly_rate', 'final_payment', 'balance', 'km_extra_cost'];

    /** @var array<string, string> */
    public array $form = self::EMPTY;

    public bool $showForm = false;

    public ?int $editingId = null;

    #[Url(as: 'open')]
    public ?int $openId = null;

    public string $extraMonthly = '';

    public string $extraOnce = '';

    /** @var array{date: string, amount: string} */
    public array $extra = ['date' => '', 'amount' => ''];

    public function mount(): void
    {
        $this->resolveHousehold();
    }

    public function start(string $kind = 'car'): void
    {
        abort_unless(in_array($kind, Financing::KINDS, true), 404);
        $this->resetValidation();
        $this->editingId = null;
        $this->form = ['kind' => $kind, 'starts_on' => today()->startOfMonth()->toDateString()] + self::EMPTY;
        $this->showForm = true;
        $this->dispatch('financing-form');
    }

    /**
     * Prefills the form from a recurring payment of the bank bookings.
     */
    public function adopt(string $key): void
    {
        $payment = collect(FinancingOverview::candidates($this->currentUser()))->firstWhere('key', $key) ?? abort(404);
        $this->start(preg_match('/leas|arval|ayvens/i', $payment['name']) ? Financing::LEASING : 'consumer');
        $this->form = array_merge($this->form, ['name' => $payment['name'], 'lender' => $payment['name'], 'monthly_rate' => AmountInput::format($payment['amount'], 4), 'payment_key' => $key]);
    }

    /**
     * Connects a found payment with a contract that is already there.
     */
    public function linkPayment(string $key, int $id): void
    {
        abort_unless(collect(FinancingOverview::candidates($this->currentUser()))->contains('key', $key), 404);
        $this->find($id)->update(['payment_key' => $key]);
    }

    public function dismiss(string $key): void
    {
        $user = $this->currentUser();
        abort_unless(collect(FinancingOverview::candidates($user))->contains('key', $key), 404);
        $user->update(['dismissed_subscriptions' => array_values(array_unique([...$user->dismissed_subscriptions ?? [], $key]))]);
    }

    public function edit(int $id): void
    {
        $financing = $this->find($id);
        $this->resetValidation();
        $this->form = self::EMPTY;

        foreach (array_keys(self::EMPTY) as $field) {
            $value = $financing->{$field};
            $this->form[$field] = match (true) {
                $value === null => '',
                $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                in_array($field, self::NUMBERS, true) => (float) $value === 0.0 && $field !== 'interest_rate' && $field !== 'balance' ? '' : AmountInput::format((float) $value, 4),
                default => (string) $value,
            };
        }

        $this->editingId = $financing->id;
        $this->showForm = true;
        $this->dispatch('financing-form');
    }

    public function save(): void
    {
        foreach (self::NUMBERS as $field) {
            $this->form[$field] = AmountInput::normalise((string) $this->form[$field], grouped: ! in_array($field, ['interest_rate', 'km_extra_cost'], true));
        }

        $leasing = $this->form['kind'] === Financing::LEASING;
        $data = $this->validate([
            'form.kind' => ['required', Rule::in(Financing::KINDS)],
            'form.name' => ['required', 'string', 'max:255'],
            'form.lender' => ['nullable', 'string', 'max:255'],
            'form.contract_number' => ['nullable', 'string', 'max:255'],
            'form.amount' => [$leasing ? 'nullable' : 'required', 'numeric', $leasing ? 'min:0' : 'min:0.01', 'max:99999999'],
            'form.down_payment' => ['nullable', 'numeric', 'min:0', $leasing ? 'max:99999999' : 'lt:form.amount'],
            'form.interest_rate' => ['nullable', 'numeric', 'between:0,40'],
            'form.monthly_rate' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'form.final_payment' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'form.starts_on' => ['required', 'date', 'after:1970-01-01', 'before:2100-01-01'],
            'form.term_months' => [$leasing ? 'required' : 'nullable', 'integer', 'between:1,600'],
            'form.balance' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'form.balance_on' => ['nullable', 'required_with:form.balance', 'date', 'before_or_equal:today'],
            'form.km_per_year' => ['nullable', 'integer', 'between:0,200000'],
            'form.km_start' => ['nullable', 'integer', 'between:0,2000000'],
            'form.km_extra_cost' => ['nullable', 'numeric', 'between:0,10'],
            'form.vehicle_id' => ['nullable', Rule::in($this->vehicles()->pluck('id')->map(fn (int $id) => (string) $id)->all())],
            'form.cancel_by' => ['nullable', 'date'],
            'form.remind_days' => ['required', 'integer', 'between:0,365'],
            'form.payment_key' => ['nullable', 'string', 'max:255'],
            'form.notes' => ['nullable', 'string', 'max:5000'],
        ], attributes: [
            'form.name' => __('Name'), 'form.amount' => __('Loan amount'), 'form.down_payment' => __('Down payment'), 'form.monthly_rate' => __('Instalment per month'),
            'form.starts_on' => __('First instalment'), 'form.term_months' => __('Term in months'), 'form.balance_on' => __('As of'), 'form.interest_rate' => __('Interest rate'),
        ])['form'];

        $data = array_map(fn ($value) => $value === '' ? null : $value, $data);

        // Fields hidden for the chosen kind keep no left-over values.
        foreach ($leasing ? ['interest_rate', 'balance', 'balance_on'] : ['km_per_year', 'km_start', 'km_extra_cost'] as $field) {
            $data[$field] = null;
        }

        $data['balance_on'] = $data['balance'] === null ? null : $data['balance_on'];

        foreach (['amount', 'down_payment', 'final_payment'] as $field) {
            $data[$field] ??= 0;
        }

        $financing = $this->editingId ? $this->find($this->editingId) : new Financing(['user_id' => $this->currentUser()->id, 'household_id' => $this->householdId]);
        $financing->fill($data)->save();
        NetWorth::snapshot($this->currentUser());

        $this->openId = $financing->id;
        $this->cancel();
        $this->dispatch('toast', message: __('":name" saved.', ['name' => $financing->name]));
    }

    public function cancel(): void
    {
        $this->reset('showForm', 'editingId', 'form');
        $this->resetValidation();
    }

    public function toggle(int $id): void
    {
        $this->find($id);
        $this->openId = $this->openId === $id ? null : $id;
        $this->reset('extraMonthly', 'extraOnce', 'extra');
    }

    /**
     * Records an extra repayment that was made (or is planned).
     */
    public function addExtra(int $id): void
    {
        $this->extra['amount'] = AmountInput::normalise($this->extra['amount']);
        $data = $this->validate(['extra.date' => ['required', 'date'], 'extra.amount' => ['required', 'numeric', 'min:0.01', 'max:99999999']], attributes: ['extra.date' => __('Date'), 'extra.amount' => __('Amount')])['extra'];
        $financing = $this->find($id);
        abort_if($financing->isLeasing(), 404);
        $financing->update(['extra_payments' => collect($financing->extra_payments ?? [])->push(['date' => $data['date'], 'amount' => (float) $data['amount']])->sortBy('date')->values()->all()]);
        $this->reset('extra');
    }

    public function removeExtra(int $id, int $index): void
    {
        $financing = $this->find($id);
        $extras = $financing->extra_payments ?? [];
        unset($extras[$index]);
        $financing->update(['extra_payments' => array_values($extras)]);
    }

    /**
     * Marks the contract as finished (or opens it again).
     */
    public function close(int $id): void
    {
        $financing = $this->find($id);
        $financing->update(['closed_on' => $financing->closed_on ? null : today()]);
        NetWorth::snapshot($this->currentUser());

        if ($financing->closed_on) {
            $this->dispatch('celebrate');
        }
    }

    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->find($id));
        $this->cancel();
        $this->openId = null;
        NetWorth::snapshot($this->currentUser());
    }

    private function find(int $id): Financing
    {
        return Financing::where('user_id', $this->currentUser()->id)->find($id) ?? abort(404);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Vehicle>
     */
    private function vehicles(): \Illuminate\Database\Eloquent\Collection
    {
        return Vehicle::query()->visibleTo($this->currentUser(), (int) $this->householdId)->orderBy('name')->get();
    }

    public function with(): array
    {
        $user = $this->currentUser();
        $open = $this->openId ? Financing::where('user_id', $user->id)->with('vehicle')->find($this->openId) : null;
        $amount = fn (string $value) => is_numeric($number = AmountInput::normalise($value)) ? max(0.0, (float) $number) : 0.0;

        return [
            'overview' => FinancingOverview::for($user),
            'candidates' => FinancingOverview::candidates($user),
            'kinds' => Financing::kinds(),
            'open' => $open,
            'whatIf' => $open ? FinancingOverview::whatIf($open, $amount($this->extraMonthly), $amount($this->extraOnce)) : null,
            'vehicles' => $this->showForm ? $this->vehicles() : collect(),
            'payees' => $this->showForm ? SubscriptionMatcher::payees($user, (int) $this->householdId) : [],
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $label = 'text-sm text-gray-700 dark:text-gray-300';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $euro = fn (?float $value, int $decimals = 2) => $value === null ? '–' : number_format($value, $decimals, ',', '.')."\u{00A0}€";
    $isLeasing = $form['kind'] === \App\Models\Financing::LEASING;
@endphp

<div x-on:page-primary.window="$wire.start()">
    <x-slot name="header">
        <x-page-header :title="__('Loans & leasing')" :action="__('Add')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
            {{-- Headline figures --}}
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="col-span-2 {{ $card }} lg:col-span-1">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Debt today') }}</p>
                    <p class="mt-1 text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['debt'], 0) }}</p>
                    @if ($overview['average_rate'] !== null)
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Ø :rate % interest', ['rate' => number_format($overview['average_rate'], 2, ',', '.')]) }}</p>
                    @endif
                </div>
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Per month') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['monthly'] + $overview['leasing_monthly'], 0) }}</p>
                    @if ($overview['leasing_monthly'] > 0)
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('of which leasing :amount', ['amount' => $euro($overview['leasing_monthly'], 0)]) }}</p>
                    @endif
                </div>
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Debt-free') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $overview['debt'] <= 0 ? '🎉' : ($overview['debt_free_on']?->translatedFormat('M Y') ?? '–') }}</p>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $overview['debt'] <= 0 ? __('No debts') : ($overview['debt_free_on']?->diffForHumans(['parts' => 1]) ?? __('no end in sight')) }}</p>
                </div>
                <div class="{{ $card }} max-lg:col-span-2">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Still to be paid') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['interest_left'], 0) }}</p>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('in interest') }}@if ($overview['leasing_left'] > 0) · {{ __('plus :amount leasing', ['amount' => $euro($overview['leasing_left'], 0)]) }}@endif</p>
                </div>
            </section>

            {{-- Form --}}
            @if ($showForm)
                <form wire:submit="save" x-data x-init="$el.scrollIntoView({ block: 'start', behavior: 'smooth' })" x-on:financing-form.window="$nextTick(() => $el.scrollIntoView({ block: 'start', behavior: 'smooth' }))" class="scroll-mt-20 {{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $editingId ? __('Edit contract') : __('New loan or leasing contract') }}</h3>
                    <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4" role="radiogroup" aria-label="{{ __('Kind') }}">
                        @foreach ($kinds as $key => $kind)
                            <button type="button" role="radio" aria-checked="{{ $form['kind'] === $key ? 'true' : 'false' }}" wire:click="$set('form.kind', '{{ $key }}')" @class(['flex items-center gap-2 rounded-xl px-3 py-2 text-left text-sm ring-1 transition pointer-coarse:min-h-11', 'bg-indigo-50 font-medium text-indigo-900 ring-indigo-500 dark:bg-indigo-900/40 dark:text-indigo-100' => $form['kind'] === $key, 'text-gray-700 ring-gray-200 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-700 dark:hover:bg-gray-700' => $form['kind'] !== $key])><span>{{ $kind['icon'] }}</span><span class="min-w-0">{{ $kind['label'] }}</span></button>
                        @endforeach
                    </div>
                    <div class="mt-4 grid gap-3 sm:grid-cols-6">
                        <label class="{{ $label }} sm:col-span-3">{{ __('Name') }}<input type="text" wire:model="form.name" class="{{ $input }}" placeholder="{{ $isLeasing ? __('e.g. leasing family car') : __('e.g. car loan') }}"><x-input-error :messages="$errors->get('form.name')" /></label>
                        <label class="{{ $label }} sm:col-span-3">{{ $isLeasing ? __('Leasing company') : __('Bank / lender') }}<input type="text" wire:model="form.lender" class="{{ $input }}"></label>

                        <label class="{{ $label }} sm:col-span-2">{{ $isLeasing ? __('List price (optional)') : __('Loan amount') }} (€)<input type="text" inputmode="decimal" wire:model="form.amount" class="{{ $input }}"><x-input-error :messages="$errors->get('form.amount')" /></label>
                        <label class="{{ $label }} sm:col-span-2">{{ $isLeasing ? __('Special payment at the start') : __('Of which paid at once (down payment)') }} (€)<input type="text" inputmode="decimal" wire:model="form.down_payment" class="{{ $input }}"><x-input-error :messages="$errors->get('form.down_payment')" /></label>
                        <label class="{{ $label }} sm:col-span-2">{!! \App\Support\Unit::label(__('Instalment per month').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.monthly_rate" class="{{ $input }}"></span><x-input-error :messages="$errors->get('form.monthly_rate')" /></label>

                        <label class="{{ $label }} sm:col-span-2">{{ __('First instalment') }}<input type="date" wire:model="form.starts_on" class="{{ $input }}"><x-input-error :messages="$errors->get('form.starts_on')" /></label>
                        <label class="{{ $label }} sm:col-span-2">{{ __('Term in months') }}<input type="number" min="1" max="600" wire:model="form.term_months" class="{{ $input }}" @unless ($isLeasing) placeholder="{{ __('optional') }}" @endunless><x-input-error :messages="$errors->get('form.term_months')" /></label>
                        @if ($isLeasing)
                            <label class="{{ $label }} sm:col-span-2">{!! \App\Support\Unit::label(__('Purchase price at the end').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.final_payment" class="{{ $input }}" placeholder="{{ __('optional') }}"></span></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Kilometres per year') }}<input type="number" min="0" wire:model="form.km_per_year" class="{{ $input }}"><x-input-error :messages="$errors->get('form.km_per_year')" /></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Odometer at handover') }}<input type="number" min="0" wire:model="form.km_start" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-2">{!! \App\Support\Unit::label(__('Cost per extra kilometre').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.km_extra_cost" class="{{ $input }}" placeholder="0,08"></span><x-input-error :messages="$errors->get('form.km_extra_cost')" /></label>
                        @else
                            <label class="{{ $label }} sm:col-span-2">{!! \App\Support\Unit::label(__('Final payment').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.final_payment" class="{{ $input }}" placeholder="{{ __('optional') }}"></span></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Interest rate') }} (% {{ __('p.a.') }})<input type="text" inputmode="decimal" wire:model="form.interest_rate" class="{{ $input }}" placeholder="{{ __('calculated from the term if empty') }}"><x-input-error :messages="$errors->get('form.interest_rate')" /></label>
                            <label class="{{ $label }} sm:col-span-2">{!! \App\Support\Unit::label(__('Debt according to the bank').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="form.balance" class="{{ $input }}" placeholder="{{ __('optional') }}"></span><x-input-error :messages="$errors->get('form.balance')" /></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('As of') }}<input type="date" wire:model="form.balance_on" class="{{ $input }}"><x-input-error :messages="$errors->get('form.balance_on')" /></label>
                        @endif
                    </div>
                    <details class="mt-4" @if ($form['payment_key'] !== '' || $form['contract_number'] !== '' || $form['cancel_by'] !== '' || $form['notes'] !== '' || $form['vehicle_id'] !== '') open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-indigo-600 dark:text-indigo-400">{{ __('More details (contract number, vehicle, debit, reminder)') }}</summary>
                        <div class="mt-3 grid gap-3 sm:grid-cols-6">
                            <label class="{{ $label }} sm:col-span-3">{{ __('Contract number') }}<input type="text" wire:model="form.contract_number" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-3">{{ __('Vehicle') }}
                                <select wire:model="form.vehicle_id" class="{{ $input }}">
                                    <option value="">–</option>
                                    @foreach ($vehicles as $vehicle)
                                        <option value="{{ $vehicle->id }}">{{ $vehicle->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="{{ $label }} sm:col-span-6">{{ __('Debit in the bank bookings') }}
                                <select wire:model="form.payment_key" class="{{ $input }}">
                                    <option value="">–</option>
                                    @if ($form['payment_key'] !== '' && ! collect($payees)->contains('key', $form['payment_key']))
                                        <option value="{{ $form['payment_key'] }}">{{ $form['payment_key'] }}</option>
                                    @endif
                                    @foreach ($payees as $payee)
                                        <option value="{{ $payee['key'] }}">{{ $payee['name'] }} · {{ $euro($payee['amount']) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="{{ $label }} sm:col-span-3">{{ __('Deadline to act (cancel, refinance)') }}<input type="date" wire:model="form.cancel_by" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-3">{{ __('Remind me … days before') }}<input type="number" min="0" max="365" wire:model="form.remind_days" class="{{ $input }}"><x-input-error :messages="$errors->get('form.remind_days')" /></label>
                            <label class="{{ $label }} sm:col-span-6">{{ __('Notes') }}<textarea wire:model="form.notes" rows="2" class="{{ $input }}"></textarea></label>
                        </div>
                    </details>
                    <div class="e11-actions mt-4 flex flex-wrap gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
                        @if ($editingId)
                            <button type="button" wire:click="delete({{ $editingId }})" @if ($undoQuestion = \App\Support\UndoDelete::question(\App\Models\Financing::find($editingId), __('Delete this contract?'))) wire:confirm="{{ $undoQuestion }}" @endif class="ms-auto text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>
                        @endif
                    </div>
                </form>
            @endif

            @if ($overview['hints'] !== [])
                <ul class="space-y-2">
                    @foreach ($overview['hints'] as $hint)
                        <li class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ $hint['icon'] }} {{ $hint['text'] }}</li>
                    @endforeach
                </ul>
            @endif

            {{-- Payments that look like instalments --}}
            @if ($candidates !== [] && ! $showForm)
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🔎 {{ __('Found in your bank bookings') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($candidates as $candidate)
                            <li wire:key="candidate-{{ $loop->index }}" class="flex flex-wrap items-center gap-2 py-3 text-sm">
                                <span class="w-full min-w-0 text-gray-900 sm:w-auto sm:flex-1 dark:text-gray-100">{{ $candidate['name'] }} <span class="text-gray-500 dark:text-gray-400">{{ $euro($candidate['amount']) }} / {{ __('month') }}</span></span>
                                @if ($candidate['match'])
                                    <button type="button" wire:click="linkPayment(@js($candidate['key']), {{ $candidate['match']->id }})" class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">🔗 {{ __('Belongs to :name', ['name' => $candidate['match']->name]) }}</button>
                                @endif
                                <button type="button" wire:click="adopt(@js($candidate['key']))" @class(['rounded-md px-3 py-1.5 text-xs font-medium', 'bg-indigo-600 text-white hover:bg-indigo-500' => ! $candidate['match'], 'text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700' => $candidate['match']])>+ {{ __('Add') }}</button>
                                <button type="button" wire:click="dismiss(@js($candidate['key']))" class="rounded-md px-2 py-1.5 text-xs text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">✕ {{ __('Not a loan') }}</button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if (count($overview['points']) > 1)
                <section class="{{ $card }}">
                    <h3 class="mb-3 font-semibold text-gray-900 dark:text-gray-100">{{ __('Your way to zero debt') }}</h3>
                    <x-line-chart :points="$overview['points']" :value-label="__('Debt left')" :height="180" falling-is-good />
                </section>
            @endif

            {{-- Contracts --}}
            @foreach ([['💳', __('Loans'), $overview['loans']], ['🔑', __('Leasing'), $overview['leasing']]] as [$icon, $heading, $group])
                @continue($group->isEmpty())
                <section class="space-y-3">
                    <h3 class="px-1 font-semibold text-gray-900 dark:text-gray-100">{{ $icon }} {{ $heading }}</h3>
                    @foreach ($group as $financing)
                        <article wire:key="financing-{{ $financing->id }}" class="overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800">
                            <button type="button" wire:click="toggle({{ $financing->id }})" aria-expanded="{{ $openId === $financing->id ? 'true' : 'false' }}" class="block w-full p-5 text-left hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                <span class="flex items-start justify-between gap-3">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $financing->icon() }} {{ $financing->name }}</span>
                                        <span class="mt-0.5 block text-sm text-gray-500 dark:text-gray-400">{{ collect([$financing->lender !== $financing->name ? $financing->lender : null, $financing->isLeasing() ? null : number_format($financing->effectiveRate(), 2, ',', '.').' %', $euro($financing->monthly_rate).' / '.__('month')])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <span class="shrink-0 text-right">
                                        <span class="block text-lg font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($financing->isLeasing() ? $financing->remainingPayments() : $financing->remainingDebt(), 0) }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $financing->isLeasing() ? __('instalments left') : __('Debt left') }}</span>
                                    </span>
                                </span>
                                <span class="mt-3 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $financing->progress() }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ __('Progress') }}"><span class="block h-full rounded-full bg-emerald-500" style="width: {{ $financing->progress() }}%"></span></span>
                                <span class="mt-1.5 flex justify-between gap-3 text-xs text-gray-500 dark:text-gray-400">
                                    <span>{{ number_format($financing->progress(), 0, ',', '.') }} % {{ $financing->isLeasing() ? __('of the term') : __('paid off') }}</span>
                                    <span>{{ $financing->endsOn() ? __('until :date', ['date' => $financing->endsOn()->translatedFormat('M Y')]).' · '.trans_choice(':count instalment|:count instalments', $financing->monthsLeft()) : __('no end in sight') }}</span>
                                </span>
                            </button>

                            @if ($openId === $financing->id && $open)
                                <div class="space-y-4 border-t border-gray-100 p-5 dark:border-gray-700">
                                    @if ($mileage = $open->mileage())
                                        <div class="rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-900/40">
                                            <p class="font-medium text-gray-900 dark:text-gray-100">🛣️ {{ __('Kilometres') }}</p>
                                            <dl class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                                                @foreach ([__('allowed until today') => $mileage['allowed'], __('driven') => $mileage['driven'], __('allowed in total') => $mileage['allowed_total'], __('expected at the end') => $mileage['projected']] as $term => $km)
                                                    <div><dt class="text-xs text-gray-500 dark:text-gray-400">{{ $term }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $km !== null ? number_format($km, 0, ',', '.').' km' : '–' }}</dd></div>
                                                @endforeach
                                            </dl>
                                            @if ($mileage['driven'] === null)
                                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Choose the vehicle in the contract; the odometer then comes from its log.') }}</p>
                                            @endif
                                        </div>
                                    @endif

                                    @unless ($open->isLeasing())
                                        <div class="rounded-xl bg-emerald-50 p-4 dark:bg-emerald-900/20">
                                            <p class="font-medium text-emerald-900 dark:text-emerald-100">💡 {{ __('What if I pay more?') }}</p>
                                            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                                <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Extra per month').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model.live.debounce.400ms="extraMonthly" class="{{ $input }}" placeholder="50"></span></label>
                                                <label class="{{ $label }}">{!! \App\Support\Unit::label(__('Once, now').' (€)') !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model.live.debounce.400ms="extraOnce" class="{{ $input }}" placeholder="1000"></span></label>
                                            </div>
                                            @if ($whatIf)
                                                <p class="mt-3 text-sm text-emerald-900 dark:text-emerald-100">{{ __('You save :interest interest and are finished :months months earlier (:date).', ['interest' => $euro($whatIf['interest']), 'months' => $whatIf['months'], 'date' => $whatIf['ends_on']?->translatedFormat('M Y') ?? '–']) }}</p>
                                                <p class="mt-1 text-xs text-emerald-800 dark:text-emerald-200">{{ __('The bank may charge an early repayment fee – look it up in the contract first.') }}</p>
                                            @endif
                                        </div>

                                        <div>
                                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Extra repayments') }}</p>
                                            @foreach ($open->extra_payments ?? [] as $index => $payment)
                                                <p wire:key="extra-{{ $open->id }}-{{ $index }}" class="mt-1 flex items-center gap-3 text-sm text-gray-700 dark:text-gray-300"><span>{{ \Illuminate\Support\Carbon::parse($payment['date'])->format('d.m.Y') }}</span><span class="tabular-nums">{{ $euro((float) $payment['amount']) }}</span><button type="button" wire:click="removeExtra({{ $open->id }}, {{ $index }})" class="text-xs text-red-600 hover:underline dark:text-red-400">{{ __('Remove') }}</button></p>
                                            @endforeach
                                            <form wire:submit="addExtra({{ $open->id }})" class="mt-2 flex flex-wrap items-end gap-2">
                                                <input type="date" wire:model="extra.date" class="{{ $input }} !w-40" aria-label="{{ __('Date') }}">
                                                <input type="text" inputmode="decimal" wire:model="extra.amount" placeholder="{{ __('Amount (€)') }}" class="{{ $input }} !w-32" aria-label="{{ __('Amount (€)') }}">
                                                <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
                                            </form>
                                            <x-input-error :messages="array_merge($errors->get('extra.date'), $errors->get('extra.amount'))" />
                                        </div>

                                        @if ($open->schedule()->years() !== [])
                                            <details>
                                                <summary class="cursor-pointer text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Repayment plan') }}</summary>
                                                <div class="mt-2 overflow-x-auto">
                                                    <table class="w-full text-sm">
                                                        <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 text-left font-medium">{{ __('Year') }}</th><th class="py-1 text-right font-medium">{{ __('Paid') }}</th><th class="py-1 text-right font-medium">{{ __('Interest') }}</th><th class="py-1 text-right font-medium">{{ __('Debt left') }}</th></tr></thead>
                                                        <tbody class="tabular-nums text-gray-700 dark:text-gray-300">
                                                            @foreach ($open->schedule()->years() as $year)
                                                                <tr @class(['border-t border-gray-100 dark:border-gray-700', 'font-semibold' => $year['year'] === now()->year])><td class="py-1">{{ $year['year'] }}</td><td class="py-1 text-right">{{ $euro($year['payments']) }}</td><td class="py-1 text-right">{{ $euro($year['interest']) }}</td><td class="py-1 text-right">{{ $euro($year['balance']) }}</td></tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </details>
                                        @endif
                                    @endunless

                                    @if ($open->contract_number || $open->cancel_by || $open->notes || $open->vehicle)
                                        <dl class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                            @if ($open->contract_number)<div><dt class="inline text-gray-500 dark:text-gray-400">{{ __('Contract number') }}:</dt> <dd class="inline">{{ $open->contract_number }}</dd></div>@endif
                                            @if ($open->vehicle)<div><dt class="inline text-gray-500 dark:text-gray-400">{{ __('Vehicle') }}:</dt> <dd class="inline"><a href="{{ route('vehicles.show', $open->vehicle) }}" wire:navigate class="text-indigo-600 hover:underline dark:text-indigo-400">{{ $open->vehicle->name }}</a></dd></div>@endif
                                            @if ($open->cancel_by)<div><dt class="inline text-gray-500 dark:text-gray-400">{{ __('Deadline to act (cancel, refinance)') }}:</dt> <dd class="inline">{{ $open->cancel_by->format('d.m.Y') }}</dd></div>@endif
                                            @if ($open->notes)<div class="whitespace-pre-line">{{ $open->notes }}</div>@endif
                                        </dl>
                                    @endif

                                    <livewire:documents-panel type="financing" :id="$open->id" :wire:key="'documents-financing-'.$open->id" />

                                    <div class="flex flex-wrap gap-2">
                                        <x-secondary-button type="button" wire:click="edit({{ $open->id }})">✏️ {{ __('Edit') }}</x-secondary-button>
                                        <x-secondary-button type="button" wire:click="close({{ $open->id }})">✅ {{ $open->isLeasing() ? __('Handed back / ended') : __('Paid off') }}</x-secondary-button>
                                    </div>
                                </div>
                            @endif
                        </article>
                    @endforeach
                </section>
            @endforeach

            @if ($overview['property'] !== [])
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🏠 {{ __('Property loans') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @foreach ($overview['property'] as $row)
                            <li><a href="{{ $row['url'] }}" wire:navigate class="flex items-center justify-between gap-3 py-2.5 hover:underline">
                                <span class="min-w-0"><span class="block text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ collect([$row['lender'], $row['kind'], number_format($row['rate'], 2, ',', '.').' %', $euro($row['monthly']).' / '.__('month'), $row['ends_on'] ? __('until :date', ['date' => $row['ends_on']->translatedFormat('M Y')]) : null])->filter()->implode(' · ') }}</span></span>
                                <span class="shrink-0 font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['debt'], 0) }}</span>
                            </a></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($overview['closed']->isNotEmpty())
                <details class="{{ $card }}">
                    <summary class="cursor-pointer font-semibold text-gray-900 dark:text-gray-100">✅ {{ __('Completed contracts') }} ({{ $overview['closed']->count() }})</summary>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @foreach ($overview['closed'] as $financing)
                            <li wire:key="closed-{{ $financing->id }}" class="flex flex-wrap items-center gap-3 py-2 text-gray-700 dark:text-gray-300"><span class="min-w-0 flex-1">{{ $financing->icon() }} {{ $financing->name }} <span class="text-xs text-gray-500 dark:text-gray-400">{{ $financing->closed_on->format('d.m.Y') }}</span></span><button type="button" wire:click="close({{ $financing->id }})" class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Open again') }}</button><button type="button" wire:click="delete({{ $financing->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question(\App\Models\Financing::find($financing->id), __('Delete this contract?'))) wire:confirm="{{ $undoQuestion }}" @endif class="text-xs text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button></li>
                        @endforeach
                    </ul>
                </details>
            @endif

            @if ($overview['loans']->isEmpty() && $overview['leasing']->isEmpty() && ! $showForm)
                <section class="{{ $card }} text-center">
                    <p class="text-gray-800 dark:text-gray-200">{{ __('No loans or leasing contracts yet.') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Add one and you see the debt left, the interest still to come, the last instalment and what an extra repayment saves.') }}</p>
                    <div class="mt-4 flex flex-wrap justify-center gap-2">
                        <x-primary-button type="button" wire:click="start('car')">🚗 {{ __('Add a loan') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="start('leasing')">🔑 {{ __('Add leasing') }}</x-secondary-button>
                    </div>
                </section>
            @endif

            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Calculated from your entries; the bank’s repayment plan is binding. Leasing is not counted as debt in the net worth because the object is not yours.') }}</p>
        </div>
    </div>
</div>
