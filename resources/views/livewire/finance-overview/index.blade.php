<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\FinanceDashboard;
use App\Models\Transaction;
use App\Support\Finance\DashboardCards;
use App\Support\Finance\DashboardData;
use App\Support\Finance\FinanceCoach;
use App\Support\Finance\FinanceOverview;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\ScopeChoices;
use App\Support\Finance\TaxCategories;
use App\Support\Modules\ModuleAccess;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Finance dashboards: every member builds their own ones from cards and decides which assets, accounts
 * and spending categories count on each.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(as: 'd')]
    public ?int $dashboardId = null;

    public bool $editing = false;

    public bool $choosing = false;

    public string $name = '';

    public string $icon = '';

    /** @var array{groups: list<string>, account_ids: list<string>, portfolio_ids: list<string>, item_ids: list<string>, categories: list<string>} ticked = counts */
    public array $scope = ['groups' => [], 'account_ids' => [], 'portfolio_ids' => [], 'item_ids' => [], 'categories' => []];

    public function mount(): void
    {
        $this->resolveHousehold();
        $dashboards = DashboardCards::dashboards($this->currentUser());
        $this->dashboardId = ($dashboards->firstWhere('id', $this->dashboardId) ?? $dashboards->first())?->id;
    }

    public function show(int $id): void
    {
        $this->dashboardId = $this->find($id)->id;
        $this->editing = false;
        $this->choosing = false;
    }

    public function create(?string $template = null): void
    {
        abort_if($template !== null && ! isset(DashboardCards::templates()[$template]), 404);
        abort_if(FinanceDashboard::where('user_id', $this->currentUser()->id)->count() >= 20, 422);
        $this->dashboardId = DashboardCards::create($this->currentUser(), $template)->id;
        $this->choosing = false;
        $this->edit();
    }

    public function duplicate(): void
    {
        abort_if(FinanceDashboard::where('user_id', $this->currentUser()->id)->count() >= 20, 422);
        $dashboard = $this->current();
        $copy = $dashboard->replicate();
        $copy->fill(['name' => mb_substr(__(':name (copy)', ['name' => $dashboard->name]), 0, 60), 'position' => (int) FinanceDashboard::where('user_id', $dashboard->user_id)->max('position') + 1])->save();
        $this->dashboardId = $copy->id;
        $this->edit();
    }

    public function delete(): void
    {
        $this->current()->delete();
        $this->editing = false;
        $this->dashboardId = DashboardCards::dashboards($this->currentUser())->first()?->id;
    }

    public function edit(): void
    {
        $dashboard = $this->current();
        $this->name = $dashboard->name;
        $this->icon = (string) $dashboard->icon;
        $this->scope = ScopeChoices::ticked($this->currentUser(), $dashboard->financeScope());
        $this->editing = true;
    }

    public function done(): void
    {
        $this->editing = false;
    }

    /**
     * Everything is saved as soon as it is changed.
     */
    public function updated(string $property): void
    {
        if ($property === 'name' || $property === 'icon') {
            $data = $this->validate(['name' => ['required', 'string', 'max:60'], 'icon' => ['nullable', 'string', 'max:8']]);
            $this->current()->update(['name' => trim($data['name']), 'icon' => trim((string) $data['icon']) ?: null]);
        }

        if (str_starts_with($property, 'scope')) {
            $this->current()->update(['scope' => ScopeChoices::fromTicked($this->currentUser(), $this->scope)->toArray()]);
        }
    }

    public function setRange(string $range): void
    {
        abort_unless(array_key_exists($range, FinanceOverview::RANGES), 404);
        $this->current()->update(['range' => $range]);
    }

    public function toggleCard(string $key): void
    {
        abort_unless(isset(DashboardCards::availableTo($this->currentUser())[$key]), 404);
        $cards = $this->current()->cards($this->currentUser());
        $without = array_values(array_filter($cards, fn (array $card) => $card['key'] !== $key));
        $this->saveCards(count($without) < count($cards) ? $without : [...$cards, $key]);
    }

    public function resizeCard(string $key): void
    {
        $this->saveCards(array_map(fn (array $card) => $card['key'] === $key ? ['key' => $key, 'size' => $card['size'] === 'full' ? 'half' : 'full'] : $card, $this->current()->cards($this->currentUser())));
    }

    /**
     * Moves a card to a place (0 = first).
     */
    public function moveCard(string $key, int $to): void
    {
        $cards = $this->current()->cards($this->currentUser());
        $from = array_search($key, array_column($cards, 'key'), true);

        if ($from === false) {
            return;
        }

        $card = array_splice($cards, $from, 1);
        array_splice($cards, max(0, min(count($cards), $to)), 0, $card);
        $this->saveCards($cards);
    }

    /**
     * Moves the whole dashboard one place to the left or right.
     */
    public function moveDashboard(int $by): void
    {
        $ids = FinanceDashboard::where('user_id', $this->currentUser()->id)->orderBy('position')->orderBy('id')->pluck('id')->all();
        $from = (int) array_search($this->current()->id, $ids, true);
        $to = $from + ($by < 0 ? -1 : 1);

        if (! isset($ids[$to])) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

        foreach ($ids as $position => $id) {
            FinanceDashboard::whereKey($id)->update(['position' => $position]);
        }
    }

    // ── Actions on the cards ─────────────────────────────────────────────

    public function hideHint(string $key): void
    {
        FinanceCoach::hide($this->currentUser(), $key);
    }

    public function markTax(int $transactionId, string $category): void
    {
        abort_unless($category === '' || isset(TaxCategories::all()[$category]), 422);
        $transaction = Transaction::where('user_id', $this->currentUser()->id)->where('household_id', $this->householdId)->find($transactionId) ?? abort(404);
        $transaction->update($category === '' ? ['tax_ignored' => true] : ['tax_category' => $category, 'tax_ignored' => false]);
    }

    /**
     * @param  array<int, mixed>  $cards
     */
    private function saveCards(array $cards): void
    {
        $this->current()->update(['widgets' => DashboardCards::clean($this->currentUser(), $cards)]);
    }

    private function find(int $id): FinanceDashboard
    {
        return FinanceDashboard::where('user_id', $this->currentUser()->id)->find($id) ?? abort(404);
    }

    private function current(): FinanceDashboard
    {
        return $this->find((int) $this->dashboardId);
    }

    public function with(DashboardData $data): array
    {
        $user = $this->currentUser();
        $dashboards = DashboardCards::dashboards($user);
        $dashboard = $dashboards->firstWhere('id', $this->dashboardId) ?? $dashboards->first();

        return [
            'dashboards' => $dashboards,
            'dashboard' => $dashboard,
            'cards' => $dashboard->cards($user),
            'data' => $data->for($user, (int) $this->householdId, $dashboard),
            'catalogue' => DashboardCards::availableTo($user),
            'templates' => array_filter(DashboardCards::templates(), fn (array $template) => $template['addon'] === null || $user->canUseAddon($template['addon'])),
            'choices' => $this->editing ? ScopeChoices::for($user, (int) $this->householdId) : null,
            'taxCategories' => TaxCategories::all(),
            'may' => fn (string $module): bool => ModuleAccess::allows($user, $module),
        ];
    }
}; ?>

@php
    $box = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $euro = fn (?float $value, int $decimals = 0) => $value === null ? '–' : ($value < 0 ? '−' : '').number_format(abs($value), $decimals, ',', '.')."\u{00A0}€";
    $signed = fn (float $value) => ($value >= 0 ? '+' : '−').number_format(abs($value), 0, ',', '.')."\u{00A0}€";
    $heading = 'font-semibold text-gray-900 dark:text-gray-100';
    $more = 'shrink-0 text-sm text-indigo-600 hover:underline dark:text-indigo-400';
    $muted = 'text-gray-500 dark:text-gray-400';
    $strong = 'whitespace-nowrap tabular-nums text-gray-900 dark:text-gray-100';
    $line = 'divide-y divide-gray-100 text-sm dark:divide-gray-700';
@endphp

<div class="finance-overview">
    <style>
        .finance-overview { --slice-accounts: #2a78d6; --slice-portfolio: #1baf7a; --slice-real_estate: #eda100; --slice-other_assets: #4a3aa7; --flow-in: #2a78d6; --flow-out: #eb6834; }
        @media (prefers-color-scheme: dark) { :root:where(:not([data-theme="light"])) .finance-overview { --slice-accounts: #3987e5; --slice-portfolio: #199e70; --slice-real_estate: #c98500; --slice-other_assets: #9085e9; --flow-in: #3987e5; --flow-out: #d95926; } }
        :root[data-theme="dark"] .finance-overview { --slice-accounts: #3987e5; --slice-portfolio: #199e70; --slice-real_estate: #c98500; --slice-other_assets: #9085e9; --flow-in: #3987e5; --flow-out: #d95926; }
    </style>

    <x-slot name="header">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Total finances') }}</h2>
            <a href="{{ route('finance-reports.index') }}" wire:navigate class="shrink-0 rounded-md bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-500">{{ __('Reports') }}</a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-6xl space-y-5 px-4 sm:px-6 lg:px-8">
            {{-- Dashboards --}}
            <div class="flex flex-wrap items-center gap-2">
                <div class="contents" role="tablist" aria-label="{{ __('Dashboards') }}">
                    @foreach ($dashboards as $tab)
                        <button type="button" role="tab" wire:key="tab-{{ $tab->id }}" wire:click="show({{ $tab->id }})" aria-selected="{{ $tab->id === $dashboard->id ? 'true' : 'false' }}" @class(['rounded-full px-3.5 py-2 text-sm transition pointer-coarse:min-h-11', 'bg-indigo-600 font-medium text-white' => $tab->id === $dashboard->id, 'bg-white text-gray-700 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' => $tab->id !== $dashboard->id])>{{ trim($tab->icon.' '.$tab->name) }}</button>
                    @endforeach
                </div>
                <button type="button" wire:click="$toggle('choosing')" aria-expanded="{{ $choosing ? 'true' : 'false' }}" class="rounded-full border border-dashed border-gray-300 px-3.5 py-2 text-sm text-gray-700 hover:bg-white dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800 pointer-coarse:min-h-11">+ {{ __('New dashboard') }}</button>
                <button type="button" wire:click="{{ $editing ? 'done' : 'edit' }}" class="rounded-full px-3.5 py-2 text-sm font-medium text-indigo-700 ring-1 ring-indigo-300 hover:bg-white sm:ms-auto dark:text-indigo-300 dark:ring-indigo-700 dark:hover:bg-gray-800 pointer-coarse:min-h-11">{{ $editing ? __('Finish customising') : __('Customise') }}</button>
            </div>

            @if ($choosing)
                <section class="{{ $box }}">
                    <h3 class="{{ $heading }}">{{ __('What should the new dashboard show?') }}</h3>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($templates as $key => $template)
                            <button type="button" wire:click="create('{{ $key }}')" class="rounded-xl p-4 text-left ring-1 ring-gray-200 hover:bg-gray-50 dark:ring-gray-700 dark:hover:bg-gray-700"><span class="font-medium text-gray-900 dark:text-gray-100">{{ $template['icon'] }} {{ $template['name'] }}</span><span class="mt-1 block text-sm {{ $muted }}">{{ $template['text'] }}</span></button>
                        @endforeach
                        <button type="button" wire:click="create" class="rounded-xl p-4 text-left ring-1 ring-gray-200 hover:bg-gray-50 dark:ring-gray-700 dark:hover:bg-gray-700"><span class="font-medium text-gray-900 dark:text-gray-100">＋ {{ __('Empty dashboard') }}</span><span class="mt-1 block text-sm {{ $muted }}">{{ __('Choose the cards yourself') }}</span></button>
                    </div>
                </section>
            @endif

            @if ($editing)
                <section class="{{ $box }} space-y-6" aria-label="{{ __('Customise') }}">
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="w-20 text-sm text-gray-700 dark:text-gray-300">{{ __('Icon') }}<input type="text" wire:model.blur="icon" class="{{ $input }} text-center"></label>
                        <label class="min-w-48 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Name') }}<input type="text" wire:model.blur="name" maxlength="60" class="{{ $input }}"></label>
                        <div class="flex gap-1">
                            <button type="button" wire:click="moveDashboard(-1)" @disabled($dashboards->first()->id === $dashboard->id) class="flex h-10 w-10 items-center justify-center rounded-lg text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-30 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700" aria-label="{{ __('Move the dashboard to the left') }}">←</button>
                            <button type="button" wire:click="moveDashboard(1)" @disabled($dashboards->last()->id === $dashboard->id) class="flex h-10 w-10 items-center justify-center rounded-lg text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-30 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700" aria-label="{{ __('Move the dashboard to the right') }}">→</button>
                        </div>
                        <x-input-error class="w-full" :messages="array_merge($errors->get('name'), $errors->get('icon'))" />
                    </div>

                    <div>
                        <h3 class="{{ $heading }}">{{ __('Cards') }}</h3>
                        <p class="text-sm {{ $muted }}">{{ __('Move them with the arrows or by dragging the cards below.') }}</p>
                        <div class="mt-3 grid gap-2 md:grid-cols-2">
                            @php($chosen = array_column($cards, 'size', 'key'))
                            @foreach ([...array_intersect_key(array_replace($chosen, $catalogue), $chosen), ...array_diff_key($catalogue, $chosen)] as $key => $card)
                                @php($place = array_search($key, array_keys($chosen), true))
                                <div wire:key="card-option-{{ $key }}" class="flex items-center gap-2 rounded-xl p-2 ring-1 ring-gray-200 dark:ring-gray-700">
                                    <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-3 p-1"><input type="checkbox" wire:click="toggleCard('{{ $key }}')" @checked(isset($chosen[$key])) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"><span class="min-w-0 text-sm"><span class="text-gray-900 dark:text-gray-100">{{ $card['icon'] }} {{ $card['label'] }}</span><span class="block text-xs {{ $muted }}">{{ $card['text'] }}</span></span></label>
                                    @if ($place !== false)
                                        <button type="button" wire:click="resizeCard('{{ $key }}')" class="shrink-0 rounded-md px-2 py-2 text-xs text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 max-lg:hidden dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">{{ $chosen[$key] === 'full' ? __('wide') : __('half') }}</button>
                                        <button type="button" wire:click="moveCard('{{ $key }}', {{ $place - 1 }})" @disabled($place === 0) class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Move up') }}">↑</button>
                                        <button type="button" wire:click="moveCard('{{ $key }}', {{ $place + 1 }})" @disabled($place === count($chosen) - 1) class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Move down') }}">↓</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <h3 class="{{ $heading }}">{{ __('What counts on this dashboard?') }}</h3>
                        <p class="text-sm {{ $muted }}">{{ __('Remove a tick to leave something out.') }}</p>
                        <div class="mt-3">@include('finance.scope-fields', ['model' => 'scope', 'selected' => $scope, 'live' => true])</div>
                    </div>

                    <div class="flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-gray-100 pt-4 text-sm dark:border-gray-700">
                        <x-primary-button type="button" wire:click="done">{{ __('Finish customising') }}</x-primary-button>
                        <button type="button" wire:click="duplicate" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Duplicate') }}</button>
                        <button type="button" wire:click="delete" wire:confirm="{{ __('Delete this dashboard? Your data stays.') }}" class="ms-auto text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>
                    </div>
                </section>
            @endif

            {{-- Cards --}}
            <div class="grid gap-5 lg:grid-flow-dense lg:grid-cols-2" x-data="{ dragged: null }">
                {{-- An odd number of half cards would leave a hole: the last one gets the full width. --}}
                @php($halves = array_keys(array_filter($cards, fn (array $card) => $card['size'] === 'half')))
                @php($stretched = count($halves) % 2 === 1 ? end($halves) : null)
                @forelse ($cards as $index => $card)
                    @php($full = $card['size'] === 'full' || $index === $stretched)
                    <section wire:key="card-{{ $dashboard->id }}-{{ $card['key'] }}"
                             @if ($editing) draggable="true" x-on:dragstart="dragged = '{{ $card['key'] }}'; $event.dataTransfer.effectAllowed = 'move'" x-on:dragover.prevent="$el.classList.add('ring-2', 'ring-indigo-500')" x-on:dragleave="$el.classList.remove('ring-2', 'ring-indigo-500')" x-on:drop.prevent="$el.classList.remove('ring-2', 'ring-indigo-500'); dragged && dragged !== '{{ $card['key'] }}' && $wire.moveCard(dragged, {{ $index }}); dragged = null" @endif
                             @class([$box, 'min-w-0', 'lg:col-span-2' => $full, 'cursor-move' => $editing])>
                        @include('finance.cards.'.$card['key'], $data[$card['key']] + ['wide' => $full])
                    </section>
                @empty
                    <section class="{{ $box }} text-center lg:col-span-2">
                        <p class="text-gray-800 dark:text-gray-200">{{ __('This dashboard has no cards yet.') }}</p>
                        @unless ($editing)<x-primary-button type="button" wire:click="edit" class="mt-3">{{ __('Choose cards') }}</x-primary-button>@endunless
                    </section>
                @endforelse
            </div>
        </div>
    </div>
</div>
