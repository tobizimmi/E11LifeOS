<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\RealEstate\EstateReceipts;
use App\Support\RealEstate\RealEstateLink;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Searches invoices and documents, of one property or of all of them.
 */
new class extends Component
{
    use InteractsWithHousehold;

    private const PAGE = 50;

    #[Locked]
    public ?int $realEstateId = null;

    #[Url(as: 'q', except: '')]
    public string $term = '';

    #[Url(as: 'property', except: 0)]
    public int $estate = 0;

    #[Url(as: 'receipt_year', except: 0)]
    public int $year = 0;

    #[Url(as: 'show', except: 'all')]
    public string $filter = 'all';

    public int $limit = self::PAGE;

    public function mount(?int $realEstateId = null): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
    }

    public function updated(string $property): void
    {
        if ($property !== 'limit') {
            $this->limit = self::PAGE;
        }
    }

    public function more(): void
    {
        $this->limit += self::PAGE;
    }

    public function with(): array
    {
        $householdId = (int) $this->householdId;

        return [
            'result' => EstateReceipts::search(Auth::user(), $householdId, ['term' => $this->term, 'estate' => $this->realEstateId ?? ($this->estate ?: null), 'year' => $this->year ?: null, 'filter' => in_array($this->filter, EstateReceipts::FILTERS, true) ? $this->filter : 'all']),
            'estates' => $this->realEstateId ? [] : RealEstateLink::properties(Auth::user(), $householdId)->pluck('name', 'id')->all(),
        ];
    }
}; ?>

@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $select = 'min-h-10 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $entries = array_slice($result['entries'], 0, $limit);
@endphp

<div class="space-y-4">
    <div class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
        <input type="search" wire:model.live.debounce.300ms="term" placeholder="{{ __('Company, number, trade, date or amount') }}" aria-label="{{ __('Search receipts') }}" class="block min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
        <div class="flex flex-wrap gap-2">
            @if (count($estates) > 1)<select wire:model.live="estate" aria-label="{{ __('Object') }}" class="{{ $select }} min-w-0 max-w-full"><option value="0">{{ __('All properties') }}</option>@foreach ($estates as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@endif
            <select wire:model.live="year" aria-label="{{ __('Year') }}" class="{{ $select }}"><option value="0">{{ __('All years') }}</option>@foreach ($result['years'] as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</select>
            <select wire:model.live="filter" aria-label="{{ __('Show') }}" class="{{ $select }}">@foreach (['all' => __('Everything'), 'missing' => __('Without a receipt'), 'refunds' => __('Refunds'), 'documents' => __('Only documents')] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            @if ($realEstateId && $year)<a href="{{ route('real-estate.receipts-zip', ['realEstate' => $realEstateId, 'year' => $year]) }}" class="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-indigo-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-indigo-400 dark:ring-gray-600 dark:hover:bg-gray-700">{{ __('Receipts :year as ZIP', ['year' => $year]) }}</a>@endif
        </div>
    </div>

    <p class="px-1 text-sm text-gray-600 dark:text-gray-400" role="status">
        @if ($result['similar']) {{ __('Nothing matches exactly. This is spelled alike:') }}
        @else {{ trans_choice(':count entry|:count entries', count($result['entries'])) }}@if ($result['total'] != 0) · {{ $euro($result['total']) }}@endif @endif
    </p>

    @if ($entries === [])
        <p class="rounded-2xl bg-white p-8 text-center text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ $term !== '' ? __('Nothing found. Try fewer words.') : __('Receipts show up here as soon as you add invoices or documents.') }}</p>
    @else
        <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
            @foreach ($entries as $entry)
                <li wire:key="{{ $entry['type'] }}-{{ $entry['id'] }}" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <a href="{{ $entry['url'] }}" wire:navigate class="min-w-0 flex-1 rounded-sm hover:underline">
                            <span class="block break-words font-medium text-gray-900 dark:text-gray-100"><span aria-hidden="true">{{ $entry['icon'] }}</span> {{ $entry['title'] }}</span>
                            <span class="block break-words text-sm text-gray-600 dark:text-gray-400">{{ implode(' · ', array_filter([\Illuminate\Support\Carbon::parse($entry['date'])->format('d.m.Y'), $entry['hint'], $realEstateId ? null : $entry['estate']])) }}</span>
                        </a>
                        @if ($entry['amount'] !== null)<span @class(['shrink-0 font-medium tabular-nums', 'text-green-700 dark:text-green-400' => $entry['amount'] < 0, 'text-gray-900 dark:text-gray-100' => $entry['amount'] >= 0])>{{ $euro($entry['amount']) }}</span>@endif
                    </div>
                    @if ($entry['files'] !== [])
                        <div class="mt-1 flex flex-wrap gap-x-4">
                            @foreach ($entry['files'] as $file)<a href="{{ $file['url'] }}" target="_blank" rel="noopener" class="inline-flex min-h-10 max-w-full items-center gap-1 text-sm text-indigo-600 hover:underline dark:text-indigo-400"><span aria-hidden="true">📎</span><span class="truncate">{{ $entry['type'] === 'document' ? __('Open') : $file['title'] }}</span></a>@endforeach
                        </div>
                    @elseif (! $entry['helper'])
                        <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">{{ __('No receipt yet') }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
        @if (count($result['entries']) > $limit)<x-secondary-button type="button" wire:click="more" class="min-h-10">{{ __('Show more') }}</x-secondary-button>@endif
    @endif
</div>
