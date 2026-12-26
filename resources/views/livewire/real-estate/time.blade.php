<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use App\Models\RealEstateTimeEntry;
use App\Support\QrCode;
use App\Support\RealEstate\HelperTime;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Helpers' hours of a property: who is clocked in, what has to be checked, the hours and costs per
 * month, the helpers with rate and PIN, and the link to the time clock.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    /** "YYYY-MM" or empty for all months. */
    #[Url(as: 'month', except: '')]
    public string $month = '';

    /** @var array<string, mixed>|null */
    public ?array $entry = null;

    #[Locked]
    public ?int $entryId = null;

    /** @var array<string, mixed>|null */
    public ?array $helper = null;

    #[Locked]
    public ?int $helperId = null;

    #[Locked]
    public ?int $shownPinId = null;

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function findEntry(int $id): RealEstateTimeEntry
    {
        return RealEstateTimeEntry::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    private function findHelper(int $id): RealEstateHelper
    {
        return RealEstateHelper::where('real_estate_id', $this->realEstate()->id)->findOrFail($id);
    }

    private function number(mixed $value): string
    {
        $value = trim(str_replace(['€', ' '], '', (string) $value));

        return str_contains($value, ',') ? str_replace(['.', ','], ['', '.'], $value) : $value;
    }

    /**
     * Runs a change and shows why it was refused (e.g. hours that are already paid).
     */
    private function attempt(callable $change): void
    {
        try {
            $change();
        } catch (ValidationException $exception) {
            $this->dispatch('toast', message: collect($exception->errors())->flatten()->first());
        }
    }

    // ── Entries ──────────────────────────────────────────────────────────

    public function decide(int $id, string $status): void
    {
        abort_unless(in_array($status, RealEstateTimeEntry::STATUSES, true), 422);
        $this->attempt(fn () => HelperTime::decide([$this->findEntry($id)], $status, Auth::user()));
    }

    public function approveAll(): void
    {
        $entries = RealEstateTimeEntry::where('real_estate_id', $this->realEstate()->id)->where('status', RealEstateTimeEntry::PENDING)->whereNotNull('ended_at')->get()
            ->reject(fn (RealEstateTimeEntry $entry) => $entry->isLong());
        $count = HelperTime::decide($entries, RealEstateTimeEntry::APPROVED, Auth::user());
        $this->dispatch('toast', message: trans_choice(':count entry approved.|:count entries approved.', $count));
    }

    public function newEntry(): void
    {
        $this->resetValidation();
        $helper = $this->realEstate()->helpers()->where('active', true)->first();
        $this->entryId = null;
        $this->entry = ['helper_id' => (string) $helper?->id, 'date' => today()->toDateString(), 'start' => '08:00', 'end' => '12:00', 'break_minutes' => '0', 'budget_item_id' => '', 'donated' => false, 'note' => ''];
    }

    public function editEntry(int $id): void
    {
        $this->resetValidation();
        $entry = $this->findEntry($id);
        $this->entryId = $entry->id;
        $this->entry = [
            'helper_id' => (string) $entry->helper_id,
            'date' => $entry->started_at->toDateString(),
            'start' => $entry->started_at->format('H:i'),
            'end' => ($entry->ended_at ?? now())->format('H:i'),
            'break_minutes' => (string) $entry->break_minutes,
            'budget_item_id' => (string) $entry->budget_item_id,
            'donated' => $entry->donated,
            'note' => (string) $entry->note,
        ];
    }

    public function saveEntry(): void
    {
        $realEstate = $this->realEstate();
        $data = $this->validate([
            'entry.helper_id' => ['required', Rule::exists('real_estate_helpers', 'id')->where('real_estate_id', $realEstate->id)],
            'entry.date' => ['required', 'date'],
            'entry.start' => ['required', 'date_format:H:i'],
            'entry.end' => ['required', 'date_format:H:i'],
            'entry.break_minutes' => ['nullable', 'integer', 'min:0', 'max:'.HelperTime::MAX_BREAK],
            'entry.budget_item_id' => ['nullable', Rule::exists('real_estate_budget_items', 'id')->where('real_estate_id', $realEstate->id)],
            'entry.donated' => ['boolean'],
            'entry.note' => ['nullable', 'string', 'max:500'],
        ], attributes: ['entry.helper_id' => __('Helper'), 'entry.date' => __('Date'), 'entry.start' => __('Start'), 'entry.end' => __('End'), 'entry.break_minutes' => __('Break'), 'entry.note' => __('Note')])['entry'];

        try {
            HelperTime::save($realEstate, HelperTime::fromForm($data), Auth::user(), $this->entryId ? $this->findEntry($this->entryId) : null);
        } catch (ValidationException $exception) {
            $fields = ['started_at' => 'entry.start', 'ended_at' => 'entry.end', 'break_minutes' => 'entry.break_minutes', 'entry' => 'entry.start'];

            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn (array $messages, string $key) => [$fields[$key] ?? $key => $messages])->all());
        }

        $this->reset('entry', 'entryId');
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function deleteEntry(int $id): void
    {
        $entry = $this->findEntry($id);
        $this->attempt(function () use ($entry): void {
            $helper = $entry->helper;
            $month = $entry->started_at->format('Y-m');
            HelperTime::release($entry);
            $this->deleteWithUndo($entry);
            $helper && HelperTime::syncInvoices($helper, $month);
            $this->reset('entry', 'entryId');
        });
    }

    public function bookMissing(): void
    {
        HelperTime::bookMissing($this->realEstate());
        $this->dispatch('toast', message: __('Carried over into the budget.'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    public function newHelper(): void
    {
        $this->resetValidation();
        $this->helperId = null;
        $this->helper = ['name' => '', 'hourly_rate' => '', 'budget_item_id' => '', 'active' => true];
    }

    public function editHelper(int $id): void
    {
        $this->resetValidation();
        $helper = $this->findHelper($id);
        $this->helperId = $helper->id;
        $this->helper = ['name' => $helper->name, 'hourly_rate' => $helper->hourly_rate > 0 ? number_format($helper->hourly_rate, 2, ',', '') : '', 'budget_item_id' => (string) $helper->budget_item_id, 'active' => $helper->active];
    }

    public function saveHelper(): void
    {
        $realEstate = $this->realEstate();
        $this->helper['name'] = trim((string) ($this->helper['name'] ?? ''));
        $this->helper['hourly_rate'] = $this->number($this->helper['hourly_rate'] ?? '');
        $data = $this->validate([
            'helper.name' => ['required', 'string', 'max:80'],
            'helper.hourly_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'helper.budget_item_id' => ['nullable', Rule::exists('real_estate_budget_items', 'id')->where('real_estate_id', $realEstate->id)],
            'helper.active' => ['boolean'],
        ], attributes: ['helper.name' => __('Name'), 'helper.hourly_rate' => __('Hourly rate')])['helper'];
        $attributes = ['name' => $data['name'], 'hourly_rate' => (float) ($data['hourly_rate'] ?: 0), 'budget_item_id' => $data['budget_item_id'] ?: null];

        if ($this->helperId) {
            HelperTime::updateHelper($this->findHelper($this->helperId), $attributes + ['active' => $data['active']]);
        } else {
            $this->shownPinId = HelperTime::addHelper($realEstate, $attributes, Auth::user())->id;
        }

        $this->reset('helper', 'helperId');
    }

    public function showPin(int $id): void
    {
        $this->shownPinId = $this->shownPinId === $id ? null : $this->findHelper($id)->id;
    }

    public function renewPin(int $id): void
    {
        $helper = $this->findHelper($id);
        $helper->update(['pin' => HelperTime::newPin($this->realEstate())]);
        $this->shownPinId = $helper->id;
    }

    /**
     * Only helpers without hours can be deleted; the others are switched off.
     */
    public function deleteHelper(int $id): void
    {
        $helper = $this->findHelper($id);
        abort_if($helper->entries()->exists(), 422);
        $this->deleteWithUndo($helper);
        $this->reset('helper', 'helperId');
    }

    // ── Time clock ───────────────────────────────────────────────────────

    public function openClock(): void
    {
        $this->realEstate()->update(['clock_token' => Str::random(32)]);
    }

    public function closeClock(): void
    {
        $this->realEstate()->update(['clock_token' => null]);
    }

    public function toggleClockOption(string $option): void
    {
        abort_unless(in_array($option, ['clock_registration', 'clock_ranking'], true), 422);
        $realEstate = $this->realEstate();
        $realEstate->update([$option => ! $realEstate->getAttribute($option)]);
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();
        $month = preg_match('/^\d{4}-\d{2}$/', $this->month) ? $this->month : null;
        $token = $realEstate->getAttribute('clock_token');
        $url = is_string($token) && $token !== '' ? route('real-estate.clock', ['token' => $token]) : null;

        return HelperTime::overview($realEstate, $month) + [
            'realEstate' => $realEstate,
            'clockUrl' => $url,
            'clockQr' => $url ? QrCode::svg($url, 180) : null,
            'items' => $realEstate->budgetItems()->get(),
            'statuses' => RealEstateTimeEntry::statusLabels(),
        ];
    }
}; ?>

@php
    $hours = fn (int $minutes) => \App\Support\RealEstate\HelperTime::hours($minutes);
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
    $monthName = fn (string $value) => \Illuminate\Support\Carbon::parse($value.'-01')->translatedFormat('F Y');
@endphp

<div class="space-y-5">
    @if ($helpers->isEmpty() && ! $helper)
        <x-empty-state icon="clock" :title="__('Who helps on the building site?')" :text="__('Add your helpers with their hourly rate. They clock in with their phone, you check the hours, and the costs go into the budget.')">
            <x-primary-button type="button" wire:click="newHelper">{{ __('Add a helper') }}</x-primary-button>
        </x-empty-state>
    @else
        <section class="{{ $card }} p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $hours($totals['minutes']) }} h</p>
                    <p class="mt-1 {{ $muted }}">
                        {{ __(':amount labour cost', ['amount' => $euro($totals['cost'])]) }}@if ($totals['donated_minutes'] > 0) · {{ __(':hours h donated (worth :amount)', ['hours' => $hours($totals['donated_minutes']), 'amount' => $euro($totals['donated_worth'])]) }}@endif
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($months !== [])
                        <label class="sr-only" for="time-month">{{ __('Month') }}</label>
                        <select id="time-month" wire:model.live="month" class="min-h-11 rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                            <option value="">{{ __('All months') }}</option>
                            @foreach ($months as $value)
                                <option value="{{ $value }}">{{ $monthName($value) }}</option>
                            @endforeach
                        </select>
                    @endif
                    @if ($helpers->isNotEmpty())
                        <x-primary-button type="button" wire:click="newEntry" class="min-h-11">{{ __('Add hours') }}</x-primary-button>
                    @endif
                </div>
            </div>
            @if ($unbooked > 0)
                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-amber-50 px-4 py-2 dark:bg-amber-950/40">
                    <p class="text-sm text-amber-900 dark:text-amber-200">{{ trans_choice(':count approved entry is not in the budget yet.|:count approved entries are not in the budget yet.', $unbooked) }}</p>
                    <button type="button" wire:click="bookMissing" class="{{ $textLink }}">{{ __('Carry over') }}</button>
                </div>
            @endif
        </section>
    @endif

    @if ($entry !== null)
        <form wire:submit="saveEntry" class="{{ $card }} p-5" aria-labelledby="time-entry-heading">
            <h3 id="time-entry-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ $entryId ? __('Edit hours') : __('Add hours') }}</h3>
            <div class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="col-span-2 sm:col-span-1">
                    <x-input-label for="entry-helper" :value="__('Helper')" />
                    <select id="entry-helper" wire:model="entry.helper_id" class="{{ $input }}">
                        @foreach ($helpers as $row)
                            <option value="{{ $row['helper']->id }}">{{ $row['helper']->name }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('entry.helper_id')" class="mt-1" />
                </div>
                <div class="col-span-2 sm:col-span-1">
                    <x-input-label for="entry-date" :value="__('Date')" />
                    <input id="entry-date" type="date" wire:model="entry.date" max="{{ today()->toDateString() }}" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('entry.date')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="entry-start" :value="__('Start')" />
                    <input id="entry-start" type="time" wire:model="entry.start" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('entry.start')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="entry-end" :value="__('End')" />
                    <input id="entry-end" type="time" wire:model="entry.end" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('entry.end')" class="mt-1" />
                </div>
                <div>
                    <x-input-label unit for="entry-break" :value="__('Break (min)')" />
                    <span class="e11-unit" data-unit="min"><input id="entry-break" type="number" min="0" max="600" inputmode="numeric" wire:model="entry.break_minutes" class="{{ $input }}"></span>
                    <x-input-error :messages="$errors->get('entry.break_minutes')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="entry-item" :value="__('Trade')" />
                    <select id="entry-item" wire:model="entry.budget_item_id" class="{{ $input }}">
                        <option value="">{{ __('As set for the helper') }}</option>
                        @foreach ($items as $item)
                            <option value="{{ $item->id }}">{{ $item->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-span-2">
                    <x-input-label for="entry-note" :value="__('Note')" />
                    <input id="entry-note" wire:model="entry.note" maxlength="500" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('entry.note')" class="mt-1" />
                </div>
            </div>
            <label class="mt-3 flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                <input type="checkbox" wire:model="entry.donated" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">
                {{ __('Donated (no payment)') }}
            </label>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <x-primary-button>{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('entry', null)">{{ __('Cancel') }}</x-secondary-button>
                @if ($entryId)
                    <button type="button" wire:click="deleteEntry({{ $entryId }})" class="ms-auto inline-flex min-h-11 items-center text-sm text-red-600 dark:text-red-400">{{ __('Delete') }}</button>
                @endif
            </div>
        </form>
    @endif

    @if ($running->isNotEmpty())
        <section class="{{ $card }}" aria-labelledby="time-running-heading" wire:poll.60s.visible>
            <h3 id="time-running-heading" class="px-5 pt-4 font-semibold text-gray-900 dark:text-gray-100">{{ __('Clocked in now') }}</h3>
            <ul class="divide-y divide-gray-100 px-5 pb-2 dark:divide-gray-700">
                @foreach ($running as $row)
                    <li wire:key="running-{{ $row->id }}" class="flex items-center justify-between gap-3 py-2">
                        <span>
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $row->helper?->name }}</span>
                            <span class="block {{ $muted }}">{{ $row->started_at->isToday() ? __('since :time', ['time' => $row->started_at->format('H:i')]) : __('since :date, :time', ['date' => $row->started_at->format('d.m.'), 'time' => $row->started_at->format('H:i')]) }}@if ($row->isLong()) · <span class="text-amber-700 dark:text-amber-300">{{ __('probably forgot to clock out') }}</span>@endif</span>
                        </span>
                        <button type="button" wire:click="editEntry({{ $row->id }})" class="{{ $textLink }}">{{ __('Enter the end') }}</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($pending->isNotEmpty())
        <section class="{{ $card }}" aria-labelledby="time-pending-heading">
            <div class="flex items-center justify-between gap-3 px-5 pt-3">
                <h3 id="time-pending-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('To be checked') }} <span class="font-normal text-gray-500">{{ $pending->count() }}</span></h3>
                @if ($pending->reject(fn ($entry) => $entry->isLong())->count() > 1)
                    <button type="button" wire:click="approveAll" class="{{ $textLink }}">{{ __('Approve all') }}</button>
                @endif
            </div>
            <ul class="divide-y divide-gray-100 px-5 pb-2 dark:divide-gray-700">
                @foreach ($pending as $row)
                    <li wire:key="pending-{{ $row->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-3">
                        <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                            <p class="font-medium text-gray-900 dark:text-gray-100">{{ $row->helper?->name }} · {{ $hours($row->minutes) }} h</p>
                            <p class="{{ $muted }}">{{ $row->started_at->translatedFormat('D, d.m.') }} {{ $row->started_at->format('H:i') }}–{{ $row->ended_at->format('H:i') }}@if ($row->break_minutes) · {{ __(':count min break', ['count' => $row->break_minutes]) }}@endif · {{ $row->donated ? __('donated') : $euro($row->worth()) }}@if ($row->isLong()) · <span class="text-amber-700 dark:text-amber-300">{{ __('unusually long') }}</span>@endif</p>
                            @if ($row->note)<p class="text-sm text-gray-700 dark:text-gray-300">{{ $row->note }}</p>@endif
                        </div>
                        <div class="ms-auto flex items-center gap-4">
                            <button type="button" wire:click="editEntry({{ $row->id }})" class="{{ $textLink }}">{{ __('Edit') }}</button>
                            <button type="button" wire:click="decide({{ $row->id }}, 'rejected')" class="inline-flex min-h-11 items-center text-sm text-red-600 dark:text-red-400">{{ __('Reject') }}</button>
                            <x-primary-button type="button" wire:click="decide({{ $row->id }}, 'approved')">{{ __('Approve hours') }}</x-primary-button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($helpers->isNotEmpty() || $helper !== null)
        <section class="{{ $card }}" aria-labelledby="time-helpers-heading">
            <div class="flex items-center justify-between gap-3 px-5 pt-3">
                <h3 id="time-helpers-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Helpers') }}</h3>
                <button type="button" wire:click="newHelper" class="{{ $textLink }}">{{ __('Add a helper') }}</button>
            </div>

            @if ($helper !== null)
                <form wire:submit="saveHelper" class="mx-5 mb-3 grid gap-3 rounded-xl bg-gray-50 p-4 sm:grid-cols-3 dark:bg-gray-900/50">
                    <div>
                        <x-input-label for="helper-name" :value="__('Name')" />
                        <input id="helper-name" wire:model="helper.name" maxlength="80" class="{{ $input }}" required>
                        <x-input-error :messages="$errors->get('helper.name')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="helper-rate" :value="__('Hourly rate (€, empty = unpaid)')" />
                        <input id="helper-rate" inputmode="decimal" wire:model="helper.hourly_rate" class="{{ $input }}">
                        <x-input-error :messages="$errors->get('helper.hourly_rate')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="helper-item" :value="__('Costs go to')" />
                        <select id="helper-item" wire:model="helper.budget_item_id" class="{{ $input }}">
                            <option value="">{{ __('No trade') }}</option>
                            @foreach ($items as $item)
                                <option value="{{ $item->id }}">{{ $item->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 sm:col-span-3">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="$set('helper', null)">{{ __('Cancel') }}</x-secondary-button>
                        @if ($helperId)
                            <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="helper.active" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">{{ __('Can clock in') }}</label>
                            @if (($helpers->first(fn ($row) => $row['helper']->id === $helperId)['entries'] ?? 1) === 0)
                                <button type="button" wire:click="deleteHelper({{ $helperId }})" class="ms-auto inline-flex min-h-11 items-center text-sm text-red-600 dark:text-red-400">{{ __('Delete') }}</button>
                            @endif
                        @endif
                    </div>
                </form>
            @endif

            <ul class="divide-y divide-gray-100 px-5 pb-2 dark:divide-gray-700">
                @foreach ($helpers as $row)
                    <li wire:key="helper-{{ $row['helper']->id }}" @class(['flex flex-wrap items-center gap-x-4 gap-y-1 py-2', 'opacity-60' => ! $row['helper']->active])>
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-gray-900 dark:text-gray-100">{{ $row['helper']->name }}
                                @if (! $row['helper']->confirmed)<span class="ms-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-normal text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">{{ __('new') }}</span>@endif
                                @if (! $row['helper']->active)<span class="text-sm font-normal">· {{ __('inactive') }}</span>@endif
                            </p>
                            <p class="{{ $muted }}">{{ $row['helper']->hourly_rate > 0 ? __(':amount per hour', ['amount' => $euro($row['helper']->hourly_rate)]) : __('unpaid') }}@if ($row['minutes'] > 0) · {{ $hours($row['minutes']) }} h @if ($row['cost'] > 0)· {{ $euro($row['cost']) }}@endif @endif</p>
                        </div>
                        @if ($shownPinId === $row['helper']->id)
                            <p class="text-xl font-semibold tracking-widest text-gray-900 dark:text-gray-100" role="status">{{ $row['helper']->pin }}</p>
                            <button type="button" wire:click="renewPin({{ $row['helper']->id }})" class="{{ $textLink }}">{{ __('New PIN') }}</button>
                        @endif
                        <button type="button" wire:click="showPin({{ $row['helper']->id }})" class="{{ $textLink }}">{{ $shownPinId === $row['helper']->id ? __('Hide PIN') : __('Show PIN') }}</button>
                        <button type="button" wire:click="editHelper({{ $row['helper']->id }})" class="{{ $textLink }}">{{ __('Edit') }}</button>
                    </li>
                @endforeach
            </ul>
        </section>

        <x-detail-section :title="__('Time clock')" :hint="$clockUrl ? __('switched on') : __('switched off')" :open="! $clockUrl">
            @if ($clockUrl)
                <div class="flex flex-col gap-5 sm:flex-row sm:items-start">
                    <div class="w-fit rounded-xl bg-white p-2 ring-1 ring-gray-200" role="img" aria-label="{{ __('QR code of the time clock') }}">{!! $clockQr !!}</div>
                    <div class="min-w-0 flex-1 space-y-3">
                        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('Put the QR code up on site or send the link. Everyone clocks in with their own PIN; no names are visible before that.') }}</p>
                        <input type="text" readonly value="{{ $clockUrl }}" aria-label="{{ __('Link to the time clock') }}" x-on:focus="$el.select()" class="{{ $input }}">
                        <div class="flex flex-wrap items-center gap-x-5">
                            <button type="button" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($clockUrl)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })" class="{{ $textLink }}"><span x-text="copied ? @js(__('Copied')) : @js(__('Copy link'))">{{ __('Copy link') }}</span></button>
                            <a href="{{ route('real-estate.clock-poster', $realEstate) }}" target="_blank" class="{{ $textLink }}">{{ __('Notice to print (PDF)') }}</a>
                            <button type="button" wire:click="openClock" wire:confirm="{{ __('Create a new link? The old QR code stops working.') }}" class="{{ $textLink }}">{{ __('New link') }}</button>
                            <button type="button" wire:click="closeClock" wire:confirm="{{ __('Switch off the time clock? The QR code stops working for good.') }}" class="inline-flex min-h-11 items-center text-sm text-red-600 dark:text-red-400">{{ __('Switch off') }}</button>
                        </div>
                    </div>
                </div>
            @else
                <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('With the time clock your helpers record their hours themselves: scan the QR code, enter the PIN, done.') }}</p>
                <x-primary-button type="button" wire:click="openClock" class="mt-3">{{ __('Switch on') }}</x-primary-button>
            @endif
            <div class="mt-3 space-y-1">
                <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:click="toggleClockOption('clock_registration')" @checked($realEstate->clock_registration) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">{{ __('New helpers may register themselves') }}</label>
                <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:click="toggleClockOption('clock_ranking')" @checked($realEstate->clock_ranking) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">{{ __('Show the helper of the month') }}</label>
            </div>
        </x-detail-section>
    @endif

    @if ($entries->isNotEmpty())
        <section class="{{ $card }}" aria-labelledby="time-entries-heading">
            <div class="flex items-center justify-between gap-3 px-5 pt-3">
                <h3 id="time-entries-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ $month !== '' ? $monthName($month) : __('Checked hours') }}</h3>
                <a href="{{ route('real-estate.times-csv', array_filter(['realEstate' => $realEstate->id, 'month' => $month])) }}" class="{{ $textLink }}">{{ __('Excel (CSV)') }}</a>
            </div>
            <ul class="divide-y divide-gray-100 px-5 pb-2 dark:divide-gray-700">
                @foreach ($entries->take(200) as $row)
                    <li wire:key="entry-{{ $row->id }}" class="flex items-center gap-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="text-gray-900 dark:text-gray-100">{{ $row->helper?->name }}@if ($row->status === 'rejected') <span class="text-sm text-red-700 dark:text-red-400">· {{ $statuses[$row->status] }}</span>@endif</p>
                            <p class="{{ $muted }}">{{ $row->started_at->format('d.m.Y') }}, {{ $row->started_at->format('H:i') }}–{{ $row->ended_at->format('H:i') }}@if ($row->budgetItem) · {{ $row->budgetItem->title }}@endif @if ($row->note)· {{ $row->note }}@endif</p>
                        </div>
                        <div class="text-end">
                            <p class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $hours($row->minutes) }} h</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $row->donated ? __('donated') : ($row->isLocked() ? __(':amount, paid', ['amount' => $euro($row->cost())]) : $euro($row->cost())) }}</p>
                        </div>
                        @if ($row->isLocked())
                            <span class="grid size-11 place-items-center text-gray-500 dark:text-gray-400" title="{{ __('These hours are already paid. Mark the invoice as open first.') }}"><x-icon name="lock-closed" class="size-5" /></span>
                        @else
                            <button type="button" wire:click="editEntry({{ $row->id }})" class="grid size-11 place-items-center text-gray-500 dark:text-gray-400 hover:text-indigo-600" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="size-5" /></button>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($entries->count() > 200)
                <p class="px-5 pb-4 {{ $muted }}">{{ __('Only the latest 200 entries are shown. Choose a month to see older ones.') }}</p>
            @endif
        </section>
    @endif
</div>
