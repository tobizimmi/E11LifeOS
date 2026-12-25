<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateTaxYear;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The tax year of all let properties: results, prepayments and the check of the assessment.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: 0)]
    public int $year = 0;

    /** @var array{prepayment: string, prepayment_income: string, notice_on: string, notice_income: string, objection_on: string, under_review: bool} */
    public array $notice = ['prepayment' => '', 'prepayment_income' => '', 'notice_on' => '', 'notice_income' => '', 'objection_on' => '', 'under_review' => false];

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->year = $this->year >= 2000 && $this->year <= 2100 ? $this->year : (int) today()->year;
        $this->fillNotice();
    }

    public function updatedYear(): void
    {
        $this->year = max(2000, min(2100, $this->year));
        $this->resetValidation();
        $this->fillNotice();
    }

    private function fillNotice(): void
    {
        $row = EstateTaxYear::notice(Auth::user(), (int) $this->householdId, $this->year);
        $text = fn (?float $value): string => $value === null ? '' : AmountInput::format($value);
        $this->notice = [
            'prepayment' => $text($row->prepayment), 'prepayment_income' => $text($row->prepayment_income), 'notice_on' => (string) $row->notice_on?->toDateString(),
            'notice_income' => $text($row->notice_income), 'objection_on' => (string) $row->objection_on?->toDateString(), 'under_review' => $row->under_review,
        ];
    }

    public function save(): void
    {
        $this->resetValidation();
        $data = $this->notice;

        foreach (['prepayment', 'prepayment_income', 'notice_income'] as $field) {
            $data[$field] = AmountInput::normalise((string) $data[$field]);
        }

        $data = Validator::validate(['notice' => array_map(fn (mixed $value) => $value === '' ? null : $value, $data)], EstateTaxYear::noticeRules('notice.'), attributes: [
            'notice.prepayment' => __('Prepayment per date'), 'notice.prepayment_income' => __('Rental income it is based on'), 'notice.notice_on' => __('Date of the assessment'),
            'notice.notice_income' => __('Rental income in the assessment'), 'notice.objection_on' => __('Objection sent on'),
        ])['notice'];
        EstateTaxYear::notice(Auth::user(), (int) $this->householdId, $this->year)->fill($data)->save();
        $this->fillNotice();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        $overview = EstateTaxYear::overview(Auth::user(), (int) $this->householdId, $this->year);
        $notice = EstateTaxYear::notice(Auth::user(), (int) $this->householdId, $this->year);

        return [
            'overview' => $overview,
            'prepayments' => EstateTaxYear::prepayments($notice, $overview),
            'assessment' => EstateTaxYear::assessment($notice, $overview['filed'], (string) ($overview['rows'][0]['property']->state ?? '')),
            'years' => range((int) today()->year + 1, min($this->year, (int) today()->year - 6)),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $day = fn ($value) => \Illuminate\Support\Carbon::parse($value)->format('d.m.Y');
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $strong = 'text-gray-900 dark:text-gray-100';
@endphp

<div>
    <x-slot name="header"><x-page-header :title="__('Tax year of all properties')" :back="[route('real-estate.index'), __('Real estate')]" /></x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <select wire:model.live="year" aria-label="{{ __('Tax year') }}" class="min-h-11 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                @foreach ($years as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
            </select>

            @if ($overview['rows'] === [])
                <x-empty-state icon="scale" :title="__('No let property in :year', ['year' => $year])" :text="__('As soon as a property is bought and let, its Anlage V appears here.')" />
            @else
                <section class="{{ $card }} p-5">
                    <p class="{{ $muted }}">{{ $overview['total'] < 0 ? __('Loss from letting :year', ['year' => $year]) : __('Income from letting :year', ['year' => $year]) }}</p>
                    <p class="mt-1 text-3xl font-semibold tabular-nums {{ $strong }}">{{ $euro($overview['total']) }}</p>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $overview['effect'] >= 0 ? __('Tax saving about :amount', ['amount' => $euro($overview['effect'])]) : __('Additional tax about :amount', ['amount' => $euro(-$overview['effect'])]) }}@if ($overview['forecast'] !== null && abs($overview['forecast'] - $overview['total']) >= 1) · {{ __('Expected by 31 December: :amount', ['amount' => $euro($overview['forecast'])]) }}@endif</p>
                    <ul class="mt-4 divide-y divide-gray-100 border-t border-gray-100 dark:divide-gray-700 dark:border-gray-700">
                        @foreach ($overview['rows'] as $row)
                            <li wire:key="tax-{{ $row['property']->id }}">
                                <a href="{{ route('real-estate.show', ['realEstate' => $row['property']->id, 'tab' => 'tax', 'year' => $year]) }}" wire:navigate class="-mx-2 flex min-h-14 items-center justify-between gap-3 rounded-lg px-2 py-2 hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                    <span class="min-w-0"><span class="block font-medium {{ $strong }}">{{ $row['property']->name }}</span><span class="block {{ $muted }}">{{ collect([
                                        $row['closed_on'] ? ($row['changed'] ? __('changed since closing') : __('closed on :date', ['date' => $day($row['closed_on'])])) : __('not closed yet'),
                                        $row['warnings'] ? trans_choice(':count hint|:count hints', $row['warnings']) : null,
                                    ])->filter()->implode(' · ') }}</span></span>
                                    <span class="flex shrink-0 items-center gap-2 font-semibold tabular-nums {{ $strong }}">{{ $euro($row['result']) }}<x-icon name="chevron-right" class="size-4 text-gray-400" /></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @if ($overview['owners'] !== [])
                        <p class="mt-3 {{ $muted }}">{{ __('Per owner: :list', ['list' => collect($overview['owners'])->map(fn ($result, $name) => $name.' '.$euro($result))->implode(' · ')]) }}</p>
                    @endif
                </section>
            @endif

            @foreach ($overview['sales'] as $row)
                <section class="{{ $card }} p-5" wire:key="sale-{{ $row['property']->id }}">
                    <h3 class="font-semibold {{ $strong }}">{{ __(':name sold', ['name' => $row['property']->name]) }}</h3>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $row['sale']['tax_free'] ? __('Gain :amount, tax-free.', ['amount' => $euro($row['sale']['gain'])]) : __('Gain :amount for Anlage SO.', ['amount' => $euro($row['sale']['gain'])]) }}</p>
                </section>
            @endforeach

            @if ($prepayments)
                <section class="{{ $card }} p-5" aria-labelledby="prepayments-heading">
                    <h3 id="prepayments-heading" class="font-semibold {{ $strong }}">{{ __('Prepayments') }}</h3>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                        {{ __(':amount in the year', ['amount' => $euro($prepayments['yearly'])]) }}@if ($prepayments['next']) · {{ __('next on :date', ['date' => $day($prepayments['next'])]) }}@endif
                    </p>
                    @if ($prepayments['difference'] !== null)
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ __('The tax office assumes :assumed from letting, :expected is likely.', ['assumed' => $euro($prepayments['assumed']), 'expected' => $euro($prepayments['expected'])]) }}</p>
                        <p class="mt-1 text-sm font-medium {{ $strong }}">{{ match ($prepayments['advice']) {
                            'lower' => __('You pay about :amount too much. You can ask the tax office to lower the prepayments.', ['amount' => $euro(-$prepayments['tax'])]),
                            'save' => __('Put aside about :amount for the additional payment.', ['amount' => $euro($prepayments['tax'])]),
                            default => __('That fits.'),
                        } }}</p>
                    @endif
                    @if ($prepayments['ignored'] < 0)<p class="mt-1 {{ $muted }}">{{ __('The loss of :amount from the year of the purchase only counts for the prepayments from next year on.', ['amount' => $euro(-$prepayments['ignored'])]) }}</p>@endif
                </section>
            @endif

            @if ($assessment)
                <section class="{{ $card }} p-5" aria-labelledby="assessment-heading">
                    <h3 id="assessment-heading" class="font-semibold {{ $strong }}">{{ __('Tax assessment') }}</h3>
                    @if ($assessment['matches'] !== null)
                        <p @class(['mt-1 text-sm font-medium', 'text-green-700 dark:text-green-400' => $assessment['matches'], 'text-red-700 dark:text-red-400' => ! $assessment['matches']])>{{ $assessment['matches'] ? '✓ '.__('The tax office took over your figures.') : __('The assessment has :assessed instead of :filed. The reason is in the explanations at its end.', ['assessed' => $euro($assessment['assessed']), 'filed' => $euro($assessment['filed'])]) }}</p>
                    @endif
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                        @if ($assessment['objected']) {{ __('Objection sent.') }}
                        @elseif ($assessment['days_left'] >= 0) {{ __('Objection possible until :date (:days days left).', ['date' => $day($assessment['objection_until']), 'days' => $assessment['days_left']]) }}
                        @else {{ __('The time for an objection ended on :date.', ['date' => $day($assessment['objection_until'])]) }} @endif
                        @if ($assessment['under_review']) {{ __('It is under review, so you can still ask for a change.') }} @endif
                    </p>
                    <p class="mt-1 {{ $muted }}">{{ __('Counts as received on :date.', ['date' => $day($assessment['announced_on'])]) }}</p>
                </section>
            @endif

            <details class="{{ $card }} group" @if ($errors->any() || (! $prepayments && ! $assessment)) open @endif>
                <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 px-5 py-3">
                    <span><span class="block font-semibold {{ $strong }}">{{ __('Letters from the tax office for :year', ['year' => $year]) }}</span><span class="block {{ $muted }}">{{ __('Only you see these entries.') }}</span></span>
                    <x-icon name="chevron-down" class="size-5 text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
                </summary>
                <form wire:submit="save" class="space-y-5 border-t border-gray-100 p-5 dark:border-gray-700">
                    @foreach ([
                        [__('Notice of prepayments'), [['prepayment', __('Prepayment per date').' (€)', 'decimal'], ['prepayment_income', __('Rental income it is based on').' (€)', 'text']]],
                        [__('Tax assessment'), [['notice_on', __('Date of the assessment'), 'date'], ['notice_income', __('Rental income in the assessment').' (€)', 'text'], ['objection_on', __('Objection sent on'), 'date']]],
                    ] as [$title, $fields])
                        <fieldset>
                            <legend class="text-sm font-medium {{ $strong }}">{{ $title }}</legend>
                            <div class="mt-1 grid gap-3 sm:grid-cols-2">
                                @foreach ($fields as [$key, $label, $type])
                                    <div>
                                        <x-input-label for="notice-{{ $key }}" :value="$label" />
                                        <input id="notice-{{ $key }}" @if ($type === 'date') type="date" @else inputmode="{{ $type }}" @endif wire:model="notice.{{ $key }}" class="{{ $input }}">
                                        <x-input-error :messages="$errors->get('notice.'.$key)" class="mt-1" />
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach
                    <label class="flex min-h-9 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="notice.under_review" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Issued under review (§ 164 AO)') }}</label>
                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                </form>
            </details>
        </div>
    </div>
</div>
