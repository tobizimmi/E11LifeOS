<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Quote;
use App\Models\QuoteComparison;
use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\TradeQuotes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Quotes of the craftsmen per trade: add, compare with the budget, commission, turn into an invoice.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    public ?int $addingTo = null;

    /** @var array{vendor: string, amount: string, valid_until: string, notes: string} */
    public array $quote = ['vendor' => '', 'amount' => '', 'valid_until' => '', 'notes' => ''];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function item(?int $id): RealEstateBudgetItem
    {
        return RealEstateBudgetItem::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    private function find(int $id): Quote
    {
        $items = RealEstateBudgetItem::where('real_estate_id', $this->realEstate()->id)->pluck('id');

        return Quote::whereIn('quote_comparison_id', QuoteComparison::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereIn('budget_item_id', $items)->select('id'))->findOrFail($id);
    }

    #[On('trades-changed')]
    public function refreshTrades(): void {}

    public function addTo(int $itemId): void
    {
        $this->resetValidation();
        $this->addingTo = $this->addingTo === $itemId ? null : $this->item($itemId)->id;
        $this->reset('quote');
    }

    public function save(): void
    {
        $item = $this->item($this->addingTo);
        $values = ['amount' => AmountInput::normalise($this->quote['amount'])] + $this->quote;
        $data = Validator::make(['quote' => array_map(fn (string $value) => $value === '' ? null : $value, $values)], TradeQuotes::rules('quote.'), attributes: ['quote.vendor' => __('Company'), 'quote.amount' => __('Amount (€)'), 'quote.valid_until' => __('Valid until')])->validate()['quote'];
        TradeQuotes::add($item, $data, Auth::user());
        $this->reset('quote', 'addingTo');
        $this->dispatch('budget-changed');
    }

    public function choose(int $id): void
    {
        $quote = $this->find($id);
        $quote->comparison->choose($quote->comparison->chosen_quote_id === $quote->id ? null : $quote);
        $this->dispatch('budget-changed');
    }

    public function delete(int $id): void
    {
        $quote = $this->find($id);

        if ($quote->comparison->chosen_quote_id === $quote->id) {
            $quote->comparison->choose(null);
        }

        $this->deleteWithUndo($quote);
    }

    public function with(): array
    {
        return ['rows' => TradeQuotes::overview($this->realEstate(), Auth::user())];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
@endphp

<div>
    @if ($rows !== [])
        <section class="rounded-2xl bg-white shadow-xs dark:bg-gray-800" aria-labelledby="quotes-heading">
            <div class="px-5 pt-4">
                <h3 id="quotes-heading" class="font-semibold text-gray-900 dark:text-gray-100">⚖️ {{ __('Quotes by trade') }}</h3>
                <p class="{{ $muted }}">{{ __('Commission the quote you take. Company and price move into the budget.') }}</p>
            </div>
            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($rows as $row)
                    <li wire:key="trade-{{ $row['item']->id }}" class="px-5 py-3">
                        <div class="flex flex-wrap items-center justify-between gap-x-4">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-900 dark:text-gray-100">{{ $row['item']->title }}</p>
                                <p class="{{ $muted }}">{{ collect([
                                    $row['item']->planned_amount > 0 ? __('Budget :amount', ['amount' => $euro($row['item']->planned_amount)]) : null,
                                    $row['chosen'] ? null : ($row['quotes'] === [] ? __('no quote yet') : null),
                                    $row['to_budget'] !== null && $row['to_budget'] != 0 ? ($row['to_budget'] > 0 ? __('the cheapest is :amount above it', ['amount' => $euro($row['to_budget'])]) : __('the cheapest is :amount below it', ['amount' => $euro(-$row['to_budget'])])) : null,
                                    ! $row['chosen'] && $row['spread'] > 0 ? __(':amount between the quotes', ['amount' => $euro($row['spread'])]) : null,
                                ])->filter()->implode(' · ') }}</p>
                            </div>
                            <button type="button" wire:click="addTo({{ $row['item']->id }})" class="inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 dark:text-indigo-400">{{ __('Add quote') }}</button>
                        </div>

                        @if ($row['quotes'] !== [])
                            <ul class="mt-1 space-y-1">
                                @foreach ($row['quotes'] as $offer)
                                    @php $chosen = $row['chosen']?->id === $offer->id; @endphp
                                    <li wire:key="quote-{{ $offer->id }}" @class(['flex flex-wrap items-center gap-x-3 rounded-lg px-3 py-1 text-sm', 'bg-emerald-50 dark:bg-emerald-900/20' => $chosen, 'bg-gray-50 dark:bg-gray-900/50' => ! $chosen])>
                                        <span class="min-w-0 flex-1 basis-40 py-1">
                                            <span class="block text-gray-900 dark:text-gray-100">{{ $offer->vendor }}</span>
                                            @php $facts = collect([$chosen ? __('commissioned') : null, ! $chosen && count($row['quotes']) > 1 && $row['cheapest']?->id === $offer->id ? __('cheapest') : null, $offer->valid_until && ! $chosen ? ($offer->isExpired() ? __('expired :date', ['date' => $offer->valid_until->format('d.m.Y')]) : __('valid until :date', ['date' => $offer->valid_until->format('d.m.Y')])) : null, $offer->notes])->filter(); @endphp
                                            @if ($facts->isNotEmpty())<span class="block {{ $muted }}">{{ $facts->implode(' · ') }}</span>@endif
                                        </span>
                                        <span class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $offer->amount !== null ? $euro($offer->amount) : '–' }}</span>
                                        <span class="flex items-center gap-1">
                                            @if ($chosen)
                                                <button type="button" wire:click="$dispatch('invoice-for-trade', { itemId: {{ $row['item']->id }} })" class="inline-flex min-h-11 items-center px-2 font-medium text-indigo-600 dark:text-indigo-400">{{ __('Enter invoice') }}</button>
                                                <button type="button" wire:click="choose({{ $offer->id }})" class="inline-flex min-h-11 items-center px-2 text-gray-600 dark:text-gray-300">{{ __('Take back') }}</button>
                                            @elseif (! $row['chosen'])
                                                <button type="button" wire:click="choose({{ $offer->id }})" class="inline-flex min-h-11 items-center px-2 font-medium text-indigo-600 dark:text-indigo-400">{{ __('Commission') }}</button>
                                            @endif
                                            <button type="button" wire:click="delete({{ $offer->id }})" class="inline-flex size-11 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Delete the quote of :vendor', ['vendor' => $offer->vendor]) }}"><x-icon name="x-mark" class="size-5" /></button>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            <a href="{{ route('quotes.show', $row['comparison']) }}" wire:navigate class="inline-flex min-h-11 items-center text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Pros, cons and documents') }}</a>
                        @endif

                        @if ($addingTo === $row['item']->id)
                            <form wire:submit="save" class="mt-2 grid gap-3 rounded-xl bg-gray-50 p-4 sm:grid-cols-2 lg:grid-cols-4 dark:bg-gray-900/50" x-data x-init="$el.querySelector('input')?.focus()">
                                <div>
                                    <x-input-label for="quote-vendor" :value="__('Company')" />
                                    <input id="quote-vendor" wire:model="quote.vendor" maxlength="255" class="{{ $input }}">
                                    <x-input-error :messages="$errors->get('quote.vendor')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label unit for="quote-amount" :value="__('Amount (€)')" />
                                    <span class="e11-unit" data-unit="€"><input id="quote-amount" inputmode="decimal" wire:model="quote.amount" class="{{ $input }}"></span>
                                    <x-input-error :messages="$errors->get('quote.amount')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="quote-valid" :value="__('Valid until')" />
                                    <input id="quote-valid" type="date" wire:model="quote.valid_until" class="{{ $input }}">
                                    <x-input-error :messages="$errors->get('quote.valid_until')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="quote-notes" :value="__('Notes')" />
                                    <input id="quote-notes" wire:model="quote.notes" class="{{ $input }}">
                                </div>
                                <div class="flex gap-2 sm:col-span-2 lg:col-span-4">
                                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                                    <x-secondary-button type="button" wire:click="$set('addingTo', null)">{{ __('Cancel') }}</x-secondary-button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
