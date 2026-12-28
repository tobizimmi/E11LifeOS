<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\CollectionForm;
use App\Support\Collections\PublicForms;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Settings of a collection: the form for people without an account.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $collectionId;

    public string $title = '';

    public string $intro = '';

    /** @var array<int, int|string> */
    public array $fields = [];

    public int $limit = 50;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->refill();
    }

    private function refill(): void
    {
        $form = PublicForms::describe($this->collection());
        $this->title = $form['title'];
        $this->intro = (string) $form['intro'];
        $this->fields = $form['fields'];
        $this->limit = $form['max_entries'];
    }

    private function collection(): Collection
    {
        return Collection::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->collectionId);
    }

    public function switchOn(): void
    {
        PublicForms::save($this->collection(), Auth::user(), ['days' => 30]);
        $this->refill();
    }

    public function save(): void
    {
        $this->validate(['title' => ['nullable', 'string', 'max:150'], 'intro' => ['nullable', 'string', 'max:2000'], 'fields' => ['array', 'max:100'], 'limit' => ['integer', \Illuminate\Validation\Rule::in(PublicForms::LIMITS)]]);
        PublicForms::save($this->collection(), Auth::user(), ['title' => $this->title, 'intro' => $this->intro, 'fields' => array_values($this->fields), 'max_entries' => $this->limit]);
        $this->refill();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function extend(string $days): void
    {
        PublicForms::save($this->collection(), Auth::user(), ['days' => (int) $days]);
    }

    public function switchOff(): void
    {
        CollectionForm::where('collection_id', $this->collection()->id)->delete();
        $this->refill();
        $this->dispatch('toast', message: __('The form is switched off.'));
    }

    public function with(): array
    {
        return ['form' => PublicForms::describe($this->collection())];
    }
}; ?>

<div class="rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-900/40">
    @if (! $form['url'])
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0 flex-1 basis-64">
                <p class="font-medium text-gray-800 dark:text-gray-100">📝 {{ __('Form for others') }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $form['allowed'] ? __('People without an account fill in a form by link; each becomes an entry here. They see nothing of the collection.') : __('Not available for protected and built-in collections.') }}</p>
            </div>
            @if ($form['allowed'])
                <x-secondary-button type="button" wire:click="switchOn">{{ __('Switch on') }}</x-secondary-button>
            @endif
        </div>
    @else
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-medium text-gray-800 dark:text-gray-100">📝 {{ __('Form for others') }}</p>
            <span @class(['rounded-full px-2.5 py-1 text-xs', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' => $form['open'], 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200' => ! $form['open']])>{{ $form['open'] ? __('Open until :date', ['date' => \Illuminate\Support\Carbon::parse($form['expires_at'])->format('d.m.Y')]) : __('Closed') }} · {{ __(':count of :limit entries', ['count' => $form['received'], 'limit' => $form['max_entries']]) }}</span>
        </div>
        <div class="mt-2 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
            <x-text-input readonly value="{{ $form['url'] }}" class="block min-w-0 flex-1 text-sm" aria-label="{{ __('Link to the form') }}" x-on:focus="$el.select()" />
            <x-secondary-button type="button" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($form['url']) }}).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"><span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span></x-secondary-button>
            <a href="{{ $form['url'] }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center text-indigo-600 underline dark:text-indigo-400">{{ __('See the form') }}</a>
        </div>
        <details class="mt-2">
            <summary class="cursor-pointer py-2 font-medium text-gray-700 dark:text-gray-200">{{ __('Change the form') }}</summary>
            <form wire:submit="save" class="space-y-3 pt-1">
                <div>
                    <x-input-label for="form-title" :value="__('Title')" />
                    <x-text-input id="form-title" wire:model="title" maxlength="150" class="mt-1 block w-full" />
                </div>
                <div>
                    <x-input-label for="form-intro" :value="__('Text above the form')" />
                    <textarea id="form-intro" wire:model="intro" rows="3" maxlength="2000" class="mt-1 block w-full rounded-xl border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></textarea>
                </div>
                @if ($form['possible'] !== [])
                    <fieldset>
                        <legend class="font-medium text-gray-700 dark:text-gray-200">{{ __('Fields in the form') }}</legend>
                        <div class="mt-1 grid gap-x-4 sm:grid-cols-2">
                            @foreach ($form['possible'] as $field)
                                <label wire:key="form-field-{{ $field['id'] }}" class="flex min-h-[2.5rem] items-center gap-2"><input type="checkbox" wire:model="fields" value="{{ $field['id'] }}" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600">{{ $field['name'] }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
                <label class="flex items-center gap-2">{{ __('At most') }}
                    <select wire:model="limit" class="rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900">
                        @foreach ($form['limits'] as $choice)<option value="{{ $choice }}">{{ __(':count entries', ['count' => $choice]) }}</option>@endforeach
                    </select>
                </label>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>
        </details>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
            <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">{{ __('Open from today for') }}
                <select wire:change="extend($event.target.value)" class="rounded-md border-gray-300 py-1 text-xs dark:border-gray-600 dark:bg-gray-900">
                    <option value="" selected disabled>{{ __('change …') }}</option>
                    @foreach ($form['days'] as $days)<option value="{{ $days }}">{{ trans_choice(':count day|:count days', $days) }}</option>@endforeach
                </select>
            </label>
            <button type="button" wire:click="switchOff" wire:confirm="{{ __('Switch off the form? The link stops working for good.') }}" class="min-h-11 text-red-600 underline dark:text-red-400">{{ __('Switch off') }}</button>
        </div>
    @endif
</div>
