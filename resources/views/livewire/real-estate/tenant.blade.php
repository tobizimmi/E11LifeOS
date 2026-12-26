<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\RentHistory;
use App\Support\RealEstate\RentIncrease;
use App\Support\RealEstate\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The file of one tenant: rent and its changes, notice and move-out, deposit, documents and
 * everything that has happened.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $tenantId;

    /** @var array<string, mixed>|null */
    public ?array $increase = null;

    /** @var array{received_on: string, by: string, move_out_on: string, new_address: string}|null */
    public ?array $notice = null;

    /** @var array<string, mixed>|null */
    public ?array $deposit = null;

    /** @var array<int, string> */
    public array $consented = [];

    public function mount(int $tenant): void
    {
        $this->resolveHousehold();
        $this->tenantId = $tenant;
        $this->tenant();
        $advance = request()->query('advance');

        // From the utility statement: a new advance payment.
        if (is_numeric($advance) && $advance > 0 && $advance <= 100000) {
            $this->newIncrease();
            $this->increase = ['kind' => RealEstateRentChange::ADVANCE, 'advance' => number_format((float) $advance, 2, ',', '')] + ($this->increase ?? []);
        }
    }

    private function tenant(): RealEstateTenant
    {
        $tenant = RealEstateTenant::with(['realEstate.owners', 'rentChanges', 'depositSettlement', 'rentedUnit', 'handovers'])->find($this->tenantId) ?? abort(404);
        abort_unless(RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereKey($tenant->real_estate_id)->exists(), 404);

        return $tenant;
    }

    private function change(int $id): RealEstateRentChange
    {
        return $this->tenant()->rentChanges()->find($id) ?? abort(404);
    }

    private static function number(mixed $value): ?string
    {
        $value = str_replace(['€', ' '], '', trim((string) $value));

        if ($value === '') {
            return null;
        }

        return str_contains($value, ',') ? str_replace(['.', ','], ['', '.'], $value) : (preg_match('/^\d{1,3}(\.\d{3})+$/', $value) ? str_replace('.', '', $value) : $value);
    }

    // ── Rent ─────────────────────────────────────────────────────────────

    public function newIncrease(): void
    {
        $tenant = $this->tenant();
        $this->resetValidation();
        $this->increase = [
            'kind' => $tenant->rent_adjustment === 'graduated' ? RealEstateRentChange::GRADUATED : ($tenant->rent_adjustment === 'index' ? RealEstateRentChange::AGREEMENT : RealEstateRentChange::COMPARISON),
            'declared_on' => today()->toDateString(), 'local_rent' => $tenant->realEstate->local_rent ? AmountInput::format($tenant->realEstate->local_rent) : '', 'reason' => 'rent_index', 'reason_text' => '',
            'costs' => '', 'maintenance' => '', 'subsidies' => '', 'whole_house' => false, 'simplified' => false, 'announced' => true, 'measure' => '',
            'effective_on' => '', 'cold_rent' => '', 'advance' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function increaseInput(): array
    {
        $input = $this->increase ?? [];

        foreach (['local_rent', 'costs', 'maintenance', 'subsidies', 'cold_rent', 'advance'] as $field) {
            $input[$field] = self::number($input[$field] ?? '');
        }

        return array_map(fn ($value) => $value === '' ? null : $value, $input);
    }

    public function saveIncrease(): void
    {
        abort_if($this->increase === null, 422);
        $this->resetValidation();
        $input = Validator::make($this->increaseInput(), RentIncrease::rules(), [], ['local_rent' => __('Local rent per m²'), 'costs' => __('Costs'), 'cold_rent' => __('New cold rent'), 'advance' => __('New advance payment'), 'declared_on' => __('Tenant receives the letter on')])->validate();
        $result = RentIncrease::calculate($this->tenant(), $input);

        if (! $result['allowed']) {
            $this->addError('increase', $result['problems'][0] ?? __('Enter the new rent.'));

            return;
        }

        RentIncrease::save($this->tenant(), $input);
        $this->increase = null;
        $this->dispatch('toast', message: $result['kind'] === RealEstateRentChange::COMPARISON ? __('Saved. Print the letter and note the answer here.') : __('Saved. The new rent applies from :date.', ['date' => $result['effective_on']->format('d.m.Y')]));
    }

    public function answer(int $id, bool $accepted): void
    {
        $value = self::number($this->consented[$id] ?? '');
        RentIncrease::answer($this->change($id), $accepted, is_numeric($value) ? (float) $value : null);
        unset($this->consented[$id]);
    }

    public function removeChange(int $id): void
    {
        RentHistory::remove($this->change($id));
    }

    // ── Notice and move-out ──────────────────────────────────────────────

    public function newNotice(): void
    {
        $tenant = $this->tenant();
        $this->resetValidation();
        $this->notice = ['received_on' => ($tenant->notice_received_on ?? today())->toDateString(), 'by' => $tenant->notice_by ?? 'tenant', 'move_out_on' => (string) $tenant->move_out_on?->toDateString(), 'new_address' => (string) $tenant->new_address];
    }

    public function saveNotice(): void
    {
        $data = $this->validate(Tenancy::noticeRules($this->tenant(), 'notice.'), attributes: ['notice.received_on' => __('Received on'), 'notice.move_out_on' => __('Lease ends on')])['notice'];
        Tenancy::giveNotice($this->tenant(), $data);
        $this->notice = null;
    }

    public function withdrawNotice(): void
    {
        Tenancy::withdrawNotice($this->tenant());
        $this->notice = null;
    }

    // ── Deposit ──────────────────────────────────────────────────────────

    public function editDeposit(): void
    {
        $tenant = $this->tenant();
        $settlement = $tenant->depositSettlement;
        $number = fn (float $value) => $value == 0 ? '' : str_replace('.', ',', (string) $value);
        $this->resetValidation();
        $this->deposit = [
            'settled_on' => ($settlement?->settled_on ?? today())->toDateString(),
            'deposit' => $number($settlement?->deposit ?? $tenant->deposit) ?: '0',
            'interest' => $number($settlement?->interest ?? 0),
            'retained' => $number($settlement?->retained ?? 0),
            'paid_out_on' => (string) $settlement?->paid_out_on?->toDateString(),
            'notes' => (string) $settlement?->notes,
            'deductions' => array_map(fn (array $row) => ['label' => $row['label'], 'amount' => $number((float) $row['amount'])], $settlement?->deductions ?? []),
        ];
    }

    public function addDeduction(string $label = '', string $amount = ''): void
    {
        $this->deposit['deductions'][] = ['label' => $label, 'amount' => $amount];
    }

    public function removeDeduction(int $index): void
    {
        unset($this->deposit['deductions'][$index]);
        $this->deposit['deductions'] = array_values($this->deposit['deductions']);
    }

    public function saveDeposit(): void
    {
        abort_if($this->deposit === null, 422);

        foreach (['deposit', 'interest', 'retained'] as $field) {
            $this->deposit[$field] = (string) self::number($this->deposit[$field] ?? '');
        }

        foreach ($this->deposit['deductions'] as $index => $row) {
            $this->deposit['deductions'][$index]['amount'] = (string) self::number($row['amount']);
        }

        $data = $this->validate(Tenancy::depositRules('deposit.'), attributes: ['deposit.deposit' => __('Deposit'), 'deposit.deductions.*.label' => __('What for'), 'deposit.deductions.*.amount' => __('Amount (€)')])['deposit'];
        Tenancy::settleDeposit($this->tenant(), array_map(fn ($value) => $value === '' ? null : $value, $data));
        $this->deposit = null;
    }

    public function with(): array
    {
        $tenant = $this->tenant();
        $preview = null;

        if ($this->increase !== null) {
            $input = $this->increaseInput();
            $preview = Validator::make($input, RentIncrease::rules())->passes() ? RentIncrease::calculate($tenant, $input) : null;
        }

        $noticeEnd = null;

        if ($this->notice !== null && $this->notice['by'] !== 'agreement' && Validator::make(['date' => $this->notice['received_on']], ['date' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01']])->passes()) {
            $noticeEnd = Tenancy::noticeEnd($tenant, Carbon::parse($this->notice['received_on']), $this->notice['by']);
        }

        return [
            'tenant' => $tenant,
            'realEstate' => $tenant->realEstate,
            'today' => $tenant->rentOn(today()->max($tenant->move_in_on)),
            'arrears' => Tenancy::arrears($tenant),
            'checklist' => Tenancy::checklist($tenant),
            'timeline' => Tenancy::timeline($tenant),
            'preview' => $preview,
            'noticeEnd' => $noticeEnd,
            'kinds' => collect(RealEstateRentChange::kindLabels())->only(RentIncrease::kinds())->all(),
            'allKinds' => RealEstateRentChange::kindLabels(),
            'statuses' => RealEstateRentChange::statusLabels(),
            'reasons' => RentIncrease::reasonLabels(),
            'noticeBy' => RealEstateTenant::noticeByLabels(),
            'nextTenant' => Tenancy::nextTenant($tenant),
        ];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
    $rentalUrl = fn (array $query = []) => route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'rental'] + $query);
    $left = $tenant->move_out_on?->lt(today()) ?? false;
    $sentence = match (true) {
        $left => __('Lived here from :from to :until.', ['from' => $tenant->move_in_on->format('d.m.Y'), 'until' => $tenant->move_out_on->format('d.m.Y')]),
        $tenant->move_out_on !== null => __('Moves out on :date.', ['date' => $tenant->move_out_on->format('d.m.Y')]),
        $tenant->move_in_on->isFuture() => __('Moves in on :date.', ['date' => $tenant->move_in_on->format('d.m.Y')]),
        default => __('Lives here since :date.', ['date' => $tenant->move_in_on->format('d.m.Y')]),
    };
    $kind = $increase['kind'] ?? '';
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="$tenant->name" :back="[$rentalUrl(), $realEstate->name]" :subtitle="$tenant->unit" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <x-detail-head :value="$euro($today['cold'] + $today['advance'])" :note="__('per month')" :sentence="$sentence" :sentence-tone="null"
                :facts="[__('Cold rent') => $euro($today['cold']), __('Advance payment') => $euro($today['advance']), __('Deposit') => $euro($tenant->deposit), __('Still open') => $arrears > 0 ? $euro($arrears) : __('nothing')]">
                @if (! $left && $increase === null)
                    <x-slot name="actions"><x-primary-button type="button" wire:click="newIncrease">{{ __('Change rent') }}</x-primary-button></x-slot>
                @endif
                <x-slot name="more">
                    <x-more-item icon="document-text" :href="route('real-estate.lease', $tenant)" target="_blank">{{ __('Lease (PDF)') }}</x-more-item>
                    <x-more-item icon="home" :href="route('real-estate.housing-confirmation', $tenant)" target="_blank">{{ __('Confirmation of the move-in (PDF)') }}</x-more-item>
                    @unless ($left)<x-more-item icon="truck" wire:click="newNotice">{{ $tenant->move_out_on ? __('Change the move-out') : __('Enter a notice') }}</x-more-item>@endunless
                    @if ($arrears > 0)<x-more-item icon="banknotes" :href="$rentalUrl(['rental' => 'rent'])">{{ __('Open rent') }}</x-more-item>@endif
                    <x-more-item icon="pencil" :href="$rentalUrl(['tenant' => $tenant->id])">{{ __('Edit tenant') }}</x-more-item>
                </x-slot>
                @if ($tenant->email || $tenant->phone)
                    <p class="mt-3 flex flex-wrap gap-x-5 text-sm">
                        @if ($tenant->phone)<a href="tel:{{ preg_replace('/[^+0-9]/', '', $tenant->phone) }}" class="{{ $textLink }}">{{ $tenant->phone }}</a>@endif
                        @if ($tenant->email)<a href="mailto:{{ $tenant->email }}" class="{{ $textLink }}">{{ $tenant->email }}</a>@endif
                    </p>
                @endif
            </x-detail-head>

            {{-- ── Notice ─────────────────────────────────────────── --}}
            @if ($notice !== null)
                <form wire:submit="saveNotice" class="{{ $card }} space-y-4 p-5">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Enter a notice') }}</h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <x-input-label for="notice-by" :value="__('Who ends the lease?')" />
                            <select id="notice-by" wire:model.live="notice.by" class="{{ $input }}">@foreach ($noticeBy as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        </div>
                        <div>
                            <x-input-label for="notice-received" :value="$notice['by'] === 'agreement' ? __('Agreed on') : __('Received on')" />
                            <input id="notice-received" type="date" wire:model.live="notice.received_on" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('notice.received_on')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="notice-end" :value="__('Lease ends on')" />
                            <input id="notice-end" type="date" wire:model="notice.move_out_on" class="{{ $input }}" @required($notice['by'] === 'agreement')>
                            <x-input-error :messages="$errors->get('notice.move_out_on')" class="mt-1" />
                            @if ($noticeEnd)
                                <p class="mt-1 {{ $muted }}">{{ __('By law: :date', ['date' => $noticeEnd->format('d.m.Y')]) }} <button type="button" wire:click="$set('notice.move_out_on', '{{ $noticeEnd->toDateString() }}')" class="{{ $textLink }} ms-1">{{ __('Use this day') }}</button></p>
                            @endif
                        </div>
                        <div>
                            <x-input-label for="notice-address" :value="__('New address (if known)')" />
                            <input id="notice-address" wire:model="notice.new_address" class="{{ $input }}">
                        </div>
                    </div>
                    @if ($notice['by'] === 'landlord')<p class="{{ $muted }}">{{ __('As a landlord you need a legal reason and have to give notice in writing with your signature (§§ 568, 573 BGB).') }}</p>@endif
                    <div class="flex flex-wrap items-center gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="$set('notice', null)">{{ __('Cancel') }}</x-secondary-button>
                        @if ($tenant->move_out_on)<button type="button" wire:click="withdrawNotice" class="ms-auto min-h-11 text-sm text-red-600 hover:underline dark:text-red-400">{{ __('The tenant stays') }}</button>@endif
                    </div>
                </form>
            @endif

            @if ($checklist !== [])
                <section class="{{ $card }} p-5" aria-labelledby="checklist-heading">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="checklist-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Until the flat is let again') }}</h3>
                        <span class="{{ $muted }}">{{ __(':done of :total done', ['done' => collect($checklist)->where('done', true)->count(), 'total' => count($checklist)]) }}</span>
                    </div>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($checklist as $step)
                            <li wire:key="step-{{ $step['key'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                <x-icon :name="$step['done'] ? 'check-circle' : 'clock'" class="size-5 shrink-0 {{ $step['done'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-gray-400' }}" />
                                <div class="min-w-0 flex-1 basis-40">
                                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $step['label'] }}</p>
                                    @if ($step['hint'])<p class="{{ $muted }}">{{ $step['hint'] }}</p>@endif
                                </div>
                                @if (! $step['done'])
                                    @switch($step['key'])
                                        @case('handover') <a href="{{ $rentalUrl(['rental' => 'handovers', 'handover' => $tenant->id]) }}" wire:navigate class="{{ $textLink }}">{{ __('Write protocol') }}</a> @break
                                        @case('address') <button type="button" wire:click="newNotice" class="{{ $textLink }}">{{ __('Enter') }}</button> @break
                                        @case('statement') <a href="{{ $rentalUrl(['rental' => 'utilities', 'rent_year' => $tenant->move_out_on->year]) }}" wire:navigate class="{{ $textLink }}">{{ __('To the statement') }}</a> @break
                                        @case('deposit') <button type="button" wire:click="editDeposit" class="{{ $textLink }}">{{ __('Settle') }}</button> @break
                                        @case('next') <a href="{{ $rentalUrl(['rental' => 'applicants']) }}" wire:navigate class="{{ $textLink }}">{{ __('Applicants') }}</a> @break
                                    @endswitch
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="mt-2 flex flex-wrap gap-x-5">
                        @if ($tenant->notice_received_on && $tenant->notice_by !== 'landlord')<a href="{{ route('real-estate.notice-pdf', $tenant) }}" target="_blank" class="{{ $textLink }}">{{ __('Confirm the notice (PDF)') }}</a>@endif
                        @if ($nextTenant)<a href="{{ route('real-estate.tenant', $nextTenant) }}" wire:navigate class="{{ $textLink }}">{{ __('Next tenant: :name', ['name' => $nextTenant->name]) }}</a>@endif
                    </div>
                </section>
            @endif

            {{-- ── Rent ───────────────────────────────────────────── --}}
            @if ($increase !== null)
                <form wire:submit="saveIncrease" class="{{ $card }} space-y-4 p-5">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Change rent') }}</h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <x-input-label for="increase-kind" :value="__('Why does the rent change?')" />
                            <select id="increase-kind" wire:model.live="increase.kind" class="{{ $input }}">@foreach ($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        </div>
                        <div>
                            <x-input-label for="increase-declared" :value="in_array($kind, ['graduated', 'agreement'], true) ? __('Agreed on') : __('Tenant receives the letter on')" />
                            <input id="increase-declared" type="date" wire:model.live="increase.declared_on" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('declared_on')" class="mt-1" />
                        </div>
                        @if ($kind === 'comparison')
                            <div>
                                <x-input-label for="increase-local" :value="__('Local rent per m² (cold, €)')" />
                                <input id="increase-local" inputmode="decimal" wire:model.live.debounce.400ms="increase.local_rent" placeholder="11,50" class="{{ $input }}">
                                <x-input-error :messages="$errors->get('local_rent')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label for="increase-reason" :value="__('Where is the number from?')" />
                                <select id="increase-reason" wire:model.live="increase.reason" class="{{ $input }}">@foreach ($reasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label for="increase-reason-text" :value="__('Reason for the letter')" />
                                <textarea id="increase-reason-text" rows="3" wire:model.blur="increase.reason_text" class="{{ $input }}" placeholder="{{ __('e.g. rent index 2026, built 1970, 60 to 80 m², medium location: 10.20 to 12.80 €') }}"></textarea>
                            </div>
                        @elseif ($kind === 'modernisation')
                            <div>
                                <x-input-label unit for="increase-costs" :value="__('Costs (€)')" />
                                <span class="e11-unit" data-unit="€"><input id="increase-costs" inputmode="decimal" wire:model.live.debounce.400ms="increase.costs" class="{{ $input }}"></span>
                                <x-input-error :messages="$errors->get('costs')" class="mt-1" />
                            </div>
                            @unless ($increase['simplified'])
                                <div>
                                    <x-input-label unit for="increase-maintenance" :value="__('Of which maintenance (€)')" />
                                    <span class="e11-unit" data-unit="€"><input id="increase-maintenance" inputmode="decimal" wire:model.live.debounce.400ms="increase.maintenance" class="{{ $input }}"></span>
                                </div>
                            @endunless
                            <div>
                                <x-input-label unit for="increase-subsidies" :value="__('Subsidies (€)')" />
                                <span class="e11-unit" data-unit="€"><input id="increase-subsidies" inputmode="decimal" wire:model.live.debounce.400ms="increase.subsidies" class="{{ $input }}"></span>
                            </div>
                            <div class="space-y-1 sm:col-span-2">
                                @foreach (['whole_house' => __('These are the costs of the whole house (split by living area)'), 'announced' => __('Announced at least three months before the work'), 'simplified' => __('Simplified procedure (up to 10,000 € per flat, 30 % off for maintenance)')] as $field => $label)
                                    <label class="flex min-h-11 items-center gap-3 text-sm text-gray-900 dark:text-gray-100"><input type="checkbox" wire:model.live="increase.{{ $field }}" class="size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ $label }}</label>
                                @endforeach
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label for="increase-measure" :value="__('What was done and why does it improve the flat?')" />
                                <textarea id="increase-measure" rows="3" wire:model.blur="increase.measure" class="{{ $input }}"></textarea>
                            </div>
                        @else
                            <div>
                                <x-input-label for="increase-effective" :value="__('Applies from')" />
                                <input id="increase-effective" type="date" wire:model.live="increase.effective_on" class="{{ $input }}">
                            </div>
                        @endif
                        @if ($kind !== 'advance')
                            <div>
                                <x-input-label unit for="increase-cold" :value="in_array($kind, ['comparison', 'modernisation'], true) ? __('Ask for less (cold rent, optional)') : __('New cold rent (€)')" />
                                <span class="e11-unit" data-unit="€"><input id="increase-cold" inputmode="decimal" wire:model.live.debounce.400ms="increase.cold_rent" class="{{ $input }}"></span>
                                <x-input-error :messages="$errors->get('cold_rent')" class="mt-1" />
                            </div>
                        @endif
                        @if (in_array($kind, ['advance', 'agreement'], true))
                            <div>
                                <x-input-label unit for="increase-advance" :value="__('New advance payment (€)')" />
                                <span class="e11-unit" data-unit="€"><input id="increase-advance" inputmode="decimal" wire:model.live.debounce.400ms="increase.advance" class="{{ $input }}"></span>
                                <x-input-error :messages="$errors->get('advance')" class="mt-1" />
                            </div>
                        @endif
                    </div>

                    @if ($preview)
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40" aria-live="polite">
                            @if ($preview['new'] !== null)
                                <p class="text-xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">
                                    @if ($kind === 'advance') {{ $euro($preview['old_advance']) }} → {{ $euro($preview['new_advance']) }}
                                    @else {{ $euro($preview['old']) }} → {{ $euro($preview['new']) }} <span class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ $preview['increase'] >= 0 ? '+' : '−' }}{{ number_format(abs((float) $preview['percent']), 1, ',', '.') }} %</span> @endif
                                </p>
                                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                                    {{ __('applies from :date', ['date' => $preview['effective_on']->format('d.m.Y')]) }}@if ($preview['consent_until']) · {{ __('consent until :date', ['date' => $preview['consent_until']->format('d.m.Y')]) }}@endif
                                </p>
                            @endif
                            @if ($preview['steps'] !== [])
                                <dl class="mt-3 space-y-1 text-sm">
                                    @foreach ($preview['steps'] as $step)<div class="flex justify-between gap-4"><dt class="text-gray-500 dark:text-gray-400">{{ $step['label'] }}</dt><dd class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $step['value'] }}</dd></div>@endforeach
                                </dl>
                            @endif
                            @foreach ($preview['problems'] as $problem)<p class="mt-2 text-sm text-red-700 dark:text-red-300">{{ $problem }}</p>@endforeach
                            @foreach ($preview['notes'] as $note)<p class="mt-2 {{ $muted }}">{{ $note }}</p>@endforeach
                        </div>
                    @endif
                    <x-input-error :messages="$errors->get('increase')" />
                    <div class="e11-actions flex flex-wrap items-center gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="$set('increase', null)">{{ __('Cancel') }}</x-secondary-button>
                    </div>
                    <p class="{{ $muted }}">{{ __('A help for calculating, not legal advice. An increase after a new heating (§ 559e BGB) is not included.') }}</p>
                </form>
            @endif

            @if ($tenant->rentChanges->isNotEmpty())
                <section class="{{ $card }} p-5" aria-labelledby="rent-heading">
                    <h3 id="rent-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Rent so far') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($tenant->rentChanges->reverse() as $change)
                            <li wire:key="change-{{ $change->id }}" class="py-3">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ __('from :date', ['date' => $change->effective_on->format('d.m.Y')]) }} <span class="text-gray-500 dark:text-gray-400">· {{ $allKinds[$change->kind] ?? $change->kind }}</span></p>
                                    <p class="font-medium tabular-nums text-gray-900 dark:text-gray-100">@if ($change->changesColdRent()){{ $euro($change->old_cold_rent) }} → {{ $euro($change->new_cold_rent) }}@else{{ __('Advance') }} {{ $euro($change->old_advance) }} → {{ $euro($change->new_advance) }}@endif</p>
                                </div>
                                @if ($change->status !== 'accepted')
                                    <p class="mt-1 text-sm {{ $change->status === 'requested' ? 'text-amber-700 dark:text-amber-300' : 'text-gray-500 dark:text-gray-400' }}">
                                        {{ $statuses[$change->status] }}@if ($change->status === 'requested' && $change->consent_until) · {{ __('until :date', ['date' => $change->consent_until->format('d.m.Y')]) }}, {{ __('sue by :date at the latest', ['date' => $change->lawsuit_until?->format('d.m.Y')]) }}@endif
                                    </p>
                                @endif
                                <div class="mt-1 flex flex-wrap items-center gap-x-5">
                                    @if ($change->status === 'requested')
                                        <button type="button" wire:click="answer({{ $change->id }}, true)" class="{{ $textLink }}">{{ __('Tenant agrees') }}</button>
                                        <label class="flex items-center gap-2 {{ $muted }}">{{ __('only up to') }} <input inputmode="decimal" wire:model="consented.{{ $change->id }}" placeholder="{{ number_format($change->new_cold_rent, 2, ',', '') }}" class="min-h-11 w-28 rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"></label>
                                        <button type="button" wire:click="answer({{ $change->id }}, false)" class="{{ $textLink }}">{{ __('Tenant refuses') }}</button>
                                    @endif
                                    @if ($change->kind !== 'index')<a href="{{ route('real-estate.rent-change-pdf', $change) }}" target="_blank" class="{{ $textLink }}">{{ __('Letter (PDF)') }}</a>@endif
                                    <button type="button" wire:click="removeChange({{ $change->id }})" wire:confirm="{{ __('Take this change back?') }}" class="ms-auto min-h-11 text-sm text-gray-500 hover:text-red-600 dark:text-gray-400">{{ __('Take back') }}</button>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- ── Deposit ────────────────────────────────────────── --}}
            @if ($tenant->deposit > 0 || $tenant->depositSettlement || $deposit !== null)
                <section class="{{ $card }} p-5" aria-labelledby="deposit-heading">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="deposit-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Deposit') }}</h3>
                        @if ($deposit === null && ($tenant->move_out_on || $tenant->depositSettlement))<button type="button" wire:click="editDeposit" class="{{ $textLink }}">{{ $tenant->depositSettlement ? __('Edit') : __('Settle') }}</button>@endif
                    </div>
                    @if ($deposit !== null)
                        <form wire:submit="saveDeposit" class="mt-3 space-y-4">
                            <div class="grid gap-3 sm:grid-cols-3">
                                <div>
                                    <x-input-label unit for="deposit-amount" :value="__('Deposit received (€)')" />
                                    <span class="e11-unit" data-unit="€"><input id="deposit-amount" inputmode="decimal" wire:model="deposit.deposit" class="{{ $input }}"></span>
                                    <x-input-error :messages="$errors->get('deposit.deposit')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label unit for="deposit-interest" :value="__('Interest (€)')" />
                                    <span class="e11-unit" data-unit="€"><input id="deposit-interest" inputmode="decimal" wire:model="deposit.interest" class="{{ $input }}"></span>
                                    <x-input-error :messages="$errors->get('deposit.interest')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label unit for="deposit-retained" :value="__('Kept for the utility statement (€)')" />
                                    <span class="e11-unit" data-unit="€"><input id="deposit-retained" inputmode="decimal" wire:model="deposit.retained" class="{{ $input }}"></span>
                                    <x-input-error :messages="$errors->get('deposit.retained')" class="mt-1" />
                                </div>
                            </div>
                            <fieldset>
                                <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Deductions') }}</legend>
                                @foreach ($deposit['deductions'] as $index => $row)
                                    <div wire:key="deduction-{{ $index }}" class="mt-2 flex items-start gap-2">
                                        <input wire:model="deposit.deductions.{{ $index }}.label" placeholder="{{ __('What for, e.g. repair of the door') }}" aria-label="{{ __('What for') }}" class="{{ $input }} mt-0 min-w-0 flex-1">
                                        <input inputmode="decimal" wire:model="deposit.deductions.{{ $index }}.amount" placeholder="0,00" aria-label="{{ __('Amount (€)') }}" class="{{ $input }} mt-0 w-28">
                                        <button type="button" wire:click="removeDeduction({{ $index }})" class="flex size-11 shrink-0 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}">×</button>
                                    </div>
                                @endforeach
                                <x-input-error :messages="\Illuminate\Support\Arr::flatten($errors->get('deposit.deductions.*'))" class="mt-1" />
                                <div class="flex flex-wrap gap-x-5">
                                    <button type="button" wire:click="addDeduction" class="{{ $textLink }}">{{ __('Add deduction') }}</button>
                                    @if ($arrears > 0)<button type="button" wire:click="addDeduction('{{ __('Open rent') }}', '{{ number_format($arrears, 2, ',', '') }}')" class="{{ $textLink }}">{{ __('Open rent') }}: {{ $euro($arrears) }}</button>@endif
                                </div>
                            </fieldset>
                            <div class="grid gap-3 sm:grid-cols-3">
                                <div><x-input-label for="deposit-settled" :value="__('Date of the letter')" /><input id="deposit-settled" type="date" wire:model="deposit.settled_on" class="{{ $input }}"><x-input-error :messages="$errors->get('deposit.settled_on')" class="mt-1" /></div>
                                <div><x-input-label for="deposit-paid" :value="__('Paid back on')" /><input id="deposit-paid" type="date" wire:model="deposit.paid_out_on" class="{{ $input }}"></div>
                                <div class="sm:col-span-3"><x-input-label for="deposit-notes" :value="__('Note in the letter')" /><textarea id="deposit-notes" rows="2" wire:model="deposit.notes" class="{{ $input }}"></textarea></div>
                            </div>
                            <div class="e11-actions flex gap-2"><x-primary-button>{{ __('Save') }}</x-primary-button><x-secondary-button type="button" wire:click="$set('deposit', null)">{{ __('Cancel') }}</x-secondary-button></div>
                        </form>
                    @elseif ($settlement = $tenant->depositSettlement)
                        <dl class="mt-2 space-y-1 text-sm">
                            <div class="flex justify-between gap-4"><dt class="text-gray-500 dark:text-gray-400">{{ __('Deposit') }}{{ $settlement->interest > 0 ? ' + '.__('interest on it') : '' }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($settlement->deposit + $settlement->interest) }}</dd></div>
                            @foreach ($settlement->deductions ?? [] as $row)<div class="flex justify-between gap-4"><dt class="text-gray-500 dark:text-gray-400">{{ $row['label'] }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">− {{ $euro($row['amount']) }}</dd></div>@endforeach
                            @if ($settlement->retained > 0)<div class="flex justify-between gap-4"><dt class="text-gray-500 dark:text-gray-400">{{ __('Kept for the utility statement') }}</dt><dd class="tabular-nums text-gray-900 dark:text-gray-100">− {{ $euro($settlement->retained) }}</dd></div>@endif
                            <div class="flex justify-between gap-4 border-t border-gray-100 pt-2 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ $settlement->payout() >= 0 ? __('Goes back to the tenant') : __('Tenant still has to pay') }}</dt><dd class="tabular-nums">{{ $euro(abs($settlement->payout())) }}</dd></div>
                        </dl>
                        <p class="mt-2 flex flex-wrap items-center gap-x-5">
                            <span class="{{ $muted }}">{{ $settlement->paid_out_on ? __('Paid back on :date', ['date' => $settlement->paid_out_on->format('d.m.Y')]) : __('Not paid back yet') }}</span>
                            <a href="{{ route('real-estate.deposit-pdf', $tenant) }}" target="_blank" class="{{ $textLink }}">{{ __('Letter (PDF)') }}</a>
                        </p>
                    @else
                        <p class="mt-1 {{ $muted }}">{{ $euro($tenant->deposit) }} · {{ $tenant->deposit_paid_on ? __('received :date', ['date' => $tenant->deposit_paid_on->format('d.m.Y')]) : __('not received yet') }}</p>
                    @endif
                </section>
            @endif

            <section class="{{ $card }} p-5">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Documents') }}</h3>
                <x-documents type="real_estate_tenant" :id="$tenant->id" class="mt-2" />
                @foreach ($tenant->handovers as $handover)
                    <a href="{{ route('real-estate.handover-pdf', $handover) }}" target="_blank" class="{{ $textLink }} me-5">{{ $handover->kind === 'move_out' ? __('Move-out protocol') : __('Move-in protocol') }} {{ $handover->handed_over_on->format('d.m.Y') }}</a>
                @endforeach
            </section>

            <x-detail-section :title="__('History')" :hint="trans_choice(':count entry|:count entries', count($timeline))" :open="$left">
                <ol class="space-y-3">
                    @foreach ($timeline as $row)
                        <li @class(['flex gap-3 text-sm', 'opacity-60' => $row['future']])>
                            <span aria-hidden="true">{{ $row['icon'] }}</span>
                            <div class="min-w-0"><p class="text-gray-900 dark:text-gray-100">{{ $row['title'] }}</p><p class="{{ $muted }}">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d.m.Y') }}@if ($row['note']) · {{ $row['note'] }}@endif</p></div>
                        </li>
                    @endforeach
                </ol>
            </x-detail-section>
        </div>
    </div>
</div>
