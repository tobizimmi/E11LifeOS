<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Household;
use App\Support\Editing\OverwriteGuard;
use App\Support\MealRules;
use Livewire\Volt\Component;

/**
 * Fixed patterns of the household's dinners ("Friday: pizza", "vegetarian twice a week"), used by
 * the suggestions and the AI planner. One line until somebody opens it.
 */
new class extends Component
{
    use InteractsWithHousehold;

    public bool $open = false;

    /** @var array<int, string> 1 = Monday => word */
    public array $days = [];

    public int $veggie = 0;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->load();
    }

    private function load(): void
    {
        OverwriteGuard::opened($this->getId(), Household::findOrFail($this->householdId));
        $rules = MealRules::of((int) $this->householdId);
        $this->days = array_replace(array_fill(1, 7, ''), $rules->days);
        $this->veggie = $rules->veggie;
    }

    public function save(): void
    {
        $this->validate(['days.*' => ['nullable', 'string', 'max:40'], 'veggie' => ['required', 'integer', 'between:0,7']]);
        MealRules::save(Household::find($this->householdId) ?? abort(404), $this->days, $this->veggie);
        $this->load();
        $this->open = false;
        $this->dispatch('toast', message: __('Saved. The next suggestions keep to it.'));
    }

    public function cancel(): void
    {
        $this->load();
        $this->open = false;
    }

    public function with(): array
    {
        $rules = MealRules::of((int) $this->householdId);
        $names = collect(range(1, 7))->mapWithKeys(fn (int $day) => [$day => now()->startOfWeek()->addDays($day - 1)->translatedFormat('l')])->all();

        return [
            'names' => $names,
            'summary' => implode(' · ', [...array_map(fn (int $day, string $word) => $names[$day].': '.$word, array_keys($rules->days), $rules->days), ...($rules->veggie > 0 ? [trans_choice('vegetarian once a week|vegetarian :count times a week', $rules->veggie)] : [])]),
        ];
    }
}; ?>

<div class="text-sm" @if (! $open && $summary === '') data-level="normal" @endif>
    @if (! $open)
        <p class="flex flex-wrap items-baseline gap-x-3 text-gray-600 dark:text-gray-400">
            @if ($summary !== '')<span>{{ $summary }}</span>@endif
            <button type="button" wire:click="$set('open', true)" class="min-h-9 text-indigo-600 hover:underline dark:text-indigo-400">{{ $summary !== '' ? __('Change patterns') : __('Set fixed patterns, e.g. pizza on Fridays') }}</button>
        </p>
    @else
        <section class="rounded-2xl bg-white p-5 shadow-xs ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" aria-labelledby="meal-rules">
            <h3 id="meal-rules" class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('Fixed patterns') }}</h3>
            <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('For dinner. One word is enough: pizza, soup, pasta, fish or vegetarian. It is looked for in the title and the categories of your recipes.') }}</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($names as $day => $name)
                    <label class="text-gray-700 dark:text-gray-300">{{ $name }}
                        <input type="text" wire:model="days.{{ $day }}" maxlength="40" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200" placeholder="–">
                    </label>
                @endforeach
                <label class="text-gray-700 dark:text-gray-300">{{ __('Vegetarian at least') }}
                    <select wire:model="veggie" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach (range(0, 7) as $count)<option value="{{ $count }}">{{ $count === 0 ? '–' : trans_choice('once a week|:count times a week', $count) }}</option>@endforeach
                    </select>
                </label>
            </div>
            <div class="mt-4 flex gap-2">
                <x-primary-button type="button" wire:click="save">{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
            </div>
        </section>
    @endif
</div>
