<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Transaction;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\MonthClosing;
use App\Support\Finance\TransactionReview;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Closing a month in about two minutes: unsorted bookings one after the other, then transfers and
 * duplicates, then the result.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: '')]
    public string $month = '';

    /** Also for all other bookings of the same payee. */
    public bool $remember = true;

    /** @var list<int> bookings put aside in this round */
    public array $skipped = [];

    #[Locked]
    public int $sorted = 0;

    /**
     * What the last answer changed, for "Undo".
     *
     * @var array{bookings: list<array{id: int, category: ?string, locked: bool}>, rule: ?array{pattern: string, before: ?string}}|null
     */
    #[Locked]
    public ?array $undo = null;

    private function closing(): MonthClosing
    {
        return new MonthClosing(Auth::user(), (int) $this->householdId);
    }

    private function booking(int $id): Transaction
    {
        return Transaction::where('user_id', Auth::id())->where('household_id', $this->householdId)->find($id) ?? abort(404);
    }

    public function updatedMonth(): void
    {
        $this->reset('skipped', 'sorted', 'undo');
    }

    public function assign(int $id, string $category): void
    {
        abort_unless(FinanceCategories::exists($category), 422);
        $this->undo = $this->closing()->assign($this->booking($id), $category, $this->remember);
        $count = count($this->undo['bookings']);
        $this->sorted += $count;
        $this->dispatch('toast', message: $count > 1 ? __(':count bookings: :category', ['count' => $count, 'category' => FinanceCategories::label($category)]) : FinanceCategories::label($category), action: ['label' => __('Undo'), 'event' => 'closing-undo']);
    }

    #[On('closing-undo')]
    public function takeBack(): void
    {
        if ($this->undo) {
            $this->closing()->undo($this->undo);
            $this->sorted = max(0, $this->sorted - count($this->undo['bookings']));
            $this->undo = null;
        }
    }

    public function skip(int $id): void
    {
        $this->skipped[] = $id;
    }

    public function confirmTransfer(int $out, int $in): void
    {
        foreach ([$out, $in] as $id) {
            $this->booking($id)->update(['category' => FinanceCategories::TRANSFER, 'category_locked' => true]);
        }
    }

    public function confirmDuplicate(int $keep, int $duplicate): void
    {
        $this->booking($duplicate)->update(['duplicate_of_id' => $this->booking($keep)->id]);
    }

    public function noPair(int $first, int $second): void
    {
        foreach ([$first, $second] as $id) {
            $this->booking($id)->update(['review_ignored_at' => now()]);
        }
    }

    public function close(): void
    {
        $this->closing()->close(MonthClosing::month($this->month));
        $this->dispatch('toast', message: __('Month closed.'));
        $this->dispatch('celebrate');
    }

    public function with(): array
    {
        $month = MonthClosing::month($this->month);
        $closing = $this->closing();
        $open = $closing->unclear($month)->reject(fn (Transaction $booking): bool => in_array($booking->id, $this->skipped, true))->values();
        $inMonth = fn (Transaction $booking): bool => $booking->booked_on->isSameMonth($month);
        $review = new TransactionReview;
        $transfers = $open->isEmpty() ? array_values(array_filter($review->transfers(Auth::user(), (int) $this->householdId), fn (array $pair): bool => $inMonth($pair['out']))) : [];
        $duplicates = $open->isEmpty() && $transfers === [] ? array_values(array_filter($review->duplicates(Auth::user(), (int) $this->householdId), fn (array $pair): bool => $inMonth($pair['duplicate']))) : [];
        $current = $open->first();

        return [
            'start' => $month,
            'months' => collect(range(0, 11))->map(fn (int $back) => today()->startOfMonth()->subMonths($back)),
            'open' => $open->count(),
            'current' => $current,
            'suggestions' => $current ? $closing->suggestions($current) : [],
            'categories' => collect(FinanceCategories::all())->filter(fn (array $category): bool => $category['group'] === 'transfer' || $category['group'] === 'savings' || ($category['group'] === 'income') === ($current !== null && $current->amount > 0)),
            'transfers' => $transfers,
            'duplicates' => $duplicates,
            'done' => $open->isEmpty() && $transfers === [] && $duplicates === [],
            'summary' => $closing->summary($month),
            'closed' => $closing->isClosed($month),
        ];
    }
}; ?>

@php
    $euro = fn (float $value, int $decimals = 0) => number_format($value, $decimals, ',', '.').' €';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $total = $sorted + count($skipped) + $open;
@endphp
<div>
    <x-slot name="header">
        <x-page-header :title="__('Month closing')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-xl space-y-5 px-4 sm:px-6">
            <div class="flex items-center justify-between gap-3">
                <a href="{{ route('finance.index') }}" wire:navigate class="min-h-10 py-2 text-sm text-gray-600 underline dark:text-gray-300">{{ __('Finances') }}</a>
                <select wire:change="$set('month', $event.target.value)" aria-label="{{ __('Month') }}" class="min-h-11 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                    @foreach ($months as $option)<option value="{{ $option->format('Y-m') }}" @selected($option->isSameMonth($start))>{{ $option->translatedFormat('F Y') }}</option>@endforeach
                </select>
            </div>

            @if ($current)
                <div>
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>{{ __('What was this?') }}</span><span class="tabular-nums">{{ trans_choice(':count left|:count left', $open) }}</span></div>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $total - $open }}" aria-valuemax="{{ $total }}" aria-label="{{ __('Progress') }}"><span class="block h-full rounded-full bg-indigo-600" style="width: {{ $total > 0 ? round(($total - $open) / $total * 100) : 0 }}%"></span></div>
                </div>
                <div wire:key="booking-{{ $current->id }}" x-data="e11Swipe({ onRight: () => $wire.assign({{ $current->id }}, '{{ $suggestions[0] ?? '' }}'), onLeft: () => $wire.skip({{ $current->id }}), leaveOnRight: true, leaveOnLeft: true })" class="relative overflow-hidden rounded-2xl">
                    <div class="absolute inset-0 flex items-center justify-between px-5 font-medium text-white" aria-hidden="true" :class="dx > 0 ? 'bg-emerald-600' : (dx < 0 ? 'bg-gray-500' : '')">
                        <span x-show="dx > 0" x-cloak>{{ \App\Support\Finance\FinanceCategories::label($suggestions[0] ?? 'other') }}</span>
                        <span x-show="dx < 0" x-cloak class="ms-auto">{{ __('Later') }}</span>
                    </div>
                    <section x-ref="content" style="touch-action: pan-y" x-on:pointerdown="start($event)" x-on:pointermove="move($event)" x-on:pointerup="end()" x-on:pointercancel="end()" class="{{ $card }} relative select-none">
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $current->booked_on->translatedFormat('l, j. F') }}{{ $current->account ? ' · '.$current->account->name : '' }}</p>
                        <p class="mt-2 text-xl font-semibold break-words text-gray-900 dark:text-gray-100">{{ $current->counterparty ?: __('Without a name') }}</p>
                        <p @class(['mt-1 text-3xl font-semibold tabular-nums', 'text-emerald-700 dark:text-emerald-300' => $current->amount > 0, 'text-gray-900 dark:text-gray-100' => $current->amount <= 0])>{{ $current->amount > 0 ? '+' : '' }}{{ $euro($current->amount, 2) }}</p>
                        @if ($current->purpose)<p class="mt-2 line-clamp-3 text-sm break-words text-gray-600 dark:text-gray-300">{{ $current->purpose }}</p>@endif
                    </section>
                </div>
                <div class="grid gap-2">
                    @foreach ($suggestions as $category)
                        <button type="button" wire:key="suggest-{{ $current->id }}-{{ $category }}" wire:click="assign({{ $current->id }}, '{{ $category }}')" wire:loading.attr="disabled" @class(['flex min-h-14 items-center gap-3 rounded-xl px-4 text-start font-medium', 'bg-indigo-600 text-white hover:bg-indigo-700' => $loop->first, 'bg-white text-gray-800 ring-1 ring-gray-200 ring-inset hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-100 dark:ring-gray-700 dark:hover:bg-gray-700' => ! $loop->first])><span class="text-xl" aria-hidden="true">{{ \App\Support\Finance\FinanceCategories::icon($category) }}</span>{{ \App\Support\Finance\FinanceCategories::label($category) }}</button>
                    @endforeach
                    <select wire:key="other-{{ $current->id }}" x-on:change="if ($event.target.value) $wire.assign({{ $current->id }}, $event.target.value)" aria-label="{{ __('Another category') }}" class="min-h-12 w-full rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('Another category') }} …</option>
                        @foreach ($categories as $key => $category)<option value="{{ $key }}">{{ $category['icon'] }} {{ $category['label'] }}</option>@endforeach
                    </select>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-x-4 text-sm">
                    <label class="flex min-h-11 items-center gap-2 text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="remember" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Always so for this payee') }}</label>
                    <button type="button" wire:click="skip({{ $current->id }})" class="min-h-11 text-gray-600 underline dark:text-gray-300">{{ __('Later') }}</button>
                </div>
                <p class="text-xs text-gray-500 sm:hidden dark:text-gray-400">{{ __('Swipe right for the first suggestion, left for later.') }}</p>
            @elseif ($transfers !== [] || $duplicates !== [])
                @php([$pair, $isTransfer] = $transfers !== [] ? [$transfers[0], true] : [$duplicates[0], false])
                @php([$first, $second] = $isTransfer ? [$pair['out'], $pair['in']] : [$pair['keep'], $pair['duplicate']])
                <section wire:key="pair-{{ $first->id }}-{{ $second->id }}" class="{{ $card }}">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $isTransfer ? __('Just moved between your accounts?') : __('Is this one booked twice?') }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $isTransfer ? __('Then it is neither income nor expense.') : __('Then the second one no longer counts.') }}</p>
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ([$first, $second] as $booking)
                            <li class="flex gap-3 py-3 text-sm"><span class="min-w-0 flex-1"><span class="block font-medium break-words text-gray-900 dark:text-gray-100">{{ $booking->counterparty ?: $booking->purpose }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $booking->booked_on->format('d.m.Y') }}{{ $booking->account ? ' · '.$booking->account->name : '' }}</span></span><span class="shrink-0 font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($booking->amount, 2) }}</span></li>
                        @endforeach
                    </ul>
                    <div class="mt-3 grid grid-cols-2 gap-2">
                        <button type="button" wire:click="{{ $isTransfer ? 'confirmTransfer' : 'confirmDuplicate' }}({{ $first->id }}, {{ $second->id }})" class="min-h-12 rounded-xl bg-indigo-600 font-medium text-white hover:bg-indigo-700">{{ __('Yes') }}</button>
                        <button type="button" wire:click="noPair({{ $first->id }}, {{ $second->id }})" class="min-h-12 rounded-xl font-medium text-gray-800 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-100 dark:ring-gray-700 dark:hover:bg-gray-700">{{ __('No') }}</button>
                    </div>
                </section>
            @endif

            @if ($done)
                <section class="{{ $card }}">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('That was :month', ['month' => $start->translatedFormat('F')]) }}</h2>
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $summary['saved'] >= 0 ? __('Left over') : __('Spent more than earned') }}</p>
                    <p @class(['text-4xl font-semibold tabular-nums', 'text-emerald-700 dark:text-emerald-300' => $summary['saved'] >= 0, 'text-amber-700 dark:text-amber-300' => $summary['saved'] < 0])>{{ $euro(abs($summary['saved'])) }}</p>
                    <dl class="mt-4 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @foreach ([[__('Earned'), $summary['income']], [__('Expenses'), $summary['expenses']], [__('Usual expenses'), $summary['usual']]] as [$label, $value])
                            @continue($label === __('Usual expenses') && $value <= 0)
                            <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">{{ $label }}</dt><dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($value) }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($summary['changes'] !== [])
                        <h3 class="mt-4 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Different from usual') }}</h3>
                        <ul class="mt-1 text-sm">
                            @foreach ($summary['changes'] as $row)
                                <li class="flex justify-between gap-3 py-1.5"><span class="min-w-0 break-words text-gray-700 dark:text-gray-300">{{ $row['icon'] }} {{ $row['label'] }}</span><span class="shrink-0 tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['amount']) }} <span class="text-gray-500 dark:text-gray-400">({{ $row['amount'] > $row['usual'] ? '+' : '−' }}{{ $euro(abs($row['amount'] - $row['usual'])) }})</span></span></li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($skipped !== [])<p class="mt-4 text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':count booking put aside.|:count bookings put aside.', count($skipped)) }} <button type="button" wire:click="$set('skipped', [])" class="underline">{{ __('Sort now') }}</button></p>@endif
                    <div class="mt-5">
                        @if ($closed)
                            <p class="font-medium text-emerald-700 dark:text-emerald-300">✓ {{ __('Month is closed') }}</p>
                        @else
                            <button type="button" wire:click="close" class="min-h-12 w-full rounded-xl bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ __('Close month') }}</button>
                        @endif
                        <a href="{{ route('finance.index', ['period' => \App\Support\Finance\FinancePeriod::CUSTOM, 'from' => $start->toDateString(), 'to' => $start->copy()->endOfMonth()->toDateString()]) }}" wire:navigate class="mt-3 block text-center text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Full report') }}</a>
                    </div>
                </section>
            @endif
        </div>
    </div>
</div>
