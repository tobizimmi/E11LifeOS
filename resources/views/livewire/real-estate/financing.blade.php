<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanExtra;
use App\Models\RealEstateScenario;
use App\Models\Transaction;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateOutlook;
use App\Support\RealEstate\ExtraRepayments;
use App\Support\RealEstate\LiquidityPlan;
use App\Support\RealEstate\LoanDebits;
use App\Support\RealEstate\Loans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The financing of a property: loans with extra repayments, the time after the fixed interest and the
 * bank's figures, the next ten years under different assumptions and the money needed month by month.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    public const SECTIONS = ['loans', 'outlook', 'liquidity'];

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'section', except: 'loans')]
    public string $section = 'loans';

    /** @var array<string, string>|null */
    public ?array $loan = null;

    #[Locked]
    public ?int $loanId = null;

    #[Url(as: 'loan', except: null)]
    public ?int $openLoanId = null;

    public ?int $openYear = null;

    /** @var array{amount: string, paid_on: string, yearly: bool, ends_on: string} */
    public array $extra = ['amount' => '', 'paid_on' => '', 'yearly' => false, 'ends_on' => ''];

    public string $savingsRate = '';

    #[Locked]
    public ?string $correcting = null;

    /** @var array{interest: string, principal: string, balance: string} */
    public array $correction = ['interest' => '', 'principal' => '', 'balance' => ''];

    public string $paymentKey = '';

    #[Url(as: 'scenario', except: 'base')]
    public string $scenario = 'base';

    /** @var array<string, string> */
    public array $assumptions = [];

    public string $scenarioName = '';

    public string $funds = '';

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $realEstate = $this->realEstate($realEstateId);
        $this->realEstateId = $realEstate->id;
        $this->section = in_array($this->section, self::SECTIONS, true) ? $this->section : 'loans';
        $this->savingsRate = self::text($realEstate->savings_rate);
        $this->funds = self::text($realEstate->liquid_funds);
        $this->pickScenario($this->scenario);

        if ($this->openLoanId !== null) {
            $id = $this->openLoanId;
            $this->openLoanId = null;
            $realEstate->loans()->whereKey($id)->exists() && $this->openLoan($id);
        }
    }

    public function updatedSection(): void
    {
        $this->section = in_array($this->section, self::SECTIONS, true) ? $this->section : 'loans';
        $this->reset('loan', 'loanId', 'correcting');
        $this->resetValidation();
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function findLoan(?int $id): RealEstateLoan
    {
        return RealEstateLoan::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    private static function text(?float $value, int $decimals = 2): string
    {
        return $value === null ? '' : AmountInput::format($value, $decimals);
    }

    /**
     * Typed amounts and rates as numbers; what stays in the form is what was typed.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $amounts
     * @param  list<string>  $rates
     * @return array<string, mixed>
     */
    private static function numbers(array $data, array $amounts, array $rates = []): array
    {
        foreach ([...$amounts, ...$rates] as $field) {
            $data[$field] = AmountInput::normalise((string) ($data[$field] ?? ''), in_array($field, $amounts, true));
        }

        return array_map(fn (mixed $value) => $value === '' ? null : $value, $data);
    }

    // ── Loans ────────────────────────────────────────────────────────────

    public function newLoan(): void
    {
        $this->resetValidation();
        $this->loanId = null;
        $this->loan = ['lender' => '', 'kind' => 'annuity', 'amount' => '', 'interest_rate' => '3,5', 'repayment_rate' => '2', 'monthly_payment' => '', 'fixed_years' => '10', 'start_on' => (string) $this->realEstate()->purchase_date?->toDateString(), 'follow_up_rate' => '', 'follow_up_repayment' => '', 'discount' => '', 'discount_on' => ''];
    }

    public function editLoan(int $id): void
    {
        $this->resetValidation();
        $loan = $this->findLoan($id);
        $this->loanId = $loan->id;
        $this->loan = [
            'lender' => $loan->lender, 'kind' => $loan->kind, 'amount' => self::text($loan->amount), 'interest_rate' => self::text($loan->interest_rate, 3),
            'repayment_rate' => self::text($loan->repayment_rate, 3), 'monthly_payment' => self::text($loan->monthly_payment), 'fixed_years' => (string) $loan->fixed_years,
            'start_on' => (string) $loan->start_on?->toDateString(), 'follow_up_rate' => self::text($loan->follow_up_rate, 3), 'follow_up_repayment' => self::text($loan->follow_up_repayment, 3),
            'discount' => self::text($loan->discount), 'discount_on' => (string) $loan->discount_on?->toDateString(),
        ];
    }

    public function saveLoan(): void
    {
        abort_if($this->loan === null, 422);
        $data = Validator::make(
            ['loan' => self::numbers($this->loan, ['amount', 'monthly_payment'], ['interest_rate', 'repayment_rate', 'follow_up_rate', 'follow_up_repayment'])],
            Loans::rules('loan.'),
            attributes: ['loan.lender' => __('Lender'), 'loan.amount' => __('Loan amount (€)'), 'loan.interest_rate' => __('Interest (%)'), 'loan.repayment_rate' => __('Repayment (%)'), 'loan.monthly_payment' => __('Instalment of the bank (€)'), 'loan.fixed_years' => __('Fixed rate (years)'), 'loan.start_on' => __('Start'), 'loan.follow_up_rate' => __('Interest afterwards (%)'), 'loan.follow_up_repayment' => __('Repayment afterwards (%)')],
        )->validate()['loan'];
        $saved = Loans::save($this->realEstate(), $data, $this->loanId ? $this->findLoan($this->loanId) : null, 'loan.');
        $this->reset('loan', 'loanId');
        $this->openLoanId === $saved->id || $this->openLoan($saved->id);
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function deleteLoan(): void
    {
        abort_if($this->loanId === null, 422);
        $this->deleteWithUndo($this->findLoan($this->loanId));
        $this->reset('loan', 'loanId', 'openLoanId', 'openYear', 'correcting');
    }

    public function openLoan(int $id): void
    {
        $this->resetValidation();
        $loan = $this->findLoan($id);
        $this->openLoanId = $this->openLoanId === $id ? null : $loan->id;
        $this->reset('openYear', 'correcting');
        $this->extra = ['amount' => '', 'paid_on' => today()->addMonth()->startOfMonth()->toDateString(), 'yearly' => false, 'ends_on' => ''];
        $this->paymentKey = (string) $loan->payment_key;
    }

    // ── Extra repayments ─────────────────────────────────────────────────

    public function addExtra(): void
    {
        $loan = $this->findLoan($this->openLoanId);
        $data = Validator::make(['extra' => self::numbers($this->extra, ['amount'])], ExtraRepayments::rules('extra.'), attributes: ['extra.amount' => __('Amount (€)'), 'extra.paid_on' => __('Date'), 'extra.ends_on' => __('Last time')])->validate()['extra'];
        $loan->extras()->create(ExtraRepayments::fields($data));
        $this->extra['amount'] = '';
        $this->dispatch('toast', message: __('Extra repayment saved.'));
    }

    public function deleteExtra(int $id): void
    {
        $this->deleteWithUndo(RealEstateLoanExtra::where('loan_id', $this->findLoan($this->openLoanId)->id)->findOrFail($id));
    }

    public function updatedSavingsRate(): void
    {
        $rate = AmountInput::normalise($this->savingsRate, false);
        Validator::make(['savingsRate' => $rate === '' ? null : $rate], ['savingsRate' => ['nullable', 'numeric', 'min:0', 'max:20']], attributes: ['savingsRate' => __('Interest on savings (%)')])->validate();
        $this->realEstate()->update(['savings_rate' => $rate === '' ? null : $rate]);
        $this->resetValidation('savingsRate');
    }

    // ── Months from the bank statement ───────────────────────────────────

    public function correctMonth(string $month): void
    {
        $this->resetValidation();
        $row = collect($this->findLoan($this->openLoanId)->plan()->rows)->first(fn (array $row) => $row['month']->format('Y-m') === $month) ?? abort(404);
        $this->correcting = $month;
        $this->correction = ['interest' => self::text($row['interest']), 'principal' => self::text($row['principal']), 'balance' => self::text($row['balance'])];
    }

    public function saveCorrection(): void
    {
        abort_if($this->correcting === null, 422);
        $data = Validator::make(['correction' => self::numbers($this->correction, ['interest', 'principal', 'balance'])], Loans::monthRules('correction.'), attributes: ['correction.interest' => __('Interest'), 'correction.principal' => __('Repayment'), 'correction.balance' => __('Debt left')])->validate()['correction'];
        Loans::correct($this->findLoan($this->openLoanId), Carbon::parse($this->correcting.'-01'), $data);
        $this->reset('correcting');
        $this->dispatch('toast', message: __('Saved. The plan goes on from here.'));
    }

    public function dropCorrection(): void
    {
        abort_if($this->correcting === null, 422);
        Loans::correct($this->findLoan($this->openLoanId), Carbon::parse($this->correcting.'-01'), []);
        $this->reset('correcting');
    }

    // ── Bank ─────────────────────────────────────────────────────────────

    public function linkPayee(?string $key = null): void
    {
        $key ??= $this->paymentKey;
        $this->findLoan($this->openLoanId)->update(['payment_key' => $key === '' ? null : mb_substr($key, 0, 255)]);
        $this->paymentKey = $key;
    }

    /**
     * A debit that is no instalment becomes an extra repayment.
     */
    public function takeDebit(int $id): void
    {
        $loan = $this->findLoan($this->openLoanId);
        $debit = Transaction::where('user_id', Auth::id())->where('amount', '<', 0)->findOrFail($id);
        $loan->extras()->create(['paid_on' => $debit->booked_on->toDateString(), 'amount' => -$debit->amount]);
        $this->dispatch('toast', message: __('Extra repayment saved.'));
    }

    // ── Next ten years ───────────────────────────────────────────────────

    public function pickScenario(string $key): void
    {
        $realEstate = $this->realEstate();
        $saved = ctype_digit($key) ? RealEstateScenario::where('real_estate_id', $realEstate->id)->find((int) $key) : null;
        $this->scenario = $saved ? $key : (in_array($key, EstateOutlook::PRESETS, true) ? $key : 'base');
        $inputs = $saved ? $saved->only(EstateOutlook::FIELDS) : EstateOutlook::preset($realEstate, $this->scenario);
        $this->assumptions = array_map(fn (?float $value) => self::text($value), $inputs);
        $this->scenarioName = (string) $saved?->name;
        $this->resetValidation();
    }

    /**
     * The assumptions as typed; what makes no sense counts as in the chosen scenario.
     *
     * @return array{follow_up_rate: ?float, vacancy_rate: float, rent_increase: float, cost_increase: float, value_increase: float, upkeep_per_sqm: float}
     */
    private function inputs(RealEstate $realEstate): array
    {
        $typed = self::numbers($this->assumptions, [], EstateOutlook::FIELDS);
        $invalid = Validator::make($typed, EstateOutlook::rules())->errors()->keys();

        return EstateOutlook::inputs(array_diff_key($typed, array_flip($invalid)) + EstateOutlook::preset($realEstate));
    }

    public function saveScenario(): void
    {
        $data = Validator::make(
            ['assumptions' => self::numbers($this->assumptions, [], EstateOutlook::FIELDS), 'scenarioName' => trim($this->scenarioName)],
            EstateOutlook::rules('assumptions.') + ['scenarioName' => ['required', 'string', 'max:100']],
            attributes: ['scenarioName' => __('Name'), 'assumptions.follow_up_rate' => __('Interest after the fixed period (%)'), 'assumptions.vacancy_rate' => __('Vacancy (%)'), 'assumptions.rent_increase' => __('Rent increase per year (%)'), 'assumptions.cost_increase' => __('Cost increase per year (%)'), 'assumptions.value_increase' => __('Value increase per year (%)'), 'assumptions.upkeep_per_sqm' => __('Upkeep per m² and year (€)')],
        )->validate();
        $scenario = EstateOutlook::save($this->realEstate(), $data['scenarioName'], $data['assumptions']);
        $this->pickScenario((string) $scenario->id);
        $this->dispatch('toast', message: __('Scenario saved.'));
    }

    public function deleteScenario(): void
    {
        abort_unless(ctype_digit($this->scenario), 422);
        $this->deleteWithUndo(RealEstateScenario::where('real_estate_id', $this->realEstate()->id)->findOrFail((int) $this->scenario));
        $this->pickScenario('base');
    }

    // ── Money needed ─────────────────────────────────────────────────────

    public function saveFunds(): void
    {
        $funds = AmountInput::normalise($this->funds);
        Validator::make(['funds' => $funds === '' ? null : $funds], ['funds' => ['nullable', 'numeric', 'min:-100000000', 'max:100000000']], attributes: ['funds' => __('Money available now (€)')])->validate();
        $this->realEstate()->update(['liquid_funds' => $funds === '' ? null : $funds]);
        $this->resetValidation('funds');
    }

    public function with(): array
    {
        $realEstate = $this->realEstate()->load(['loans.extras', 'loans.corrections']);
        $realEstate->loans->each->setRelation('realEstate', $realEstate);

        return ['realEstate' => $realEstate, 'loans' => $realEstate->loans] + match ($this->section) {
            'outlook' => $this->outlookData($realEstate),
            'liquidity' => ['plan' => LiquidityPlan::for($realEstate)],
            default => $this->loanData($realEstate),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function loanData(RealEstate $realEstate): array
    {
        $open = $realEstate->loans->firstWhere('id', $this->openLoanId);
        $points = [];
        $plans = $realEstate->loans->map(fn (RealEstateLoan $loan) => $loan->plan());
        $years = min(40, (int) $plans->max(fn ($plan) => ceil(count(array_filter($plan->rows, fn (array $row) => $row['until']->gt(today()))) / 12)));

        for ($year = 0; $year <= $years; $year++) {
            $day = today()->addYearsNoOverflow($year);
            $points[] = ['label' => $year === 0 ? __('today') : (string) $day->year, 'value' => round((float) $plans->sum(fn ($plan) => $plan->balanceOn($day)), 2)];
        }

        $trial = null;

        if ($open && $this->extra['amount'] !== '') {
            $typed = self::numbers($this->extra, ['amount']);
            $trial = Validator::make($typed, ExtraRepayments::rules())->passes() ? ExtraRepayments::tryOut($open, ExtraRepayments::fields($typed)) : null;
        }

        return [
            'points' => $points,
            'open' => $open,
            'years' => $open ? $open->plan()->years() : [],
            'advice' => $open ? ExtraRepayments::advice($open) : null,
            'trial' => $trial,
            'hints' => $open ? Loans::hints($open) : [],
            'debits' => $open ? LoanDebits::check($open, Auth::user()) : null,
            'payees' => $open ? LoanDebits::candidates($open, Auth::user()) : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function outlookData(RealEstate $realEstate): array
    {
        $saved = $realEstate->scenarios()->get();
        $inputs = $this->inputs($realEstate);
        $choices = [];

        foreach (EstateOutlook::presetLabels() as $key => $label) {
            $choices[$key] = ['label' => $label, 'result' => EstateOutlook::project($realEstate, EstateOutlook::preset($realEstate, $key))];
        }

        foreach ($saved as $scenario) {
            $choices[$scenario->id] = ['label' => $scenario->name, 'result' => EstateOutlook::project($realEstate, EstateOutlook::inputs($scenario->only(EstateOutlook::FIELDS)))];
        }

        return [
            'history' => EstateOutlook::sincePurchase($realEstate),
            'taxFreeFrom' => $realEstate->rentalShare() > 0 ? EstateOutlook::taxFreeFrom($realEstate) : null,
            'start' => EstateOutlook::starting($realEstate),
            'result' => EstateOutlook::project($realEstate, $inputs),
            'choices' => $choices,
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $signed = fn ($value) => ($value > 0 ? '+' : '').$euro($value);
    $percent = fn ($value, $decimals = 2) => \App\Support\Finance\AmountInput::format((float) $value, $decimals).' %';
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $strong = 'text-gray-900 dark:text-gray-100';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
    $remove = 'ms-auto inline-flex min-h-11 items-center text-sm text-red-600 hover:underline dark:text-red-400';
    $kinds = \App\Models\RealEstateLoan::kindLabels();
    $sooner = function (int $months): string {
        $years = intdiv($months, 12);
        $rest = $months % 12;

        return implode(' ', array_filter([$years ? trans_choice(':count year|:count years', $years) : null, $rest || ! $years ? trans_choice(':count month|:count months', $rest) : null]));
    };
@endphp

<div class="space-y-5">
    <x-section-nav area="real_estate" tab-property="section" :label="__('Financing')" :active="$section" :groups="['' => [
        'loans' => ['🏦', __('Estate loans')],
        'outlook' => ['🔭', __('Next ten years')],
        'liquidity' => ['💧', __('Money needed')],
    ]]" />

    {{-- ── Loans ─────────────────────────────────────────────────── --}}
    @if ($section === 'loans')
        @if ($loans->isEmpty() && ! $loan)
            <x-empty-state icon="banknotes" :title="__('How is the property financed?')" :text="__('Add the loan with amount, interest and instalment. You see what is still open each year, what an extra repayment saves and what happens after the fixed interest.')">
                <x-primary-button type="button" wire:click="newLoan">{{ __('Add property loan') }}</x-primary-button>
            </x-empty-state>
        @elseif ($loans->isNotEmpty())
            <section class="{{ $card }} p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-3xl font-semibold tabular-nums {{ $strong }}">{{ $euro($points[0]['value']) }}</p>
                        <p class="mt-1 {{ $muted }}">{{ __('open today · :amount per month', ['amount' => $euro($loans->sum(fn ($row) => $row->plan()->instalmentOn(today())), 2)]) }}</p>
                    </div>
                    @unless ($loan)
                        <x-primary-button type="button" wire:click="newLoan" class="min-h-11">{{ __('Add property loan') }}</x-primary-button>
                    @endunless
                </div>
                @if (count($points) > 2)
                    <div class="mt-4"><x-line-chart :points="$points" :value-label="__('Debt left')" :falling-is-good="true" :height="180" /></div>
                @endif
            </section>
        @endif

        @if ($loan)
            <form wire:submit="saveLoan" class="{{ $card }} space-y-4 p-5" x-data x-init="$el.querySelector('input')?.focus()">
                <h3 class="font-semibold {{ $strong }}">{{ $loanId ? __('Edit loan') : __('Add property loan') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="lg:col-span-2">
                        <x-input-label for="loan-lender" :value="__('Lender')" />
                        <input id="loan-lender" wire:model="loan.lender" maxlength="255" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('loan.lender')" class="mt-1" />
                    </div>
                    <div class="lg:col-span-2">
                        <x-input-label for="loan-kind" :value="__('Type')" />
                        <select id="loan-kind" wire:model="loan.kind" class="{{ $input }}">
                            @foreach ($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    @foreach ([
                        ['amount', __('Loan amount (€)'), 'decimal'],
                        ['interest_rate', __('Interest (%)'), 'decimal'],
                        ['repayment_rate', __('Repayment (%)'), 'decimal'],
                        ['monthly_payment', __('Instalment of the bank (€)'), 'decimal'],
                        ['fixed_years', __('Fixed rate (years)'), 'numeric'],
                    ] as [$field, $label, $mode])
                        <div>
                            <x-input-label for="loan-{{ $field }}" :value="$label" />
                            <input id="loan-{{ $field }}" inputmode="{{ $mode }}" wire:model="loan.{{ $field }}" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('loan.'.$field)" class="mt-1" />
                        </div>
                    @endforeach
                    <div>
                        <x-input-label for="loan-start" :value="__('Start')" />
                        <input id="loan-start" type="date" wire:model="loan.start_on" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('loan.start_on')" class="mt-1" />
                    </div>
                </div>
                <p class="{{ $muted }}">{{ __('If you know the instalment, the app works out the repayment. Without it, interest and repayment give the instalment.') }}</p>
                <fieldset>
                    <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('After the fixed interest (optional)') }}</legend>
                    <div class="mt-1 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <x-input-label for="loan-follow" :value="__('Interest afterwards (%)')" />
                            <input id="loan-follow" inputmode="decimal" wire:model="loan.follow_up_rate" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('loan.follow_up_rate')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="loan-follow-repayment" :value="__('Repayment afterwards (%)')" />
                            <input id="loan-follow-repayment" inputmode="decimal" wire:model="loan.follow_up_repayment" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('loan.follow_up_repayment')" class="mt-1" />
                        </div>
                    </div>
                    <p class="mt-1 {{ $muted }}">{{ __('Without a repayment the instalment stays the same.') }}</p>
                </fieldset>
                <fieldset>
                    <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Discount kept back at the payout (optional)') }}</legend>
                    <div class="mt-1 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <x-input-label for="loan-discount" :value="__('Discount (€)')" />
                            <input id="loan-discount" inputmode="decimal" wire:model="loan.discount" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('loan.discount')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="loan-discount-on" :value="__('Paid out on')" />
                            <input id="loan-discount-on" type="date" wire:model="loan.discount_on" class="{{ $input }}">
                            <x-input-error :messages="$errors->get('loan.discount_on')" class="mt-1" />
                        </div>
                    </div>
                    <p class="mt-1 {{ $muted }}">{{ __('Counts as interest for the tax: up to 5 % of the loan at once, the rest over the fixed period.') }}</p>
                </fieldset>
                <div class="flex flex-wrap items-center gap-2">
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="$set('loan', null)">{{ __('Cancel') }}</x-secondary-button>
                    @if ($loanId)<button type="button" wire:click="deleteLoan" class="{{ $remove }}">{{ __('Delete') }}</button>@endif
                </div>
            </form>
        @endif

        @foreach ($loans as $row)
            @php
                $plan = $row->plan();
                $balance = $row->balance();
                $paid = $row->amount > 0 ? max(0, min(100, round(($row->amount - $balance) / $row->amount * 100))) : 0;
                $endsOn = $plan->endsOn();
                $fixedUntil = $row->fixedUntil();
                $isOpen = $open?->id === $row->id;
            @endphp
            <section wire:key="loan-{{ $row->id }}" class="{{ $card }}" aria-label="{{ $row->lender }}">
                <button type="button" wire:click="openLoan({{ $row->id }})" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" class="block w-full rounded-2xl p-5 text-start hover:bg-gray-50 dark:hover:bg-gray-700/40">
                    <span class="flex items-start justify-between gap-4">
                        <span class="min-w-0">
                            <span class="block font-semibold {{ $strong }}">{{ $row->lender }}</span>
                            <span class="block {{ $muted }}">{{ $kinds[$row->kind] ?? $row->kind }} · {{ $percent($row->interest_rate, 3) }} {{ __('interest') }} · {{ __(':rate per month', ['rate' => $euro($plan->instalmentOn(today()), 2)]) }}</span>
                        </span>
                        <span class="flex shrink-0 items-center gap-2">
                            <span class="text-end">
                                <span class="block font-semibold tabular-nums {{ $strong }}">{{ $euro($balance) }}</span>
                                <span class="block {{ $muted }}">{{ __('of :amount', ['amount' => $euro($row->amount)]) }}</span>
                            </span>
                            <x-icon name="chevron-down" @class(['size-5 text-gray-400 transition-transform motion-reduce:transition-none', 'rotate-180' => $isOpen]) />
                        </span>
                    </span>
                    <span class="mt-3 block h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" aria-hidden="true"><span class="block h-full rounded-full bg-emerald-500" style="width: {{ $paid }}%"></span></span>
                    <span class="mt-2 block {{ $muted }}">{{ collect([
                        $fixedUntil ? __('fixed until :date', ['date' => $fixedUntil->format('m/Y')]) : null,
                        $endsOn ? ($endsOn->isPast() ? __('paid back') : __('paid back in :date', ['date' => $endsOn->translatedFormat('F Y')])) : __('never paid back this way'),
                    ])->filter()->implode(' · ') }}</span>
                </button>

                @if ($isOpen)
                    <div class="space-y-6 border-t border-gray-100 p-5 dark:border-gray-700">
                        @foreach ($hints as $hint)
                            <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-200">{{ $hint }}</p>
                        @endforeach

                        @if ($fixedUntil && $plan->balanceOn($fixedUntil) > 0)
                            @php $later = $plan->instalmentOn($fixedUntil); @endphp
                            <dl class="grid gap-x-8 gap-y-1.5 text-sm sm:grid-cols-2">
                                <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ __('Open at the end of the fixed interest') }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($plan->balanceOn($fixedUntil)) }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ __('Instalment afterwards') }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($later, 2) }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ __('Interest until the end') }}</dt><dd class="tabular-nums {{ $strong }}">{{ $endsOn ? $euro($plan->interestTotal()) : '–' }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ __('Interest this year') }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($row->interestIn((int) today()->year)) }}</dd></div>
                            </dl>
                        @endif

                        {{-- Extra repayments --}}
                        <div>
                            <h4 class="font-semibold {{ $strong }}">{{ __('Extra repayments') }}</h4>
                            @if ($advice)
                                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                                    {{ $advice['months'] ? __('They save :amount interest, and you are done :time earlier.', ['amount' => $euro($advice['saved']), 'time' => $sooner($advice['months'])]) : __('They save :amount interest.', ['amount' => $euro($advice['saved'])]) }}
                                    @if ($advice['saved_after_tax'] < $advice['saved']) {{ __('After tax that is :amount, because interest of a let property lowers your tax.', ['amount' => $euro($advice['saved_after_tax'])]) }}@endif
                                </p>
                                <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                                    @foreach ($advice['payments'] as $payment)
                                        <li wire:key="extra-{{ $payment['id'] }}" class="flex items-center justify-between gap-3 py-2 text-sm">
                                            <span class="min-w-0">
                                                <span class="block font-medium {{ $strong }}">{{ $euro($payment['amount']) }} {{ $payment['yearly'] ? __('every year from :date', ['date' => $payment['paid_on']->format('d.m.Y')]) : __('on :date', ['date' => $payment['paid_on']->format('d.m.Y')]) }}</span>
                                                <span class="block {{ $muted }}">{{ $payment['paid_on']->isPast() && ! $payment['yearly'] ? __('saves :amount', ['amount' => $euro($payment['saved'])]) : __('saves :amount · one month earlier: :month more', ['amount' => $euro($payment['saved']), 'month' => $euro($payment['month'], 2)]) }}</span>
                                            </span>
                                            <button type="button" wire:click="deleteExtra({{ $payment['id'] }})" class="inline-flex size-11 shrink-0 items-center justify-center text-gray-400 hover:text-red-600" aria-label="{{ __('Delete') }}"><x-icon name="x-mark" class="size-5" /></button>
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($advice['over_limit'] !== [])
                                    <p class="mt-2 text-sm text-amber-800 dark:text-amber-300">{{ __('In :years you pay more than 5 % of the loan (:limit). Many contracts charge for that. Check yours first.', ['years' => implode(', ', array_slice($advice['over_limit'], 0, 3)).(count($advice['over_limit']) > 3 ? ' …' : ''), 'limit' => $euro($advice['limit'])]) }}</p>
                                @endif
                                <div class="mt-3 flex flex-wrap items-end gap-3 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/50">
                                    <div class="w-40">
                                        <x-input-label for="savings-{{ $row->id }}" :value="__('Interest on savings (%)')" />
                                        <input id="savings-{{ $row->id }}" inputmode="decimal" wire:model.blur="savingsRate" class="{{ $input }}">
                                    </div>
                                    <p class="min-w-0 flex-1 basis-60 text-sm text-gray-700 dark:text-gray-300">
                                        {{ match ($advice['better']) {
                                            'repay' => __('Repaying is better: the loan costs :loan after tax, savings bring :savings.', ['loan' => $percent($advice['loan_rate_after_tax']), 'savings' => $percent($advice['savings_rate_after_tax'])]),
                                            'save' => __('Saving is better: savings bring :savings after tax, the loan costs :loan.', ['loan' => $percent($advice['loan_rate_after_tax']), 'savings' => $percent($advice['savings_rate_after_tax'])]),
                                            'equal' => __('Both come to about the same: :loan after tax.', ['loan' => $percent($advice['loan_rate_after_tax'])]),
                                            default => __('Enter what your savings bring. They have to bring more than :rate to beat the extra repayment.', ['rate' => $percent($advice['break_even'])]),
                                        } }}
                                        @if ($advice['better'] === 'save' && $row->fixedUntil()?->isFuture())
                                            {{ __('That holds until the fixed interest ends on :date. Then you can repay with what you saved.', ['date' => $row->fixedUntil()->format('d.m.Y')]) }}
                                        @endif
                                    </p>
                                    <x-input-error :messages="$errors->get('savingsRate')" class="w-full" />
                                </div>
                            @else
                                <p class="{{ $muted }}">{{ __('Type an amount and see at once what it saves.') }}</p>
                            @endif
                            <form wire:submit="addExtra" class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <x-input-label for="extra-amount" :value="__('Amount (€)')" />
                                    <input id="extra-amount" inputmode="decimal" wire:model.live.debounce.400ms="extra.amount" class="{{ $input }}">
                                    <x-input-error :messages="$errors->get('extra.amount')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="extra-date" :value="$extra['yearly'] ? __('First time') : __('Date')" />
                                    <input id="extra-date" type="date" wire:model.live="extra.paid_on" class="{{ $input }}">
                                    <x-input-error :messages="$errors->get('extra.paid_on')" class="mt-1" />
                                </div>
                                @if ($extra['yearly'])
                                    <div>
                                        <x-input-label for="extra-end" :value="__('Last time (optional)')" />
                                        <input id="extra-end" type="date" wire:model.live="extra.ends_on" class="{{ $input }}">
                                        <x-input-error :messages="$errors->get('extra.ends_on')" class="mt-1" />
                                    </div>
                                @endif
                                <label class="flex min-h-11 items-center gap-2 self-end text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model.live="extra.yearly" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ __('every year') }}</label>
                                <div class="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-4">
                                    <x-secondary-button type="submit" class="min-h-11">{{ __('Add extra repayment') }}</x-secondary-button>
                                    @if ($trial)
                                        <p class="text-sm font-medium text-emerald-700 dark:text-emerald-400" role="status">{{ $trial['months'] ? __('Saves :amount interest and :time.', ['amount' => $euro($trial['saved']), 'time' => $sooner($trial['months'])]) : __('Saves :amount interest.', ['amount' => $euro($trial['saved'])]) }}</p>
                                    @endif
                                </div>
                            </form>
                        </div>

                        {{-- Repayment plan --}}
                        <div>
                            <h4 class="font-semibold {{ $strong }}">{{ __('Repayment plan') }}</h4>
                            @if ($plan->dated)<p class="{{ $muted }}">{{ __('Open a year to compare its months with the bank statement.') }}</p>@endif
                            <div class="mt-2 overflow-x-auto">
                                <table class="w-full text-sm tabular-nums">
                                    <thead class="text-xs text-gray-500 dark:text-gray-400"><tr>
                                        <th class="py-1 text-start font-medium">{{ __('Year') }}</th><th class="py-1 text-end font-medium">{{ __('Interest') }}</th><th class="py-1 text-end font-medium">{{ __('Repayment') }}</th><th class="py-1 text-end font-medium">{{ __('Debt left') }}</th>
                                    </tr></thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        @foreach ($years as $year)
                                            <tr wire:key="year-{{ $year['year'] }}" @class(['font-medium' => $fixedUntil?->year === $year['year']])>
                                                <td class="py-0.5">
                                                    @if ($plan->dated)
                                                        <button type="button" wire:click="$set('openYear', {{ $openYear === $year['year'] ? 'null' : $year['year'] }})" aria-expanded="{{ $openYear === $year['year'] ? 'true' : 'false' }}" class="inline-flex min-h-11 items-center gap-1 text-indigo-600 dark:text-indigo-400">{{ $year['year'] }}@if ($year['corrected'])<span title="{{ __('Matched with the bank') }}">✓</span>@endif</button>
                                                    @else
                                                        {{ $year['year'] }}
                                                    @endif
                                                </td>
                                                <td class="text-end">{{ $euro($year['interest']) }}</td>
                                                <td class="text-end">{{ $euro($year['principal'] + $year['extra']) }}</td>
                                                <td class="text-end">{{ $euro($year['balance']) }}</td>
                                            </tr>
                                            @if ($openYear === $year['year'] && $plan->dated)
                                                @foreach (array_filter($plan->rows, fn ($line) => $line['month']->year === $openYear) as $line)
                                                    @php $key = $line['month']->format('Y-m'); @endphp
                                                    <tr wire:key="month-{{ $key }}" class="bg-gray-50 dark:bg-gray-900/50">
                                                        <td class="ps-3">
                                                            <button type="button" wire:click="correctMonth('{{ $key }}')" class="inline-flex min-h-11 items-center gap-1 text-gray-700 dark:text-gray-300" aria-label="{{ __('Correct :month', ['month' => $line['month']->translatedFormat('F Y')]) }}">{{ $line['month']->translatedFormat('M') }} <x-icon name="pencil" class="size-4 text-gray-400" />@if ($line['corrected'])<span title="{{ __('Matched with the bank') }}">✓</span>@endif</button>
                                                        </td>
                                                        <td class="text-end">{{ $euro($line['interest'], 2) }}</td>
                                                        <td class="text-end">{{ $euro($line['principal'] + $line['extra'], 2) }}</td>
                                                        <td class="text-end">{{ $euro($line['balance'], 2) }}</td>
                                                    </tr>
                                                    @if ($correcting === $key)
                                                        <tr wire:key="correct-{{ $key }}" class="bg-gray-50 dark:bg-gray-900/50"><td colspan="4" class="p-3">
                                                            <form wire:submit="saveCorrection" class="space-y-3 font-normal">
                                                                <p class="{{ $muted }}">{{ __('As on the statement for :month. The debt matters most, the plan goes on from there.', ['month' => $line['month']->translatedFormat('F Y')]) }}</p>
                                                                <div class="grid gap-3 sm:grid-cols-3">
                                                                    @foreach (['interest' => __('Interest'), 'principal' => __('Repayment'), 'balance' => __('Debt left')] as $field => $label)
                                                                        <div>
                                                                            <x-input-label for="correction-{{ $field }}" :value="$label.' (€)'" />
                                                                            <input id="correction-{{ $field }}" inputmode="decimal" wire:model="correction.{{ $field }}" class="{{ $input }}">
                                                                            <x-input-error :messages="$errors->get('correction.'.$field)" class="mt-1" />
                                                                        </div>
                                                                    @endforeach
                                                                </div>
                                                                <div class="flex flex-wrap items-center gap-2">
                                                                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                                                                    <x-secondary-button type="button" wire:click="$set('correcting', null)">{{ __('Cancel') }}</x-secondary-button>
                                                                    @if ($line['corrected'])<button type="button" wire:click="dropCorrection" class="{{ $remove }}">{{ __('Calculate again') }}</button>@endif
                                                                </div>
                                                            </form>
                                                        </td></tr>
                                                    @endif
                                                @endforeach
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Bank --}}
                        <div>
                            <h4 class="font-semibold {{ $strong }}">{{ __('Debits on your account') }}</h4>
                            @if (! $debits['linked'])
                                @php $match = collect($payees)->firstWhere('match', true); @endphp
                                @if ($payees === [])
                                    <p class="{{ $muted }}">{{ __('Once your bookings are under “Finances”, the app checks every month whether the instalment matches the plan.') }}</p>
                                @else
                                    <p class="{{ $muted }}">{{ __('Choose who debits the instalment. Then the app checks every month whether it matches the plan.') }}</p>
                                    @if ($match)<button type="button" wire:click="linkPayee({{ \Illuminate\Support\Js::from($match['key']) }})" class="{{ $textLink }}">{{ __('Use :name (:amount)', ['name' => $match['name'], 'amount' => $euro($match['amount'], 2)]) }}</button>@endif
                                    <form wire:submit="linkPayee" class="mt-1 flex flex-wrap items-end gap-2">
                                        <div class="min-w-0 flex-1 basis-56">
                                            <x-input-label for="payee" :value="__('Debited by')" />
                                            <select id="payee" wire:model="paymentKey" class="{{ $input }}">
                                                <option value="">{{ __('Please choose') }}</option>
                                                @foreach ($payees as $payee)<option value="{{ $payee['key'] }}">{{ $payee['name'] }} · {{ $euro($payee['amount'], 2) }}</option>@endforeach
                                            </select>
                                        </div>
                                        <x-secondary-button type="submit" class="min-h-11">{{ __('Connect') }}</x-secondary-button>
                                    </form>
                                @endif
                            @else
                                @if ($debits['months'] === [])
                                    <p class="{{ $muted }}">{{ __('No debits found on your accounts in the last twelve months.') }}</p>
                                @endif
                                @foreach ($debits['others'] as $other)
                                    <div wire:key="debit-{{ $other['id'] }}" class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-900 dark:bg-indigo-900/30 dark:text-indigo-200">
                                        <span>{{ __(':amount on :date is no instalment. Was it an extra repayment?', ['amount' => $euro($other['amount'], 2), 'date' => $other['on']->format('d.m.Y')]) }}</span>
                                        <button type="button" wire:click="takeDebit({{ $other['id'] }})" class="inline-flex min-h-11 items-center font-medium underline">{{ __('Yes, take over') }}</button>
                                    </div>
                                @endforeach
                                <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                                    @foreach ($debits['months'] as $month)
                                        <li wire:key="debit-month-{{ $month['month']->format('Y-m') }}" class="flex items-center justify-between gap-3 py-2">
                                            <span class="{{ $strong }}">{{ $month['month']->translatedFormat('F Y') }}</span>
                                            <span @class(['text-end', 'text-emerald-700 dark:text-emerald-400' => $month['status'] === 'paid', 'text-amber-700 dark:text-amber-400' => in_array($month['status'], ['missing', 'differs'], true), 'text-gray-500 dark:text-gray-400' => $month['status'] === 'pending'])>{{ match ($month['status']) {
                                                'paid' => '✓ '.$euro($month['paid'], 2),
                                                'differs' => __(':paid instead of :expected', ['paid' => $euro($month['paid'], 2), 'expected' => $euro($month['expected'], 2)]),
                                                'pending' => __('not booked yet'),
                                                default => __('no debit found'),
                                            } }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                                <button type="button" wire:click="linkPayee('')" class="{{ $textLink }}">{{ __('Choose another payee') }}</button>
                            @endif
                        </div>

                        <x-secondary-button type="button" wire:click="editLoan({{ $row->id }})" class="min-h-11">{{ __('Edit loan') }}</x-secondary-button>
                    </div>
                @endif
            </section>
        @endforeach
        @if ($loans->isNotEmpty())<p class="{{ $muted }}">{{ __('Calculated from your entries. What counts is the bank’s statement.') }}</p>@endif
    @endif

    {{-- ── Next ten years ────────────────────────────────────────── --}}
    @if ($section === 'outlook')
        @if ($start['value'] <= 0)
            <x-empty-state icon="chart-bar" :title="__('What will the property bring?')" :text="__('Enter the purchase price first. Then the app calculates ten years ahead with your loans, rents and costs.')">
                <x-primary-button type="button" wire:click="$parent.$set('tab', 'purchase')">{{ __('To the purchase details') }}</x-primary-button>
            </x-empty-state>
        @else
            @if ($history)
                <section class="{{ $card }} p-5" aria-labelledby="history-heading">
                    <h3 id="history-heading" class="{{ $muted }}">{{ __('Since the purchase on :date', ['date' => $history['since']->format('d.m.Y')]) }}</h3>
                    <p class="mt-1 text-3xl font-semibold tabular-nums {{ $strong }}">{{ $signed($history['result']) }}</p>
                    <p class="{{ $muted }}">{{ __('if you sold today at :value, before tax and costs of the sale', ['value' => $euro($history['value'])]) }}</p>
                    <dl class="mt-4 space-y-1.5 border-t border-gray-100 pt-4 text-sm dark:border-gray-700">
                        @foreach ([
                            [__('Value minus debt'), $history['equity']],
                            [__('Your own money put in'), -$history['own_money']],
                            [__('Surplus so far'), $history['surplus']],
                        ] as [$label, $value])
                            @if ($value != 0)<div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($value) }}</dd></div>@endif
                        @endforeach
                    </dl>
                    <details class="mt-3 text-sm">
                        <summary class="flex min-h-11 cursor-pointer items-center font-medium text-indigo-600 dark:text-indigo-400">{{ __('How is this calculated?') }}</summary>
                        <dl class="space-y-1.5">
                            @foreach ([
                                [$history['rents_estimated'] ? __('Rents (estimated, no payments entered)') : __('Rents received incl. advance payments'), $history['rents']],
                                [__('Running costs'), -$history['costs']],
                                [__('Repairs and maintenance'), -$history['repairs']],
                                [__('Interest'), -$history['interest']],
                                [__('Repayment'), -$history['principal']],
                                [__('Purchase and renovation from your own money'), -$history['invested']],
                            ] as [$label, $value])
                                <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($value) }}</dd></div>
                            @endforeach
                        </dl>
                    </details>
                    @if ($taxFreeFrom)
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $taxFreeFrom->isPast() ? __('You can sell without income tax on the profit: the ten years are over.') : __('A sale is free of income tax from :date. What counts is the day of both notary contracts.', ['date' => $taxFreeFrom->format('d.m.Y')]) }}</p>
                    @endif
                </section>
            @endif

            <section class="{{ $card }} p-5" aria-labelledby="outlook-heading">
                <h3 id="outlook-heading" class="font-semibold {{ $strong }}">{{ __('What if?') }}</h3>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm tabular-nums">
                        <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 text-start font-medium">{{ __('Scenario') }}</th><th class="py-1 ps-3 text-end font-medium">{{ __('Gain in ten years') }}</th><th class="py-1 ps-3 text-end font-medium">{{ __('Weakest year, per month') }}</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($choices as $key => $choice)
                                <tr wire:key="choice-{{ $key }}" @class(['bg-indigo-50 dark:bg-indigo-900/30' => $scenario === (string) $key])>
                                    <td><button type="button" wire:click="pickScenario('{{ $key }}')" aria-pressed="{{ $scenario === (string) $key ? 'true' : 'false' }}" class="inline-flex min-h-11 w-full items-center rounded-md px-2 text-start font-medium text-indigo-700 dark:text-indigo-300">{{ $choice['label'] }}</button></td>
                                    <td class="ps-3 text-end">{{ $signed($choice['result']['gain']) }}</td>
                                    <td @class(['pe-2 ps-3 text-end', 'text-amber-700 dark:text-amber-400' => $choice['result']['lowest_month'] < 0])>{{ $signed($choice['result']['lowest_month']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <form wire:submit="saveScenario" class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-700">
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                        @foreach ([
                            'follow_up_rate' => __('Interest after the fixed period (%)'),
                            'vacancy_rate' => __('Vacancy (%)'),
                            'rent_increase' => __('Rent increase per year (%)'),
                            'cost_increase' => __('Cost increase per year (%)'),
                            'value_increase' => __('Value increase per year (%)'),
                            'upkeep_per_sqm' => __('Upkeep per m² and year (€)'),
                        ] as $field => $label)
                            @continue($start['share'] === 0 && in_array($field, ['vacancy_rate', 'rent_increase'], true))
                            <div class="flex flex-col justify-end">
                                <x-input-label for="assume-{{ $field }}" :value="$label" />
                                <input id="assume-{{ $field }}" inputmode="decimal" wire:model.live.debounce.500ms="assumptions.{{ $field }}" @if ($field === 'follow_up_rate') placeholder="{{ __('as entered per loan') }}" @endif class="{{ $input }}">
                                <x-input-error :messages="$errors->get('assumptions.'.$field)" class="mt-1" />
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-3 flex flex-wrap items-end gap-2">
                        <div class="min-w-0 flex-1 basis-48">
                            <x-input-label for="scenario-name" :value="__('Keep as a scenario of your own')" />
                            <input id="scenario-name" wire:model="scenarioName" maxlength="100" placeholder="{{ __('e.g. high interest') }}" class="{{ $input }}">
                        </div>
                        <x-secondary-button type="submit" class="min-h-11">{{ __('Save') }}</x-secondary-button>
                        @if (ctype_digit($scenario))<button type="button" wire:click="deleteScenario" class="{{ $remove }}">{{ __('Delete') }}</button>@endif
                    </div>
                    <x-input-error :messages="$errors->get('scenarioName')" class="mt-1" />
                </form>
            </section>

            <section class="{{ $card }} p-5" aria-labelledby="projection-heading">
                <h3 id="projection-heading" class="font-semibold {{ $strong }}">{{ __('In ten years :amount of the property are yours', ['amount' => $euro($result['equity_then'])]) }}</h3>
                <p class="{{ $muted }}">{{ $result['cashflow'] < 0 ? __('today :now · you add :amount from your account over the years', ['now' => $euro($result['equity_now']), 'amount' => $euro(abs($result['cashflow']))]) : __('today :now · on top :amount come into your account over the years', ['now' => $euro($result['equity_now']), 'amount' => $euro($result['cashflow'])]) }}</p>
                @if ($result['endless'] !== [])<p class="mt-2 text-sm text-amber-800 dark:text-amber-300">{{ __('With this interest the instalment no longer pays back: :lenders.', ['lenders' => implode(', ', $result['endless'])]) }}</p>@endif
                <div class="mt-4"><x-line-chart :points="collect($result['rows'])->map(fn ($line) => ['label' => $line['label'], 'value' => $line['equity'], 'compare' => $line['debt']])->prepend(['label' => __('today'), 'value' => $result['equity_now'], 'compare' => $start['value'] - $result['equity_now']])->all()" :value-label="__('Value minus debt')" :compare-label="__('Debt left')" :height="200" /></div>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full min-w-[44rem] text-sm tabular-nums">
                        <thead class="text-xs text-gray-500 dark:text-gray-400"><tr>
                            @foreach ([__('Year'), __('Rent'), __('Costs'), __('Interest'), __('Repayment'), __('Tax'), __('Left over'), __('Debt left'), __('Value')] as $heading)<th class="px-1 py-1 text-end font-medium first:text-start">{{ $heading }}</th>@endforeach
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($result['rows'] as $line)
                                <tr>
                                    <td class="px-1 py-1.5">{{ $line['label'] }}@if ($line['fixed_ends'] !== [])<span title="{{ __('Fixed interest ends: :lenders', ['lenders' => implode(', ', $line['fixed_ends'])]) }}"> 🔓</span>@endif</td>
                                    @foreach ([$line['rent'], -$line['costs'], -$line['interest'], -$line['principal'], -$line['tax']] as $value)<td class="px-1 text-end text-gray-600 dark:text-gray-300">{{ $euro($value) }}</td>@endforeach
                                    <td @class(['px-1 text-end font-medium', 'text-amber-700 dark:text-amber-400' => $line['cashflow'] < 0, 'text-emerald-700 dark:text-emerald-400' => $line['cashflow'] >= 0])>{{ $euro($line['cashflow']) }}</td>
                                    <td class="px-1 text-end">{{ $euro($line['debt']) }}</td>
                                    <td class="px-1 text-end">{{ $euro($line['value']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (collect($result['rows'])->contains(fn ($line) => $line['fixed_ends'] !== []))<p class="mt-2 {{ $muted }}">🔓 {{ __('In this year the fixed interest of a loan ends.') }}</p>@endif
                <p class="mt-3 {{ $muted }}">
                    {{ __('It starts with:') }}
                    {{ collect([
                        $start['share'] > 0 ? ($start['rent_source'] === 'leases' ? __('rent :amount from the leases', ['amount' => $euro($start['rent'])]) : __('rent :amount from the property details', ['amount' => $euro($start['rent'])])) : null,
                        $start['costs_source'] === 'costs' ? __('costs :amount per month from “Costs”', ['amount' => $euro($start['costs'])]) : __('costs :amount per month from the property details', ['amount' => $euro($start['costs'])]),
                        $start['value_source'] === 'valuation' ? __('value :amount as of :date', ['amount' => $euro($start['value']), 'date' => $start['valued_on']->format('d.m.Y')]) : __('value :amount as in the purchase price', ['amount' => $euro($start['value'])]),
                    ])->filter()->implode(', ') }}. {{ __('An estimate, not tax advice.') }}
                </p>
            </section>
        @endif
    @endif

    {{-- ── Money needed ──────────────────────────────────────────── --}}
    @if ($section === 'liquidity')
        @php
            $lowest = $plan['lowest'];
            $short = $lowest && $lowest['balance'] < 0;
            $empty = $plan['in'] == 0 && $plan['out'] == 0;
        @endphp
        <section class="{{ $card }} p-5">
            @if ($empty)
                <h3 class="font-semibold {{ $strong }}">{{ __('Nothing planned for the next twelve months') }}</h3>
                <p class="{{ $muted }}">{{ __('Loans, rents, running costs, trades with a date and open invoices appear here on their own.') }}</p>
            @elseif ($plan['funds'] === null)
                <h3 class="text-xl font-semibold {{ $strong }}">{{ $short ? __('You need up to :amount in the next twelve months', ['amount' => $euro(-$lowest['balance'])]) : __('The next twelve months pay for themselves') }}</h3>
                <p class="mt-1 {{ $muted }}">{{ __('Enter the money you have for the property, then you see whether it lasts.') }}</p>
            @else
                <h3 @class(['text-xl font-semibold', 'text-red-700 dark:text-red-400' => $short, $strong => ! $short])>{{ $short ? __('In :month you are short of :amount', ['month' => $lowest['month']->translatedFormat('F Y'), 'amount' => $euro(-$lowest['balance'])]) : __('Your money lasts') }}</h3>
                <p class="mt-1 {{ $muted }}">{{ $short ? __('Move a trade, draw a loan earlier or put in your own money.') : __('The least is :amount in :month.', ['amount' => $euro($lowest['balance']), 'month' => $lowest['month']->translatedFormat('F Y')]) }}</p>
            @endif
            <form wire:submit="saveFunds" class="mt-4 flex flex-wrap items-end gap-2">
                <div class="w-56">
                    <x-input-label for="funds" :value="__('Money available now (€)')" />
                    <input id="funds" inputmode="decimal" wire:model="funds" class="{{ $input }}">
                </div>
                <x-secondary-button type="submit" class="min-h-11">{{ __('Save') }}</x-secondary-button>
                <x-input-error :messages="$errors->get('funds')" class="w-full" />
            </form>
            @unless ($empty)
                <div class="mt-4"><x-line-chart :points="collect($plan['months'])->map(fn ($month) => ['label' => $month['month']->translatedFormat('M Y'), 'value' => $month['balance']])->all()" :value-label="__('Balance')" :height="160" /></div>
            @endunless
        </section>

        @unless ($empty)
            <section class="{{ $card }}" aria-label="{{ __('Month by month') }}">
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($plan['months'] as $month)
                        <li wire:key="liquidity-{{ $month['month']->format('Y-m') }}">
                            <details class="group" wire:ignore.self>
                                <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 px-5 py-2 text-sm [&::-webkit-details-marker]:hidden">
                                    <span class="flex-1">
                                        <span class="block font-medium {{ $strong }}">{{ $month['month']->translatedFormat('F Y') }}</span>
                                        <span class="block {{ $muted }}">{{ $month['items'] === [] ? __('nothing planned') : collect([$month['in'] > 0 ? '+'.$euro($month['in']) : null, $month['out'] > 0 ? '−'.$euro($month['out']) : null])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <span @class(['tabular-nums font-medium', 'text-red-700 dark:text-red-400' => $month['balance'] < 0, $strong => $month['balance'] >= 0])>{{ $euro($month['balance']) }}</span>
                                    <x-icon name="chevron-down" class="size-5 text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
                                </summary>
                                <dl class="space-y-1.5 px-5 pb-4 text-sm">
                                    @foreach ($month['items'] as $item)
                                        <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ $item['label'] }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($item['amount']) }}</dd></div>
                                    @endforeach
                                </dl>
                            </details>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endunless

        @if ($plan['undated'] !== [])
            <section class="{{ $card }} p-5" aria-labelledby="undated-heading">
                <h3 id="undated-heading" class="font-semibold {{ $strong }}">{{ __('Still without a date') }}</h3>
                <p class="{{ $muted }}">{{ __('Not included above. Give trades and draws a date, then they count in the right month.') }}</p>
                <dl class="mt-2 space-y-1.5 text-sm">
                    @foreach ($plan['undated'] as $item)
                        <div class="flex justify-between gap-3"><dt class="text-gray-600 dark:text-gray-300">{{ $item['label'] }}</dt><dd class="tabular-nums {{ $strong }}">{{ $euro($item['amount']) }}</dd></div>
                    @endforeach
                </dl>
            </section>
        @endif
        <p class="{{ $muted }}">{{ __('Advance payments of the tenants and the costs they pay for are left out, because they cancel each other out. Taxes are not included.') }}</p>
    @endif
</div>
