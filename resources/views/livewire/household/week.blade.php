<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Support\Addons;
use App\Support\Life\HouseholdLoad;
use App\Support\Life\WeekSync;
use App\Support\MealSuggestions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The weekly talk: together through dates, meals, tasks and responsibilities, one step at a time.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public int $step = 0;

    /** @var array<string, array{id: int, title: string, reasons: list<string>}> suggested dinners by date */
    #[Locked]
    public array $meals = [];

    /**
     * @return list<string>
     */
    private function steps(): array
    {
        return array_values(array_filter(['dates', Auth::user()->canUseAddon(Addons::RECIPES) ? 'meals' : null, 'tasks', 'areas']));
    }

    public function go(int $step): void
    {
        $this->step = max(0, min(count($this->steps()), $step));
        $this->js('window.scrollTo(0, 0)');

        if ($this->step === count($this->steps())) {
            WeekSync::finish(Household::findOrFail($this->householdId));
            $this->dispatch('celebrate');
        }
    }

    /**
     * @return array<string, list<string>> dinners of the next days, by date
     */
    private function dinners(): array
    {
        $planned = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->where('meal_type', 'dinner')
            ->whereDate('date', '>=', today())->whereDate('date', '<=', today()->addDays(WeekSync::DAYS - 1))->with('recipe')->get()
            ->groupBy(fn (MealPlan $entry): string => $entry->date->toDateString());

        return collect(range(0, WeekSync::DAYS - 1))->mapWithKeys(fn (int $offset): array => [
            today()->addDays($offset)->toDateString() => $planned->get(today()->addDays($offset)->toDateString(), collect())->map(fn (MealPlan $entry): string => $entry->recipe?->title ?? $entry->title)->values()->all(),
        ])->all();
    }

    public function suggestMeals(): void
    {
        $dates = array_keys(array_filter($this->dinners(), fn (array $titles): bool => $titles === []));
        $busy = MealSuggestions::busyEvenings(Auth::user(), (int) $this->householdId, $dates);
        $this->meals = array_map(fn (array $row): array => ['id' => $row['recipe']->id, 'title' => $row['recipe']->title, 'reasons' => $row['reasons']],
            MealSuggestions::forDates(Auth::user(), (int) $this->householdId, $dates, mealType: 'dinner', busy: $busy));

        if ($this->meals === [] && $dates !== []) {
            $this->dispatch('toast', message: __('No recipe suits this meal yet. You choose the meal when editing a recipe.'));
        }
    }

    public function dropMeal(string $date): void
    {
        unset($this->meals[$date]);
    }

    public function takeMeals(): void
    {
        $recipes = Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereKey(array_column($this->meals, 'id'))->get()->keyBy('id');

        foreach ($this->meals as $date => $meal) {
            if ($recipe = $recipes->get($meal['id'])) {
                MealPlan::create(['household_id' => $this->householdId, 'created_by' => Auth::id(), 'visibility' => $recipe->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
                    'date' => $date, 'meal_type' => 'dinner', 'recipe_id' => $recipe->id, 'title' => $recipe->title, 'servings' => $recipe->servings]);
            }
        }

        $this->meals = [];
    }

    private function task(int $id): Item
    {
        return Item::query()->where('household_id', $this->householdId)->ofType(Item::TYPE_TODO)->where('visibility', Item::VISIBILITY_SHARED)->find($id) ?? abort(404);
    }

    public function give(int $id, string $userId): void
    {
        abort_if($userId !== '' && ! HouseholdMember::where('household_id', $this->householdId)->where('user_id', (int) $userId)->exists(), 422);
        $task = $this->task($id);

        if ($property = $task->collection?->systemProperty('assignee')) {
            $task->setPropertyValue($property, $userId !== '' ? (int) $userId : null);
            $task->save();
        }
    }

    public function done(int $id): void
    {
        $this->task($id)->update(['done' => true]);
        $this->dispatch('celebrate');
    }

    public function with(): array
    {
        $steps = $this->steps();
        $current = $steps[$this->step] ?? 'end';
        $household = Household::findOrFail($this->householdId);

        return [
            'steps' => $steps,
            'current' => $current,
            'dates' => $current === 'dates' ? WeekSync::dates(Auth::user(), (int) $this->householdId) : [],
            'dinners' => $current === 'meals' ? $this->dinners() : [],
            'tasks' => $current === 'tasks' ? WeekSync::tasks((int) $this->householdId) : [],
            'members' => HouseholdMember::where('household_id', $this->householdId)->with('user:id,name')->get()->pluck('user.name', 'user_id')->filter(),
            'load' => $current === 'areas' ? HouseholdLoad::for($household, 7) : null,
        ];
    }
}; ?>

@php
    $card = 'rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800';
    $titles = ['dates' => [__('What is on?'), __('Go through the appointments together. Who drives, who stays at home?')], 'meals' => [__('What do we eat?'), __('On full evenings the app suggests something quick.')], 'tasks' => [__('Who does what?'), __('Shared tasks for this week, and those nobody has yet.')], 'areas' => [__('Is it fairly split?'), __('Whole areas instead of single favours save asking.')]];
    $day = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->isToday() ? __('Today') : \Illuminate\Support\Carbon::parse($date)->translatedFormat('l, j. M');
    $row = 'flex gap-3 py-2.5 text-sm';
@endphp
<div>
    <x-slot name="header">
        <x-page-header :title="__('Weekly talk')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-xl space-y-5 px-4 sm:px-6">
            <div class="flex items-center gap-2" role="progressbar" aria-valuenow="{{ $step }}" aria-valuemax="{{ count($steps) }}" aria-label="{{ __('Progress') }}">
                @foreach ($steps as $index => $key)<span @class(['h-1.5 flex-1 rounded-full', 'bg-indigo-600' => $index <= $step, 'bg-gray-200 dark:bg-gray-700' => $index > $step])></span>@endforeach
            </div>

            @if ($current === 'end')
                <section class="{{ $card }} text-center">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('The week is planned.') }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('See you again next weekend.') }}</p>
                    <a href="{{ route('dashboard') }}" wire:navigate class="mt-5 flex min-h-12 items-center justify-center rounded-xl bg-indigo-600 font-semibold text-white hover:bg-indigo-700">{{ __('To the overview') }}</a>
                </section>
            @else
                <div>
                    <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ $titles[$current][0] }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $titles[$current][1] }}</p>
                </div>

                @if ($current === 'dates')
                    <section class="{{ $card }}">
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($dates as $date => $events)
                                <li wire:key="date-{{ $date }}" class="py-3">
                                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $day($date) }}</p>
                                    @forelse ($events as $event)
                                        <p class="mt-1 flex gap-3 text-sm text-gray-700 dark:text-gray-300"><span class="w-12 shrink-0 text-gray-500 tabular-nums dark:text-gray-400">{{ $event['time'] ?? '–' }}</span><span class="min-w-0 break-words">{{ $event['title'] }}</span></p>
                                    @empty
                                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing planned') }}</p>
                                    @endforelse
                                </li>
                            @endforeach
                        </ul>
                        <a href="{{ route('calendar.index') }}" wire:navigate class="mt-2 inline-flex min-h-10 items-center text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Add an appointment in the calendar') }}</a>
                    </section>
                @elseif ($current === 'meals')
                    <section class="{{ $card }}">
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($dinners as $date => $titlesOfDay)
                                <li wire:key="meal-{{ $date }}" class="{{ $row }} items-start">
                                    <span class="w-24 shrink-0 text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('D, j. M') }}</span>
                                    <span class="min-w-0 flex-1 break-words">
                                        @if ($titlesOfDay !== [])
                                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ implode(', ', $titlesOfDay) }}</span>
                                        @elseif (isset($meals[$date]))
                                            <span class="font-medium text-indigo-700 dark:text-indigo-300">{{ $meals[$date]['title'] }}</span>
                                            @if ($meals[$date]['reasons'] !== [])<span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', $meals[$date]['reasons']) }}</span>@endif
                                        @else
                                            <span class="text-gray-500 dark:text-gray-400">{{ __('still open') }}</span>
                                        @endif
                                    </span>
                                    @if ($titlesOfDay === [] && isset($meals[$date]))<button type="button" wire:click="dropMeal('{{ $date }}')" class="min-h-9 shrink-0 text-xs text-gray-600 underline dark:text-gray-300">{{ __('Not this') }}</button>@endif
                                </li>
                            @endforeach
                        </ul>
                        <div class="mt-3 flex flex-wrap gap-3">
                            @if ($meals !== [])
                                <x-primary-button type="button" wire:click="takeMeals">{{ __('Plan these') }}</x-primary-button>
                                <x-secondary-button type="button" wire:click="suggestMeals">{{ __('Others') }}</x-secondary-button>
                            @elseif (in_array([], $dinners, true))
                                <x-secondary-button type="button" wire:click="suggestMeals">{{ __('Fill the gaps') }}</x-secondary-button>
                            @endif
                            <a href="{{ route('recipes.plan') }}" wire:navigate class="inline-flex min-h-10 items-center text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Meal plan') }}</a>
                        </div>
                    </section>
                @elseif ($current === 'tasks')
                    <section class="{{ $card }}">
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($tasks as $entry)
                                <li wire:key="task-{{ $entry['task']->id }}" class="py-3">
                                    <p class="font-medium break-words text-gray-900 dark:text-gray-100">{{ $entry['task']->title }}</p>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-3 text-sm">
                                        @if ($entry['due'] !== '')<span @class(['text-amber-700 dark:text-amber-300' => $entry['due'] < today()->toDateString(), 'text-gray-500 dark:text-gray-400' => $entry['due'] >= today()->toDateString()])>{{ $day($entry['due']) }}</span>@endif
                                        <select wire:change="give({{ $entry['task']->id }}, $event.target.value)" aria-label="{{ __('Who does it?') }}" class="min-h-10 rounded-lg border-gray-300 py-1 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                            <option value="">{{ __('Nobody yet') }}</option>
                                            @foreach ($members as $id => $name)<option value="{{ $id }}" @selected($entry['person'] === $id)>{{ $name }}</option>@endforeach
                                        </select>
                                        <button type="button" wire:click="done({{ $entry['task']->id }})" class="min-h-10 text-indigo-700 underline dark:text-indigo-300">{{ __('Already done') }}</button>
                                    </div>
                                </li>
                            @empty
                                <li class="py-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Nothing open. Well done!') }}</li>
                            @endforelse
                        </ul>
                    </section>
                @else
                    @if ($load && count($load['members']) > 1)
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('The last seven days') }}</h3>
                            <ul class="mt-2 space-y-3">
                                @foreach ($load['members'] as $member)
                                    <li class="text-sm"><div class="flex justify-between gap-3"><span class="text-gray-800 dark:text-gray-200">{{ $member['name'] }}</span><span class="text-gray-500 tabular-nums dark:text-gray-400">{{ __(':done done, :planned planned', ['done' => $member['completed'], 'planned' => $member['planned']]) }}</span></div><div class="mt-1 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full bg-indigo-500" style="width: {{ $member['share'] }}%"></span></div></li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                    <livewire:household.areas :compact="true" />
                @endif

                <div class="flex items-center justify-between gap-3">
                    @if ($step > 0)<button type="button" wire:click="go({{ $step - 1 }})" class="min-h-12 px-2 text-sm text-gray-600 underline dark:text-gray-300">{{ __('Back') }}</button>@else<span></span>@endif
                    <button type="button" wire:click="go({{ $step + 1 }})" class="min-h-12 min-w-40 rounded-xl bg-indigo-600 px-6 font-semibold text-white hover:bg-indigo-700">{{ $step + 1 < count($steps) ? __('Next') : __('Finish') }}</button>
                </div>
            @endif
        </div>
    </div>
</div>
