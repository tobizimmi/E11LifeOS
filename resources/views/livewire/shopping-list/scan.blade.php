<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Support\ProductLookup;
use App\Support\Shopping\MyLists;
use App\Support\Shopping\ShoppingScan;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Scanning products onto a shopping list, one after the other: the camera stays on, every scan lands on
 * the list at once and can be taken back below.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /** How many of the last scans are shown. */
    private const SHOWN = 12;

    #[Url(as: 'list', except: null)]
    public ?int $listId = null;

    /** @var list<int> entries scanned here, the latest first */
    #[Locked]
    public array $scanned = [];

    /** A code nobody knows: the page asks for the name. */
    #[Locked]
    public string $unknownCode = '';

    public string $name = '';

    public string $manual = '';

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->listId = $this->currentList()->id;
    }

    private function currentList(): ShoppingList
    {
        return MyLists::accepted($this->currentUser(), (int) $this->householdId, $this->listId) ?? MyLists::standard($this->currentUser(), (int) $this->householdId);
    }

    public function scan(string $code): void
    {
        if ($this->unknownCode !== '' || mb_strlen($code) > 500) {
            return;
        }

        $result = ShoppingScan::add($this->currentUser(), $this->currentList(), $code);

        if ($result['status'] === ShoppingScan::INVALID) {
            $this->dispatch('toast', message: __('There is no product number in this code.'));

            return;
        }

        if ($result['entry'] === null) {
            $this->unknownCode = (string) $result['code'];
            $this->name = '';

            return;
        }

        $this->remember($result['entry']);
    }

    public function scanManual(): void
    {
        $code = (string) preg_replace('/\s/', '', $this->manual);
        $this->reset('manual');

        if ($code !== '') {
            $this->scan($code);
        }
    }

    public function saveName(): void
    {
        $name = $this->validate(['name' => ['required', 'string', 'max:255']], attributes: ['name' => __('Name')])['name'];

        if (ProductLookup::isValidBarcode($this->unknownCode)) {
            $this->remember(ShoppingScan::name($this->currentUser(), $this->currentList(), $this->unknownCode, $name));
        }

        $this->skip();
    }

    public function skip(): void
    {
        $this->reset('unknownCode', 'name');
        $this->resetErrorBag();
    }

    public function more(int $id): void
    {
        ShoppingScan::more($this->entry($id));
    }

    public function less(int $id): void
    {
        ShoppingScan::less($this->entry($id));
    }

    private function entry(int $id): ShoppingListEntry
    {
        abort_unless(in_array($id, $this->scanned, true), 404);

        return MyLists::entries($this->currentUser(), (int) $this->householdId)->findOrFail($id);
    }

    private function remember(ShoppingListEntry $entry): void
    {
        $this->scanned = array_slice(array_values(array_unique([$entry->id, ...$this->scanned])), 0, self::SHOWN);
    }

    public function with(): array
    {
        $entries = MyLists::entries($this->currentUser(), (int) $this->householdId)->whereKey($this->scanned)->get()->keyBy('id');

        return [
            'lists' => MyLists::shown($this->currentUser(), (int) $this->householdId),
            'entries' => collect($this->scanned)->map(fn (int $id): ?ShoppingListEntry => $entries->get($id))->filter()->values(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Scan items')">
            <x-header-link :href="route('shopping-list.index', ['list' => $listId])" icon="shopping-cart" :label="__('To the list')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-xl space-y-4 px-4 sm:px-6">
            @if ($lists->count() > 1)
                <select wire:model.live="listId" class="block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Shopping List') }}">
                    @foreach ($lists as $option)<option value="{{ $option->id }}">{{ $option->icon }} {{ \App\Support\Shopping\MyLists::label($option, (int) $this->householdId) }}</option>@endforeach
                </select>
            @endif

            <section class="overflow-hidden rounded-2xl bg-gray-950 text-white shadow-xs">
                <div wire:ignore x-data="productScanner" class="relative h-64 sm:h-80">
                    <video x-ref="video" x-show="state === 'on' || state === 'starting'" playsinline webkit-playsinline muted autoplay class="h-full w-full object-cover"></video>
                    <div x-show="state === 'on'" class="pointer-events-none absolute inset-0 flex items-center justify-center">
                        <div class="h-28 w-64 rounded-xl border-4 transition-colors" :class="flash ? 'border-emerald-400' : 'border-white/90'"></div>
                    </div>
                    <p x-show="hint && state === 'on'" x-cloak role="status" class="pointer-events-none absolute inset-x-0 bottom-0 bg-gray-950/70 px-4 py-2 text-center text-sm">{{ __('Nothing recognised yet? Hold the barcode level, about two hand widths away, in good light.') }}</p>
                    <p x-show="state === 'starting'" class="absolute inset-0 flex items-center justify-center p-6 text-center text-sm text-gray-300">{{ __('Starting the camera …') }}</p>
                    <p x-show="state === 'missing' || state === 'failed'" x-cloak class="flex h-full items-center justify-center p-6 text-center text-sm text-gray-300" x-text="state === 'failed' ? @js(__('The camera could not be started. Please allow camera access or type the number.')) : @js(__('This browser cannot open the camera here. Type the number below the barcode instead.'))"></p>
                </div>
            </section>

            @if ($unknownCode !== '')
                <form wire:submit="saveName" wire:key="unknown-{{ $unknownCode }}" class="space-y-3 rounded-2xl bg-amber-50 p-4 dark:bg-amber-900/30">
                    <x-input-label for="product-name" :value="__('We do not know this product yet. What is it called?')" />
                    <x-text-input id="product-name" wire:model="name" x-init="$nextTick(() => $el.focus())" class="block w-full" maxlength="255" autocomplete="off" />
                    <x-input-error :messages="$errors->get('name')" />
                    <p class="text-xs text-gray-600 dark:text-gray-300">{{ __('Next time it is recognised by itself.') }} <span class="tabular-nums">{{ $unknownCode }}</span></p>
                    <div class="flex gap-2"><x-primary-button>{{ __('Add') }}</x-primary-button><x-secondary-button type="button" wire:click="skip">{{ __('Skip') }}</x-secondary-button></div>
                </form>
            @endif

            <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" aria-live="polite">
                @if ($entries->isEmpty())
                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Hold one product after the other into the frame. Each lands on the list at once; scanning it again makes it two.') }}</p>
                @else
                    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($entries as $entry)
                            <li wire:key="scanned-{{ $entry->id }}" class="flex items-center gap-2 py-2">
                                <span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $entry->label }}</span>@if ($entry->quantity)<span class="block text-xs text-gray-500 dark:text-gray-400">{{ $entry->quantity }}</span>@endif</span>
                                <button type="button" wire:click="less({{ $entry->id }})" class="flex size-11 shrink-0 items-center justify-center rounded-full bg-gray-100 text-lg text-gray-700 dark:bg-gray-700 dark:text-gray-200" aria-label="{{ __('One less: :name', ['name' => $entry->label]) }}">−</button>
                                <button type="button" wire:click="more({{ $entry->id }})" class="flex size-11 shrink-0 items-center justify-center rounded-full bg-gray-100 text-lg text-gray-700 dark:bg-gray-700 dark:text-gray-200" aria-label="{{ __('One more: :name', ['name' => $entry->label]) }}">＋</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <form wire:submit="scanManual" class="flex gap-2">
                <x-text-input wire:model="manual" inputmode="numeric" maxlength="20" class="block min-w-0 flex-1" placeholder="{{ __('Barcode number, e.g. 4000417025005') }}" aria-label="{{ __('Barcode number') }}" />
                <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
            </form>
        </div>
    </div>
</div>
