<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\Dashboard;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\ShoppingListEntry;
use App\Support\Addons;
use App\Support\DashboardWidgets;
use App\Support\Dashboards;
use App\Support\Portfolio\PortfolioLink;
use App\Support\TaskContext;
use App\Support\Today\Decisions;
use App\Support\Today\Replan;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo;
    use InteractsWithHousehold;

    /**
     * A task changed in the task window (tasks.quick-sheet): render again.
     */
    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}

    /**
     * Re-renders after an entry was edited or sorted in the inbox window.
     */
    #[On('inbox-updated')]
    public function refreshAfterInboxChange(): void {}

    private const LIST_LIMIT = 5;

    /**
     * @var array<string, string>
     */
    protected $listeners = ['item-captured' => '$refresh'];

    /**
     * Users without a household still get the dashboard, just with a hint.
     */
    protected function requiresHousehold(): bool
    {
        return false;
    }

    public bool $customizing = false;

    public string $newTask = '';

    public ?int $activeDashboardId = null;

    public string $newDashboardName = '';

    /**
     * Cards that need slow queries or outside services are filled in after the page is shown.
     */
    public const LAZY_WIDGETS = ['weather', 'deadlines', 'portfolio', 'real_estate', 'tax', 'costs', 'life', 'freedom'];

    public bool $widgetsLoaded = false;

    public function loadWidgets(): void
    {
        $this->widgetsLoaded = true;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Dashboard>
     */
    private function dashboards(): \Illuminate\Database\Eloquent\Collection
    {
        return Dashboards::forUser($this->currentUser());
    }

    private function activeDashboard(): Dashboard
    {
        $dashboards = $this->dashboards();

        return $dashboards->firstWhere('id', $this->activeDashboardId) ?? $dashboards->first();
    }

    /**
     * @return list<string>
     */
    private function activeWidgets(): array
    {
        return $this->activeDashboard()->widgetKeys();
    }

    /**
     * @param  list<string>  $widgets
     */
    private function saveWidgets(array $widgets): void
    {
        $all = DashboardWidgets::all();
        $clean = array_values(array_unique(array_filter($widgets, fn ($key) => is_string($key) && array_key_exists($key, $all))));
        $this->activeDashboard()->update(['widgets' => $clean]);
    }

    public function switchDashboard(int $id): void
    {
        if ($this->dashboards()->contains('id', $id)) {
            $this->activeDashboardId = $id;
        }
    }

    /**
     * Pick the dashboard meant for this device on load, unless one was chosen already.
     */
    public function autoSelectForDevice(string $device): void
    {
        if ($this->activeDashboardId !== null || ! in_array($device, ['mobile', 'desktop'], true)) {
            return;
        }

        $match = $this->dashboards()->firstWhere('device', $device);

        if ($match) {
            $this->activeDashboardId = $match->id;
        }
    }

    public function createDashboard(): void
    {
        $name = trim($this->newDashboardName);
        $position = (int) $this->dashboards()->max('position') + 1;

        $dashboard = Dashboard::create([
            'user_id' => Auth::id(),
            'name' => mb_substr($name !== '' ? $name : __('New dashboard'), 0, 60),
            'icon' => '✨',
            'device' => 'any',
            'widgets' => DashboardWidgets::DEFAULT,
            'position' => $position,
        ]);

        $this->newDashboardName = '';
        $this->activeDashboardId = $dashboard->id;
    }

    public function renameDashboard(int $id, string $name): void
    {
        $name = trim($name);
        $dashboard = $this->dashboards()->firstWhere('id', $id);

        if ($dashboard && $name !== '') {
            $dashboard->update(['name' => mb_substr($name, 0, 60)]);
        }
    }

    public function setDashboardDevice(int $id, string $device): void
    {
        abort_unless(in_array($device, Dashboard::DEVICES, true), 422);
        $this->dashboards()->firstWhere('id', $id)?->update(['device' => $device]);
    }

    public function deleteDashboard(int $id): void
    {
        $dashboards = $this->dashboards();

        if ($dashboards->count() <= 1 || ! $dashboards->contains('id', $id)) {
            return;
        }

        $this->deleteWithUndo($dashboards->firstWhere('id', $id));

        if ($this->activeDashboardId === $id) {
            $this->activeDashboardId = Dashboards::forUser($this->currentUser())->first()?->id;
        }
    }

    public function toggleWidget(string $key): void
    {
        abort_unless(array_key_exists($key, DashboardWidgets::all()), 404);

        $widgets = $this->activeWidgets();
        $widgets = in_array($key, $widgets, true) ? array_values(array_diff($widgets, [$key])) : [...$widgets, $key];
        $this->saveWidgets($widgets);
    }

    /**
     * Moves a widget one place up (-1) or down (+1).
     */
    public function moveWidget(string $key, int $direction): void
    {
        $widgets = $this->activeWidgets();
        $index = array_search($key, $widgets, true);
        $target = $index === false ? false : $index + ($direction < 0 ? -1 : 1);

        if ($index === false || $target < 0 || $target >= count($widgets)) {
            return;
        }

        [$widgets[$index], $widgets[$target]] = [$widgets[$target], $widgets[$index]];
        $this->saveWidgets($widgets);
    }

    /**
     * Drag & drop of a card on the dashboard.
     */
    public function sortWidget(string $key, int $position): void
    {
        $visible = $this->visibleWidgets();
        abort_unless(in_array($key, $visible, true), 404);
        $visible = array_values(array_diff($visible, [$key]));
        array_splice($visible, max(0, min($position, count($visible))), 0, [$key]);
        // Cards of modules the member cannot use right now keep their place at the end.
        $hidden = array_values(array_diff($this->activeWidgets(), $visible));
        $this->saveWidgets([...$visible, ...$hidden]);
    }

    /**
     * The member's cards in order, without those of modules they cannot use.
     *
     * @return list<string>
     */
    private function visibleWidgets(): array
    {
        return array_values(array_filter($this->activeWidgets(), fn (string $key) => $this->widgetAvailable($key)));
    }

    private function widgetAvailable(string $key): bool
    {
        return DashboardWidgets::allowedFor($this->currentUser(), $key);
    }

    public function dismissOnboarding(): void
    {
        $this->currentUser()->forceFill(['onboarding_dismissed_at' => now()])->save();
    }

    public function resetWidgets(): void
    {
        $this->activeDashboard()->update(['widgets' => DashboardWidgets::DEFAULT]);
    }

    public function toggleTodo(int $id): void
    {
        $todo = $this->findVisibleItem(Item::TYPE_TODO, $id);

        $todo->update(['done' => ! $todo->done]);

        if ($todo->rescheduledTo) {
            $this->announceReschedule($todo);
        } elseif ($todo->done) {
            $this->dispatch('celebrate');
            $this->dispatch('toast', message: __('Done: :title', ['title' => \Illuminate\Support\Str::limit($todo->title, 40)]), action: ['label' => __('Undo'), 'event' => 'dashboard-task-undo', 'params' => ['taskId' => $todo->id]]);
        }
    }

    #[\Livewire\Attributes\On('dashboard-task-undo')]
    public function undoTodo(int $taskId): void
    {
        $this->findVisibleItem(Item::TYPE_TODO, $taskId)->update(['done' => false]);
    }

    /**
     * Swipe left on the dashboard: move a task to tomorrow.
     */
    public function postponeTodo(int $id): void
    {
        $todo = $this->findVisibleItem(Item::TYPE_TODO, $id);
        $undo = Replan::move($todo, today()->addDay()->toDateString());
        $this->dispatch('toast', message: __('Moved to tomorrow'), action: ['label' => __('Undo'), 'event' => 'task-move-undo', 'params' => ['undo' => $undo]]);
    }

    /**
     * The ready-made action of an entry under "This needs you today".
     */
    public function decide(string $key, string $action): void
    {
        $result = Decisions::decide($this->currentUser(), (int) $this->householdId, $key, $action, TaskContext::active());

        if ($result === null) {
            return;
        }

        $taskId = $action === 'done' && str_starts_with($key, 'task:') ? (int) substr($key, 5) : null;
        $this->dispatch('toast', message: $result['message'], action: match (true) {
            isset($result['undos']) => ['label' => __('Undo'), 'event' => 'task-moves-undo', 'params' => ['undos' => $result['undos']]],
            $result['undo'] !== null => ['label' => __('Undo'), 'event' => 'task-move-undo', 'params' => ['undo' => $result['undo']]],
            $taskId !== null => ['label' => __('Undo'), 'event' => 'dashboard-task-undo', 'params' => ['taskId' => $taskId]],
            default => null,
        });

        if ($taskId !== null) {
            $this->dispatch('celebrate');
        }
    }

    /**
     * A favourite device on the dashboard: switch it like on the Smart home page.
     */
    public function addDashboardTask(): void
    {
        $title = trim($this->newTask);

        if ($title === '') {
            return;
        }

        \App\Support\QuickCapture::task($this->currentUser(), (int) $this->householdId, $title);
        $this->newTask = '';
        $this->dispatch('celebrate');
        $this->dispatch('toast', message: __('Task added'));
    }

    public function pressFavorite(int $id, bool $confirmed = false): void
    {
        $entity = \App\Models\SmartHomeEntity::where('household_id', $this->householdId)->where('favorite', true)->with('connection')->find($id) ?? abort(404);

        try {
            \App\Support\SmartHome\EntityControl::press($this->currentUser(), $entity, $confirmed);
        } catch (\App\Support\SmartHome\SmartHomeException|\Illuminate\Http\Client\RequestException $exception) {
            $this->dispatch('toast', message: $exception->getMessage());
        }
    }

    public function tapHabit(int $id): void
    {
        $habit = \App\Models\Habit::where('user_id', $this->currentUser()->id)->whereNull('archived_at')->find($id) ?? abort(404);
        \App\Support\Life\HabitTracker::tap($habit, today());
    }

    public function with(): array
    {
        $hour = now()->hour;

        $data = [
            'greeting' => match (true) {
                $hour < 5 => __('Good night'),
                $hour < 11 => __('Good morning'),
                $hour < 18 => __('Hello'),
                default => __('Good evening'),
            },
        ];

        if ($this->householdId === null) {
            return $data;
        }

        $tasks = Collection::tasksFor($this->householdId);
        $dueProperty = $tasks->systemProperty('due');
        $assigneeProperty = $tasks->systemProperty('assignee');

        // Tasks with a due date first (overdue on top), then the rest in manual order.
        $openTodos = $this->visibleItems(Item::TYPE_TODO)->where('done', false)->inTaskLens(TaskContext::active(), (int) $this->householdId)->orderBy('position')->get()
            ->sortBy(fn (Item $todo) => [$dueProperty && $todo->propertyValue($dueProperty) ? 0 : 1, $dueProperty ? (string) $todo->propertyValue($dueProperty) : '', $todo->position])
            ->values();
        $openShopping = ShoppingListEntry::where('household_id', $this->householdId)->where('checked', false);
        $hasRecipes = $this->currentUser()->canUseAddon(Addons::RECIPES);
        $widgets = $this->visibleWidgets();
        $shows = fn (string $widget) => $this->widgetsLoaded && in_array($widget, $widgets, true);

        return $data + [
            'impulse' => \App\Support\Birkenbihl::impulseFor(now()),
            'today' => $this->widgetsLoaded ? \App\Support\TodayView::for($this->currentUser(), $this->householdId) : null,
            'decisions' => $this->widgetsLoaded ? Decisions::for($this->currentUser(), (int) $this->householdId, TaskContext::active()) : null,
            'onboarding' => \App\Support\Onboarding::isVisible($this->currentUser()) ? \App\Support\Onboarding::steps($this->currentUser()) : null,
            'tasksCollection' => $tasks,
            'dueProperty' => $dueProperty,
            'assigneeProperty' => $assigneeProperty,
            'openTodoCount' => $openTodos->count(),
            'overdueCount' => $dueProperty ? $openTodos->filter(fn (Item $todo) => ($todo->propertyValue($dueProperty) ?? '9999') < now()->toDateString())->count() : 0,
            'odysseyNextSteps' => $this->widgetsLoaded
                ? \App\Models\OdysseyPlan::where('user_id', $this->currentUser()->id)->get()
                    ->filter(fn ($plan) => trim((string) $plan->next_step) !== '')
                    ->map(fn ($plan) => ['variant' => $plan->variant, 'label' => \App\Models\OdysseyPlan::variants()[$plan->variant]['label'] ?? $plan->variant, 'step' => (string) $plan->next_step])
                    ->values()
                : collect(),
            'budgetAlerts' => ($this->widgetsLoaded && $this->currentUser()->canUseAddon(\App\Support\Addons::FINANCE) && ! \App\Support\Security\Vault::hidesArea($this->currentUser(), \App\Support\Security\Vault::FINANCE))
                ? collect(\App\Support\Finance\Budgets::status($this->currentUser(), (int) $this->householdId))
                    ->filter(fn ($row) => $row['percent'] >= 80 || $row['remaining'] < 0)
                    ->sortByDesc('percent')->take(3)->values()
                : collect(),
            'openTodos' => $openTodos->take(self::LIST_LIMIT),
            'recentNotes' => $this->visibleItems(Item::TYPE_NOTE)->latest('updated_at')->limit(self::LIST_LIMIT)->get(),
            'openShoppingCount' => (clone $openShopping)->count(),
            'openShopping' => $openShopping->latest()->limit(self::LIST_LIMIT)->get(),
            'inboxCount' => $this->visibleItems(Item::TYPE_INBOX)->count(),
            'inboxEntries' => $this->visibleItems(Item::TYPE_INBOX)->latest()->limit(3)->get(),
            'hasRecipes' => $hasRecipes,
            'todaysMeals' => $hasRecipes ? $this->todaysMeals() : collect(),
            'widgets' => $widgets,
            'closedCards' => count(array_filter($this->activeWidgets(), fn (string $key): bool => DashboardWidgets::isClosed($this->currentUser(), $key))),
            'allWidgets' => array_filter(DashboardWidgets::all(), fn (string $key) => $this->widgetAvailable($key), ARRAY_FILTER_USE_KEY),
            'dashboards' => $this->dashboards(),
            'activeDashboard' => $this->activeDashboard(),
            'portfolio' => $shows('portfolio') ? PortfolioLink::summary($this->currentUser()) : null,
            'portfolioEvents' => $shows('portfolio') ? array_slice(PortfolioLink::events($this->currentUser(), today(), today()->addDays(30)), 0, 3) : [],
            'weather' => $this->widgetsLoaded && $this->currentUser()->weather_latitude !== null
                ? \App\Support\Weather::stored($this->currentUser()->weather_latitude, $this->currentUser()->weather_longitude)
                : null,
            'realEstates' => $shows('real_estate')
                ? \App\Support\RealEstate\RealEstateLink::properties($this->currentUser(), $this->householdId)->map(fn ($realEstate) => ['model' => $realEstate, 'summary' => \App\Support\RealEstate\RealEstatePlan::summary($realEstate)])
                : collect(),
            'realEstateEvents' => $shows('real_estate') ? array_slice(\App\Support\RealEstate\RealEstateLink::events($this->currentUser(), $this->householdId, today()->subDays(30), today()->addDays(30)), 0, 3) : [],
            'taxYear' => $shows('tax') ? \App\Support\Finance\TaxYear::build($this->currentUser(), $this->householdId, (int) now()->year) : null,
            'deadlines' => $shows('deadlines') ? DashboardWidgets::deadlines($this->currentUser(), $this->householdId) : [],
            'monthlyCosts' => $shows('costs') ? DashboardWidgets::monthlyCosts($this->currentUser(), $this->householdId) : ['total' => 0, 'collections' => []],
            'lifeDates' => $shows('life') ? array_slice(\App\Support\Life\LifeDates::between($this->currentUser(), today(), today()->addDays(60)), 0, 6) : [],
            'freedom' => $shows('freedom') ? \App\Support\Finance\CashflowStatement::for($this->currentUser()) : null,
            'todayHabits' => in_array('habits', $widgets, true) ? $this->todayHabits() : [],
            'energyToday' => $shows('energy') && $this->householdId ? \App\Support\SmartHome\EnergyRecorder::energy($this->householdId, today()) : null,
            'energyNow' => $shows('energy') && $this->householdId ? \App\Support\SmartHome\EnergyRecorder::latest($this->householdId) : [],
            'homeBoard' => $shows('smart_home_board') ? \App\Models\SmartHomeDashboard::query()->visibleTo($this->currentUser(), $this->householdId)->find($this->currentUser()->nav_preferences['board'] ?? 0) : null,
            'favoriteDevices' => $shows('smart_home') && $this->householdId ? \App\Models\SmartHomeEntity::where('household_id', $this->householdId)->where('favorite', true)->orderBy('position')->get() : collect(),
            'todayMood' => in_array('habits', $widgets, true) ? \App\Models\JournalEntry::where('user_id', $this->currentUser()->id)->whereDate('date', today()->toDateString())->value('mood') : null,
        ];
    }

    /**
     * The habits due today with what was done and the share of the last 30 days.
     *
     * @return list<array{habit: \App\Models\Habit, value: int, done: bool, rate: ?int}>
     */
    private function todayHabits(): array
    {
        $habits = \App\Support\Life\HabitTracker::active($this->currentUser())->filter(fn (\App\Models\Habit $habit) => $habit->isDueOn(today()));
        $logs = \App\Support\Life\HabitTracker::logs($habits);

        return $habits->map(fn (\App\Models\Habit $habit) => [
            'habit' => $habit,
            'value' => $logs[$habit->id][today()->toDateString()] ?? 0,
            'done' => $habit->isFulfilledBy($logs[$habit->id][today()->toDateString()] ?? 0),
            'rate' => ($stats = \App\Support\Life\HabitTracker::stats($habit, $logs[$habit->id]))['planned'] > 0 ? $stats['rate'] : null,
        ])->values()->all();
    }

    /**
     * Today's meal plan in meal order; recipes the user can't see show their title only.
     *
     * @return \Illuminate\Support\Collection<int, MealPlan>
     */
    private function todaysMeals(): \Illuminate\Support\Collection
    {
        $mealOrder = array_flip(MealPlan::MEAL_TYPES);
        $meals = MealPlan::query()
            ->visibleTo($this->currentUser(), (int) $this->householdId)
            ->whereDate('date', today())
            ->with('recipe')
            ->get();

        return MealPlan::withVisibleRecipes($meals, $this->currentUser(), (int) $this->householdId)
            ->sortBy(fn (MealPlan $meal) => [$mealOrder[$meal->meal_type] ?? 9, $meal->id])
            ->values();
    }
}; ?>

<div x-on:page-primary.window="$wire.$toggle('customizing')">
    <x-slot name="header">
        <x-page-header :title="$greeting.', '.Auth::user()->name" :subtitle="now()->translatedFormat('l, j. F Y')">
            <x-header-link event="page-primary" icon="adjustments-horizontal" :label="__('Customize')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4 sm:space-y-6">
            @if ($householdId === null)
                <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5 text-gray-700 dark:text-gray-300">
                    {{ __('You are not a member of a household yet. Ask a household member for an invite code.') }}
                </div>
            @else
                @if ($dashboards->count() > 1)
                <div x-data="{
                    device() { return window.innerWidth < 1024 ? 'mobile' : 'desktop'; },
                    remember(id) { try { localStorage.setItem('e11-dashboard-' + this.device(), id); } catch (e) {} },
                    init() {
                        let saved = null;
                        try { saved = localStorage.getItem('e11-dashboard-' + this.device()); } catch (e) {}
                        if (saved) { $wire.switchDashboard(Number(saved)); } else { $wire.autoSelectForDevice(this.device()); }
                    },
                }">
                        <div class="flex flex-wrap items-center gap-2" role="tablist" aria-label="{{ __('Dashboards') }}">
                            @foreach ($dashboards as $dash)
                                <button type="button" wire:click="switchDashboard({{ $dash->id }})" x-on:click="remember({{ $dash->id }})" @class([
                                    'rounded-full px-3 py-1.5 text-sm font-medium ring-1 transition',
                                    'bg-indigo-600 text-white ring-indigo-600' => $dash->id === $activeDashboard->id,
                                    'bg-white text-gray-600 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-600' => $dash->id !== $activeDashboard->id,
                                ]) aria-pressed="{{ $dash->id === $activeDashboard->id ? 'true' : 'false' }}">{{ $dash->icon }} {{ $dash->name }}@if ($dash->device !== 'any')<span class="ms-1 opacity-60" title="{{ $dash->device === 'mobile' ? __('For the phone') : __('For the computer') }}">{{ $dash->device === 'mobile' ? '📱' : '💻' }}</span>@endif</button>
                            @endforeach
                        </div>
                </div>
                @endif

                @if ($customizing)
                    <section class="space-y-4 rounded-xl border border-dashed border-indigo-300 bg-indigo-50/50 p-4 dark:border-indigo-700 dark:bg-indigo-900/20">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Your dashboards') }}</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Save several – e.g. one for the phone and one for the computer, or private and work. A device-specific one is shown automatically on that device.') }}</p>
                            <ul class="mt-2 space-y-2">
                                @foreach ($dashboards as $dash)
                                    <li wire:key="dash-manage-{{ $dash->id }}" class="flex flex-wrap items-center gap-2 rounded-lg bg-white px-3 py-2 shadow-xs dark:bg-gray-800">
                                        <button type="button" wire:click="switchDashboard({{ $dash->id }})" @class(['shrink-0 rounded-full px-2 py-0.5 text-xs font-medium', 'bg-indigo-600 text-white' => $dash->id === $activeDashboard->id, 'text-indigo-600 ring-1 ring-indigo-300 dark:text-indigo-300 dark:ring-indigo-700' => $dash->id !== $activeDashboard->id])>{{ $dash->id === $activeDashboard->id ? '✏️ '.__('Editing') : __('Edit') }}</button>
                                        <input type="text" value="{{ $dash->name }}" wire:change="renameDashboard({{ $dash->id }}, $event.target.value)" maxlength="60" class="min-w-0 flex-1 border-0 border-b border-transparent bg-transparent px-0 py-1 text-sm focus:border-indigo-500 focus:ring-0 dark:text-gray-100" aria-label="{{ __('Dashboard name') }}" />
                                        <select wire:change="setDashboardDevice({{ $dash->id }}, $event.target.value)" class="rounded-md border-gray-300 py-1 text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" aria-label="{{ __('Show on') }}">
                                            <option value="any" @selected($dash->device === 'any')>{{ __('Any device') }}</option>
                                            <option value="mobile" @selected($dash->device === 'mobile')>📱 {{ __('Phone') }}</option>
                                            <option value="desktop" @selected($dash->device === 'desktop')>💻 {{ __('Computer') }}</option>
                                        </select>
                                        @if ($dashboards->count() > 1)
                                            <button type="button" wire:click="deleteDashboard({{ $dash->id }})" class="shrink-0 px-1 text-sm text-red-600 hover:text-red-700 dark:text-red-400" aria-label="{{ __('Delete dashboard :name', ['name' => $dash->name]) }}">✕</button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <form wire:submit="createDashboard" class="mt-2 flex items-center gap-2">
                                <span class="text-lg leading-none text-gray-500 dark:text-gray-400" aria-hidden="true">＋</span>
                                <input type="text" wire:model="newDashboardName" maxlength="60" placeholder="{{ __('New dashboard (e.g. “Work”, “Mobile”)') }}" class="min-w-0 flex-1 border-0 border-b border-transparent bg-transparent px-0 py-1 text-sm focus:border-indigo-500 focus:ring-0 dark:text-gray-100" aria-label="{{ __('New dashboard') }}" />
                                <button type="submit" class="shrink-0 rounded-lg bg-indigo-600 px-3 py-1 text-xs font-medium text-white hover:bg-indigo-500">{{ __('Add') }}</button>
                            </form>
                        </div>
                        <div class="border-t border-indigo-200/60 pt-3 dark:border-indigo-800/60">
                            <p class="text-sm text-gray-700 dark:text-gray-200">{{ __('Cards on “:name” – choose which you see and in which order.', ['name' => $activeDashboard->name]) }}</p>
                            <ul class="mt-3 grid gap-2 sm:grid-cols-2">
                                @foreach ($widgets as $index => $key)
                                    <li wire:key="widget-setting-{{ $key }}" class="flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm shadow-xs dark:bg-gray-800">
                                        <input type="checkbox" checked wire:click="toggleWidget('{{ $key }}')" class="rounded-sm border-gray-300 text-indigo-600" aria-label="{{ $allWidgets[$key]['label'] }}" />
                                        <span class="flex-1 text-gray-800 dark:text-gray-100">{{ $allWidgets[$key]['icon'] }} {{ $allWidgets[$key]['label'] }}</span>
                                        <button type="button" wire:click="moveWidget('{{ $key }}', -1)" @disabled($index === 0) class="px-1 text-gray-500 dark:text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="{{ __('Move up') }}">↑</button>
                                        <button type="button" wire:click="moveWidget('{{ $key }}', 1)" @disabled($loop->last) class="px-1 text-gray-500 dark:text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="{{ __('Move down') }}">↓</button>
                                    </li>
                                @endforeach
                                @foreach ($allWidgets as $key => $widget)
                                    @if (! in_array($key, $widgets, true))
                                        <li wire:key="widget-setting-{{ $key }}" class="flex items-center gap-2 rounded-lg bg-white/60 px-3 py-2 text-sm text-gray-500 dark:bg-gray-800/60">
                                            <input type="checkbox" wire:click="toggleWidget('{{ $key }}')" class="rounded-sm border-gray-300 text-indigo-600" aria-label="{{ $widget['label'] }}" />
                                            <span class="flex-1">{{ $widget['icon'] }} {{ $widget['label'] }}</span>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>
                            <button type="button" wire:click="resetWidgets" class="mt-3 text-xs text-gray-500 underline">{{ __('Reset cards to default') }}</button>
                            <x-primary-button type="button" wire:click="$set('customizing', false)" class="mt-3 w-full sm:float-end sm:w-auto">{{ __('Finish editing') }}</x-primary-button>
                        </div>
                    </section>
                @endif

                @if ($onboarding)
                    @php
                        $onboardingDone = collect($onboarding)->where('done', true)->count();
                        $onboardingTotal = count($onboarding);
                    @endphp
                    <section class="rounded-2xl bg-white p-4 shadow-xs sm:p-5 dark:bg-gray-800" aria-labelledby="onboarding-heading" x-data="{ showDone: false, all: false }">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <h3 id="onboarding-heading" class="font-semibold text-gray-900 dark:text-gray-100">👋 {{ __('First steps') }}</h3>
                                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __(':done of :total done – a few minutes to get the most out of :app.', ['done' => $onboardingDone, 'total' => $onboardingTotal, 'app' => config('app.name')]) }}</p>
                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $onboardingDone }}" aria-valuemin="0" aria-valuemax="{{ $onboardingTotal }}" aria-label="{{ __('First steps') }}">
                                    <div class="h-full rounded-full bg-indigo-600 dark:bg-indigo-400" style="width: {{ round($onboardingDone / max(1, $onboardingTotal) * 100) }}%"></div>
                                </div>
                            </div>
                            <button type="button" wire:click="dismissOnboarding" class="text-sm text-gray-500 hover:text-gray-800 dark:text-gray-400" title="{{ __('Hide') }}" aria-label="{{ __('Hide first steps') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                        </div>
                        <ol class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach (collect($onboarding)->sortBy('done') as $step)
                                <li wire:key="onboarding-{{ $step['key'] }}" @if (! $loop->first && ! $step['done']) x-bind:class="{ 'max-sm:hidden': ! all }" class="max-sm:hidden" @endif @if ($step['done']) x-show="showDone" x-cloak @endif>
                                    <a href="{{ $step['url'] }}" wire:navigate @class(['flex h-full gap-3 rounded-xl bg-gray-50 p-3 text-sm hover:bg-gray-100 dark:bg-gray-700/50 dark:hover:bg-gray-700', 'opacity-60' => $step['done']])>
                                        <span aria-hidden="true">{{ $step['done'] ? '✅' : '⬜' }}</span>
                                        <span>
                                            <span @class(['block font-medium text-gray-900 dark:text-gray-100', 'line-through' => $step['done']])>{{ $step['label'] }}<span class="sr-only">{{ $step['done'] ? ' – '.__('done') : '' }}</span></span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $step['hint'] }}</span>
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ol>
                        @if ($onboardingTotal - $onboardingDone > 1)
                            <button type="button" x-show="! all" x-on:click="all = true" class="mt-2 min-h-9 text-sm font-medium text-indigo-700 sm:hidden dark:text-indigo-300">{{ __('Show all steps') }}</button>
                        @endif
                        @if ($onboardingDone > 0)
                            <button type="button" x-on:click="showDone = ! showDone" class="mt-2 text-xs text-indigo-700 hover:underline dark:text-indigo-300" x-text="showDone ? @js(__('Hide completed')) : @js(trans_choice(':count completed step|:count completed steps', $onboardingDone))"></button>
                        @endif
                    </section>
                @endif

                @if (isset(\App\Support\Navigation::modules(auth()->user())['shopping']))
                    <div class="flex gap-2">
                        <a href="{{ route('shopping-list.scan') }}" wire:navigate class="flex min-h-12 flex-1 items-center justify-center gap-2 rounded-2xl bg-white px-3 text-sm font-medium text-gray-900 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700"><x-icon name="camera" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />{{ __('Scan items') }}</a>
                        <a href="{{ route('shopping-list.index') }}" wire:navigate class="flex min-h-12 flex-1 items-center justify-center gap-2 rounded-2xl bg-white px-3 text-sm font-medium text-gray-900 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700"><x-icon name="shopping-cart" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />{{ $openShoppingCount > 0 ? trans_choice(':count shopping item|:count shopping items', $openShoppingCount) : __('Shopping List') }}</a>
                    </div>
                @endif

                @if ($decisions)
                    @include('today.decisions')
                @endif

                <section class="rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800" aria-labelledby="today-heading" @if (! $widgetsLoaded) wire:init="loadWidgets" @endif>
                    @if (! $today)
                        <div class="animate-pulse space-y-3" aria-busy="true">
                            <div class="h-5 w-1/4 rounded-sm bg-gray-200 dark:bg-gray-700"></div>
                            <div class="h-4 w-2/3 rounded-sm bg-gray-100 dark:bg-gray-700/60"></div>
                            <div class="h-4 w-1/2 rounded-sm bg-gray-100 dark:bg-gray-700/60"></div>
                        </div>
                    @else
                        @php($sourceIcons = ['tasks' => '✅', 'dates' => '📌', 'meals' => '🍳', 'real_estate' => '🏠', 'business' => '💼', 'portfolio' => '📈', 'life' => '🗂️', 'external' => '🗓️'])
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 id="today-heading" class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $today['mode'] === 'morning' ? '🌅' : ($today['mode'] === 'day' ? '☀️' : '🌙') }} {{ $today['title'] }}</h3>
                            <span class="flex items-center gap-3">
                                <a href="{{ route('routine.index') }}" wire:navigate class="inline-flex min-h-9 items-center text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $today['mode'] === 'evening' ? '🌙 '.__('Evening routine') : '☀️ '.__('Morning routine') }} →</a>
                                <a href="{{ route('calendar.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Calendar') }} →</a>
                            </span>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            @if ($today['next'])
                                <span class="rounded-full bg-indigo-50 px-2.5 py-1 font-medium text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200">⏭ {{ $today['minutesUntilNext'] < 1 ? __('Now') : ($today['minutesUntilNext'] < 60 ? __('In :minutes min', ['minutes' => $today['minutesUntilNext']]) : __('At :time', ['time' => $today['next']['time']])) }}: {{ \Illuminate\Support\Str::limit($today['next']['title'], 40) }}</span>
                            @endif
                            @if ($weather)
                                <span class="rounded-full bg-sky-50 px-2.5 py-1 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200">{{ $weather['icon'] }} {{ $weather['min'] }}–{{ $weather['max'] }} °C · {{ __('rain :percent %', ['percent' => $weather['rain']]) }}</span>
                            @endif
                            @if ($today['done'] > 0)
                                <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200">✓ {{ trans_choice(':count done today|:count done today', $today['done']) }}</span>
                            @endif
                        </div>
                        @if ($today['mode'] === 'evening')
                            <a href="{{ route('tasks.day', ['date' => today()->addDay()->toDateString(), 'plan' => 1]) }}" wire:navigate class="mt-3 flex min-h-11 items-center justify-center gap-2 rounded-xl bg-indigo-50 px-4 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/30 dark:text-indigo-200 dark:hover:bg-indigo-900/50"><x-icon name="calendar-days" class="size-5" />{{ __('Plan tomorrow') }}</a>
                        @endif
                        {{-- What is to be decided stands above; here are the appointments and what has a time. --}}
                        @php($today['events'] = array_values(array_filter($today['events'], fn (array $event): bool => $event['time'] !== null || ! in_array($event['task_id'], array_filter(array_column($decisions['entries'], 'task_id')), true))))
                        @if ($today['events'] === [])
                            <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ __('No appointments today.') }}</p>
                        @else
                            <ol class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($today['events'] as $index => $event)
                                    <li wire:key="today-{{ $index }}-{{ md5($event['title']) }}" @class(['flex items-center gap-3 py-2', 'opacity-50' => $event['past']])>
                                        <span class="w-16 shrink-0 whitespace-nowrap text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $event['time'] ?? __('All day') }}</span>
                                        @if ($event['task_id'])
                                            <input type="checkbox" wire:click="toggleTodo({{ $event['task_id'] }})" class="size-5 shrink-0 rounded-full border-gray-300 text-emerald-600" aria-label="{{ __('Mark :title as done', ['title' => $event['title']]) }}">
                                        @else
                                            <span class="w-5 shrink-0 text-center" aria-hidden="true">{{ $sourceIcons[$event['source']] ?? '•' }}</span>
                                        @endif
                                        <a href="{{ $event['url'] }}" @if ($event['task_id']) data-open-task="{{ $event['task_id'] }}" @else wire:navigate @endif @class(['min-w-0 flex-1 truncate text-sm text-gray-900 hover:underline dark:text-gray-100', 'font-semibold' => $today['next'] && $event === $today['next']])>{{ $event['title'] }}</a>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                        @if ($today['tomorrow'] !== [])
                            <h4 class="mt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Tomorrow') }}</h4>
                            <ul class="mt-1 space-y-1 text-sm">
                                @foreach (array_slice($today['tomorrow'], 0, 6) as $index => $event)
                                    <li wire:key="tomorrow-{{ $index }}" class="flex gap-3"><span class="w-14 shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $event['time'] ?? '–' }}</span><a href="{{ $event['url'] }}" wire:navigate class="min-w-0 flex-1 truncate text-gray-800 hover:underline dark:text-gray-200">{{ ($sourceIcons[$event['source']] ?? '•').' '.$event['title'] }}</a></li>
                                @endforeach
                                @if (count($today['tomorrow']) > 6)
                                    <li class="text-xs text-gray-500">{{ __('and :count more', ['count' => count($today['tomorrow']) - 6]) }}</li>
                                @endif
                            </ul>
                        @endif
                    @endif
                </section>

                @if ($odysseyNextSteps->isNotEmpty())
                    <section class="rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800" aria-labelledby="odyssey-heading">
                        <div class="flex items-center justify-between gap-3">
                            <h3 id="odyssey-heading" class="font-semibold text-gray-900 dark:text-gray-100">🧭 {{ __('Your next small step') }}</h3>
                            <a href="{{ route('odyssey.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Odyssey plan') }} →</a>
                        </div>
                        <ul class="mt-3 space-y-2">
                            @foreach ($odysseyNextSteps as $next)
                                <li wire:key="odyssey-{{ $next['variant'] }}">
                                    <a href="{{ route('odyssey.index', ['tab' => $next['variant']]) }}" wire:navigate class="flex items-start gap-2 text-sm hover:underline">
                                        <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $next['label'] }}:</span>
                                        <span class="min-w-0 flex-1 text-gray-900 dark:text-gray-100">{{ $next['step'] }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if ($closedCards > 0)
                    <a href="{{ route('vault.unlock') }}" class="flex min-h-12 items-center gap-3 rounded-2xl bg-white px-4 py-3 text-sm text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-300">
                        <x-icon name="shield-check" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />
                        <span class="min-w-0 flex-1">{{ trans_choice(':count protected card is closed|:count protected cards are closed', $closedCards) }}</span>
                        <span class="font-medium text-indigo-600 dark:text-indigo-400">{{ __('Open') }}</span>
                    </a>
                @endif

                @if ($budgetAlerts->isNotEmpty())
                    <section class="rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800" aria-labelledby="budget-heading">
                        <div class="flex items-center justify-between gap-3">
                            <h3 id="budget-heading" class="font-semibold text-gray-900 dark:text-gray-100">💶 {{ __('Budget this month') }}</h3>
                            <a href="{{ route('finance.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Finances') }} →</a>
                        </div>
                        <ul class="mt-3 space-y-2">
                            @foreach ($budgetAlerts as $alert)
                                <li wire:key="budget-{{ $loop->index }}">
                                    <div class="flex items-center justify-between gap-2 text-sm">
                                        <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $alert['icon'] }} {{ $alert['label'] }}</span>
                                        <span @class(['shrink-0 tabular-nums font-medium', 'text-red-600 dark:text-red-400' => $alert['remaining'] < 0, 'text-amber-600 dark:text-amber-400' => $alert['remaining'] >= 0])>{{ number_format($alert['spent'], 0, ',', '.') }} / {{ number_format($alert['available'], 0, ',', '.') }} €</span>
                                    </div>
                                    <span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) min(100, $alert['percent']) }}">
                                        <span @class(['block h-full rounded-full', 'bg-red-500' => $alert['remaining'] < 0, 'bg-amber-500' => $alert['remaining'] >= 0]) style="width: {{ min(100, $alert['percent']) }}%"></span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{-- Phones have "+" in the tab bar for this --}}
                <section class="hidden rounded-2xl bg-white p-5 shadow-xs sm:block dark:bg-gray-800">
                    <div class="flex items-center justify-between gap-3 mb-3">
                        <h3 class="font-medium text-gray-900 dark:text-gray-100">{{ __('Quick capture') }}</h3>
                        <a href="{{ route('inbox.index') }}" wire:navigate class="text-sm text-indigo-600 dark:text-indigo-400 underline">
                            {{ trans_choice(':count entry in the inbox|:count entries in the inbox', $inboxCount) }}
                        </a>
                    </div>
                    <livewire:quick-capture />
                </section>

                <div class="grid gap-4 sm:gap-6 md:grid-cols-2 xl:grid-cols-3" x-sort="$wire.sortWidget($item, $position)" x-sort:config="{ handle: '.widget-handle', animation: 180, ghostClass: 'opacity-40' }">
                    @foreach ($widgets as $widget)
                        <div wire:key="widget-{{ $widget }}" x-sort:item="@js($widget)" @class(['group/widget relative', 'md:col-span-2 xl:col-span-3' => $widget === 'smart_home_board'])>
                            @if ($customizing)
                                <button type="button" class="widget-handle absolute right-2 top-2 z-10 cursor-grab rounded-md bg-white px-3 py-1.5 text-sm text-gray-500 dark:text-gray-400 shadow-xs ring-1 ring-gray-200 hover:text-gray-700 dark:bg-gray-900/80 dark:ring-gray-700" title="{{ __('Drag to move the card') }}" aria-label="{{ __('Drag to move the card') }}">⋮⋮</button>
                            @endif
                        @if (! $widgetsLoaded && in_array($widget, $this::LAZY_WIDGETS, true))
                            <section class="animate-pulse rounded-lg bg-white p-6 shadow-xs dark:bg-gray-800" aria-busy="true" aria-label="{{ $allWidgets[$widget]['label'] ?? __('Loading …') }}">
                                <div class="h-4 w-1/3 rounded-sm bg-gray-200 dark:bg-gray-700"></div>
                                <div class="mt-4 h-8 w-1/2 rounded-sm bg-gray-100 dark:bg-gray-700/60"></div>
                                <div class="mt-3 h-3 w-2/3 rounded-sm bg-gray-100 dark:bg-gray-700/60"></div>
                            </section>
                        @else
                        @switch($widget)
                            @case('tasks')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Open tasks')" :count="$openTodoCount" :href="route('tasks.index')" />
                        @if ($overdueCount > 0)
                            <button type="button" x-data x-on:click="$dispatch('open-replan')" class="mt-1 min-h-8 text-xs font-medium text-indigo-600 underline dark:text-indigo-300">{{ trans_choice('Give :count thing a new day|Give :count things a new day', $overdueCount) }}</button>
                        @endif
                        <ul class="mt-3 space-y-1">
                            @forelse ($openTodos as $todo)
                                <li wire:key="dashboard-todo-{{ $todo->id }}-{{ $todo->updated_at?->timestamp }}">
                                    <div
                                        x-data="e11Swipe({
                                            onRight: () => $wire.toggleTodo({{ $todo->id }}),
                                            leaveOnRight: true,
                                            onLeft: () => $wire.postponeTodo({{ $todo->id }}),
                                        })"
                                        class="relative overflow-hidden rounded-lg"
                                    >
                                        <div class="absolute inset-0 flex items-center justify-between px-3 text-sm text-white" aria-hidden="true" :class="dx > 0 ? 'bg-green-600' : (dx < 0 ? 'bg-amber-500' : '')">
                                            <span x-show="dx > 0">✓ {{ __('Done') }}</span>
                                            <span x-show="dx < 0" class="ml-auto">{{ __('Tomorrow') }} →</span>
                                        </div>
                                        <div
                                            x-ref="content"
                                            style="touch-action: pan-y"
                                            x-on:pointerdown="start($event)"
                                            x-on:pointermove="move($event)"
                                            x-on:pointerup="end()"
                                            x-on:pointercancel="end()"
                                            :class="{ 'opacity-40': leaving }"
                                            class="group flex items-center gap-3 rounded-lg bg-white px-1.5 py-1.5 transition hover:bg-gray-50 dark:bg-gray-800 dark:hover:bg-gray-700/40"
                                        >
                                            <input
                                                type="checkbox"
                                                wire:click="toggleTodo({{ $todo->id }})"
                                                aria-label="{{ __('Mark :title as done', ['title' => $todo->title]) }}"
                                                class="size-5 shrink-0 rounded-full border-gray-300 dark:border-gray-600 text-emerald-600 shadow-xs focus:ring-emerald-500"
                                            />
                                            <a href="{{ route('tasks.index', ['task' => $todo->id]) }}" data-open-task="{{ $todo->id }}" class="flex min-w-0 flex-1 items-center gap-2" aria-label="{{ __('Open :title', ['title' => $todo->title]) }}">
                                                <span class="min-w-0 flex-1 truncate text-gray-900 group-hover:underline dark:text-gray-100">{{ $todo->title }}</span>
                                                @if ($todo->isPrivate())
                                                    <x-private-badge />
                                                @endif
                                                @if ($dueProperty && ($due = $todo->propertyValue($dueProperty)))
                                                    <span @class([
                                                        'shrink-0 rounded-sm px-1.5 py-0.5 text-xs',
                                                        'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' => $due < now()->toDateString(),
                                                        'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $due === now()->toDateString(),
                                                        'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $due > now()->toDateString(),
                                                    ])>
                                                        {{ $due === now()->toDateString() ? __('Today') : \Illuminate\Support\Carbon::parse($due)->translatedFormat('j. M') }}
                                                    </span>
                                                @endif
                                                <span class="shrink-0 text-gray-300 opacity-0 transition group-hover:opacity-100 dark:text-gray-600" aria-hidden="true">→</span>
                                            </a>
                                        </div>
                                    </div>
                                </li>
                            @empty
                                <li class="rounded-lg bg-gray-50 px-3 py-4 text-center text-sm text-gray-500 dark:bg-gray-900/40 dark:text-gray-400">🎉 {{ __('All done!') }}</li>
                            @endforelse
                        </ul>
                        <form wire:submit="addDashboardTask" class="mt-3 flex items-center gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                            <span class="text-lg leading-none text-gray-500 dark:text-gray-400" aria-hidden="true">＋</span>
                            <input type="text" wire:model="newTask" maxlength="255" placeholder="{{ __('Add a task … e.g. “Call back tomorrow !high”') }}" aria-label="{{ __('Add a task') }}" class="min-w-0 flex-1 border-0 border-b border-transparent bg-transparent px-0 py-1 text-sm text-gray-900 placeholder:text-gray-400 focus:border-indigo-500 focus:ring-0 dark:text-gray-100" />
                        </form>
                    </section>
                                @break
                            @case('energy')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Energy today')" :href="route('smart-home.index', ['tab' => 'energy'])" />
                        @if (! $energyToday || array_filter($energyToday, fn ($value) => $value !== null) === [])
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Connect evcc under Smart home to see PV, consumption and charging here.') }}</p>
                        @else
                            @php($kwh = fn (?float $value) => $value === null ? '–' : number_format($value, 1, ',', '.').' kWh')
                            <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                                <div><dt class="text-xs text-gray-500 dark:text-gray-400">☀️ {{ __('PV yield') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $kwh($energyToday['pv_kwh']) }}@if (isset($energyNow['pv'])) <span class="text-xs font-normal text-gray-500">· {{ __('now :power', ['power' => number_format($energyNow['pv'] / 1000, 1, ',', '.').' kW']) }}</span>@endif</dd></div>
                                <div><dt class="text-xs text-gray-500 dark:text-gray-400">🏠 {{ __('Consumption') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $kwh($energyToday['home_kwh']) }}</dd></div>
                                <div><dt class="text-xs text-gray-500 dark:text-gray-400">⬆️ {{ __('Feed-in') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $kwh($energyToday['export_kwh']) }}</dd></div>
                                <div><dt class="text-xs text-gray-500 dark:text-gray-400">🚗 {{ __('Car') }}</dt><dd class="font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ isset($energyNow['vehicleSoc']) ? number_format($energyNow['vehicleSoc'], 0).' %' : '–' }} · {{ $kwh($energyToday['charged_kwh']) }}</dd></div>
                            </dl>
                        @endif
                    </section>
                                @break
                            @case('smart_home')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Favourite devices')" :href="route('smart-home.index')" />
                        @if ($favoriteDevices->isEmpty())
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Mark devices with ★ under Smart home › Connections & devices.') }}</p>
                        @else
                            <div class="mt-3 grid grid-cols-2 gap-2">
                                @foreach ($favoriteDevices as $device)
                                    @php($critical = \App\Support\SmartHome\EntityControl::isCritical($device))
                                    <button type="button" wire:key="favorite-{{ $device->id }}" wire:click="pressFavorite({{ $device->id }}, {{ $critical ? 'true' : 'false' }})" @if ($critical) wire:confirm="{{ __('Really switch :name?', ['name' => $device->name]) }}" @endif
                                        @class(['flex items-center gap-2 rounded-xl px-3 py-2 text-start text-sm active:scale-[0.97]', 'bg-amber-100 dark:bg-amber-900/40' => $device->isOn() && ! $device->isRunnable(), 'bg-gray-50 dark:bg-gray-900/40' => ! $device->isOn() || $device->isRunnable()])>
                                        <span>{{ $device->icon() }}</span><span class="min-w-0"><span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $device->name }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $device->isRunnable() ? __('Start') : $device->displayState() }}</span></span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </section>
                                @break
                            @case('smart_home_board')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-4">
                        @if ($homeBoard)
                            <livewire:smart-home.dashboard :dashboard-id="$homeBoard->id" wire:key="home-board-{{ $homeBoard->id }}" />
                        @else
                            <x-dashboard-card-header :title="__('Smart home dashboard')" :href="route('smart-home.index')" />
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Open a dashboard under Smart home and choose “☆ Show on overview”.') }}</p>
                        @endif
                    </section>
                                @break
                            @case('habits')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Habits today')" :count="count($todayHabits) ? collect($todayHabits)->where('done', true)->count().' / '.count($todayHabits) : null" :href="route('journal.index')" />
                        @if ($todayHabits === [] && ($habitBreak = \App\Models\HabitBreak::covering((int) auth()->id(), today())))
                            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ $habitBreak->label() }} · {{ __('Your habits pause today.') }}</p>
                        @elseif ($todayHabits === [])
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No habits for today yet.') }} <a href="{{ route('journal.index', ['tab' => 'habits']) }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Add a habit') }}</a></p>
                        @else
                            <ul class="mt-3 space-y-2">
                                @foreach ($todayHabits as $row)
                                    <li wire:key="dashboard-habit-{{ $row['habit']->id }}" class="flex items-center gap-3">
                                        <button type="button" wire:click="tapHabit({{ $row['habit']->id }})" aria-pressed="{{ $row['done'] ? 'true' : 'false' }}" @class(['flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm', 'bg-emerald-500 text-white' => $row['done'], 'ring-2 ring-gray-300 text-transparent hover:ring-emerald-400 dark:ring-gray-600' => ! $row['done']]) aria-label="{{ $row['habit']->type === 'count' ? __('One more') : ($row['done'] ? __('Not done') : __('Done')) }}: {{ $row['habit']->name }}">{{ $row['habit']->type === 'count' && ! $row['done'] ? '＋' : '✓' }}</button>
                                        <span @class(['min-w-0 flex-1 truncate', 'text-gray-900 dark:text-gray-100' => ! $row['done'], 'text-gray-500 line-through dark:text-gray-400' => $row['done']])>{{ $row['habit']->icon }} {{ $row['habit']->name }}@if ($row['habit']->type === 'count') <span class="text-xs text-gray-500">{{ $row['value'] }}/{{ $row['habit']->target }}</span>@endif</span>
                                        @if ($row['rate'] !== null)<span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" title="{{ __('Last 30 days') }}">{{ $row['rate'] }} %</span>@endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <a href="{{ route('journal.index') }}" wire:navigate class="mt-3 block text-xs text-gray-500 hover:underline dark:text-gray-400">{{ $todayMood ? \App\Support\Life\Journal::moods()[$todayMood]['icon'].' '.__('Mood noted') : '📔 '.__('How is your day? Write in your journal') }} →</a>
                    </section>
                                @break
                            @case('shopping')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Shopping List')" :count="$openShoppingCount" :href="route('shopping-list.index')" />
                        <ul class="mt-3 space-y-1">
                            @forelse ($openShopping as $entry)
                                <li wire:key="dashboard-shopping-{{ $entry->id }}" class="text-gray-900 dark:text-gray-100">
                                    {{ $entry->label }}
                                    @if ($entry->quantity)
                                        <span class="text-sm text-gray-500 dark:text-gray-400">({{ $entry->quantity }})</span>
                                    @endif
                                </li>
                            @empty
                                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing to buy.') }}</li>
                            @endforelse
                        </ul>
                    </section>
                                @break
                            @case('impulse')
                    <section class="rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 p-6 text-white shadow-xs">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="text-xs font-semibold uppercase tracking-wide text-indigo-100">💡 {{ __('Daily impulse') }}</h2>
                            <a href="{{ route('impulses.index') }}" wire:navigate class="shrink-0 text-xs text-indigo-100 hover:text-white hover:underline">{{ __('More') }} →</a>
                        </div>
                        <h3 class="mt-2 text-base font-semibold">{{ $impulse['icon'] }} {{ $impulse['title'] }}</h3>
                        <p class="mt-1 text-sm text-indigo-50">{{ $impulse['tip'] }}</p>
                        <p class="mt-2 text-[0.6875rem] text-indigo-200">{{ __('after Vera F. Birkenbihl') }}</p>
                    </section>
                                @break
                            @case('pages')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Recent pages')" :href="route('pages.index')" />
                        <ul class="mt-3 space-y-2">
                            @forelse ($recentNotes as $note)
                                <li wire:key="dashboard-note-{{ $note->id }}" class="flex items-center gap-2">
                                    <a href="{{ route('pages.index', ['item' => $note->id]) }}" wire:navigate class="text-indigo-600 dark:text-indigo-400 hover:underline truncate">
                                        {{ $note->displayIcon() }} {{ $note->title }}
                                    </a>
                                    @if ($note->isPrivate())
                                        <x-private-badge />
                                    @endif
                                </li>
                            @empty
                                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No pages yet.') }}</li>
                            @endforelse
                        </ul>
                    </section>
                                @break
                            @case('meals')
                        <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                            <x-dashboard-card-header :title="__('Today on the meal plan')" :href="route('recipes.plan')" />
                            <ul class="mt-3 space-y-2">
                                @forelse ($todaysMeals as $meal)
                                    <li wire:key="dashboard-meal-{{ $meal->id }}" class="flex items-baseline gap-2">
                                        <span class="w-20 shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ \App\Models\MealPlan::mealTypeLabel($meal->meal_type) }}</span>
                                        @if ($meal->recipe)
                                            <a href="{{ route('recipes.show', $meal->recipe) }}" wire:navigate class="min-w-0 truncate text-indigo-600 dark:text-indigo-400 hover:underline">{{ $meal->recipe->title }}</a>
                                        @else
                                            <span class="min-w-0 truncate text-gray-900 dark:text-gray-100">{{ $meal->title }}</span>
                                        @endif
                                    </li>
                                @empty
                                    <li class="text-sm text-gray-500 dark:text-gray-400">
                                        {{ __('Nothing planned yet.') }}
                                        <a href="{{ route('recipes.plan') }}" wire:navigate class="text-indigo-600 dark:text-indigo-400 underline">{{ __('Plan the week') }}</a>
                                    </li>
                                @endforelse
                            </ul>
                        </section>
                                @break
                            @case('inbox')
                        <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                            <x-dashboard-card-header :title="__('Inbox')" :count="$inboxCount" :href="route('inbox.index')" />
                            <ul class="mt-3 space-y-1">
                                @forelse ($inboxEntries as $entry)
                                    <li wire:key="dashboard-inbox-{{ $entry->id }}-{{ $entry->updated_at?->timestamp }}">
                                        <a href="{{ route('inbox.index') }}" data-open-inbox="{{ $entry->id }}" class="block truncate text-gray-900 hover:underline dark:text-gray-100">{{ $entry->title }}</a>
                                    </li>
                                @empty
                                    <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('Inbox is empty.') }}</li>
                                @endforelse
                            </ul>
                        </section>
                                @break
                            @case('weather')
                        <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                            <x-dashboard-card-header :title="__('Weather today')" />
                            @if ($weather)
                                <div class="mt-3 flex items-center gap-4">
                                    <span class="text-5xl" aria-hidden="true">{{ $weather['icon'] }}</span>
                                    <div>
                                        <p class="text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $weather['min'] }}–{{ $weather['max'] }} °C</p>
                                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $weather['label'] }} · {{ __('rain :percent %', ['percent' => $weather['rain']]) }}</p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ auth()->user()->weather_place }}</p>
                                    </div>
                                </div>
                            @elseif (auth()->user()->weather_place)
                                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('The weather service is not reachable right now.') }}</p>
                            @else
                                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                                    {{ __('Set your place in the profile to see the weather here.') }}
                                    <a href="{{ route('profile') }}#briefing-place" class="text-indigo-600 underline dark:text-indigo-400">{{ __('Set place') }}</a>
                                </p>
                            @endif
                        </section>
                                @break
                            @case('deadlines')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Deadlines (next 30 days)')" :count="count($deadlines) ?: null" />
                        <ul class="mt-3 space-y-2">
                            @forelse ($deadlines as $row)
                                <li wire:key="dashboard-deadline-{{ $row['entry']->id }}-{{ $row['property']->id }}" class="flex items-center gap-3">
                                    <span aria-hidden="true">{{ $row['collection']->displayIcon() }}</span>
                                    <a href="{{ route('collections.show', ['collection' => $row['collection']->id, 'entry' => $row['entry']->id]) }}" wire:navigate class="min-w-0 flex-1">
                                        <span class="block truncate text-gray-900 hover:underline dark:text-gray-100">{{ $row['entry']->title }}</span>
                                        <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $row['property']->name }}</span>
                                    </a>
                                    <span @class([
                                        'shrink-0 rounded-sm px-1.5 py-0.5 text-xs text-end',
                                        'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' => $row['days'] < 0,
                                        'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $row['days'] >= 0 && $row['days'] <= 7,
                                        'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $row['days'] > 7,
                                    ])>{{ \Illuminate\Support\Carbon::parse($row['date'])->translatedFormat('j. M') }}<br><span class="opacity-80">{{ $row['days'] === 0 ? __('today') : ($row['days'] > 0 ? trans_choice('in :count day|in :count days', $row['days']) : trans_choice(':count day ago|:count days ago', -$row['days'])) }}</span></span>
                                </li>
                            @empty
                                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No deadlines in the next 30 days.') }}</li>
                            @endforelse
                        </ul>
                    </section>
                                @break
                            @case('portfolio')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Portfolio')" :href="route('portfolio.index')" />
                        @php($tone = fn (?float $value) => $value > 0 ? 'text-emerald-700 dark:text-emerald-400' : ($value < 0 ? 'text-orange-700 dark:text-orange-400' : 'text-gray-500 dark:text-gray-400'))
                        @if ($portfolio === null)
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Create a portfolio to see its value here.') }}</p>
                        @else
                            <p class="mt-2 text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ number_format($portfolio['value'], 2, ',', '.') }} €</p>
                            <p class="text-xs tabular-nums">
                                @if ($portfolio['day_change'] !== null)
                                    <span class="{{ $tone($portfolio['day_change']) }}">{{ __('Today') }} {{ $portfolio['day_change'] >= 0 ? '+' : '' }}{{ number_format($portfolio['day_change'], 2, ',', '.') }} €@if ($portfolio['day_change_percent'] !== null) ({{ number_format($portfolio['day_change_percent'], 2, ',', '.') }} %)@endif</span> ·
                                @endif
                                <span class="{{ $tone($portfolio['gain']) }}">{{ __('Total') }} {{ $portfolio['gain'] >= 0 ? '+' : '' }}{{ number_format($portfolio['gain'], 2, ',', '.') }} €</span>
                            </p>
                            @if ($portfolio['movers'] !== [])
                                <ul class="mt-3 space-y-1 text-sm">
                                    @foreach ($portfolio['movers'] as $mover)
                                        <li wire:key="dashboard-mover-{{ $mover['symbol'] }}" class="flex items-center justify-between gap-2">
                                            <a href="{{ route('portfolio.security', ['symbol' => $mover['symbol']]) }}" wire:navigate class="truncate text-gray-700 hover:underline dark:text-gray-300">{{ $mover['name'] }}</a>
                                            <span class="shrink-0 tabular-nums {{ $tone($mover['change']) }}">{{ $mover['change'] >= 0 ? '+' : '' }}{{ number_format($mover['change'], 2, ',', '.') }} %</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @endif
                        @if ($portfolioEvents !== [])
                            <ul class="mt-3 space-y-1 border-t border-gray-100 pt-3 text-xs text-gray-600 dark:border-gray-700 dark:text-gray-400">
                                @foreach ($portfolioEvents as $event)
                                    <li wire:key="dashboard-portfolio-event-{{ $event['uid'] }}" class="flex justify-between gap-2">
                                        <span class="truncate">{{ $event['kind'] === 'dividend' ? '💰' : '📈' }} {{ $event['title'] }}</span>
                                        <span class="shrink-0">{{ \Illuminate\Support\Carbon::parse($event['date'])->translatedFormat('j. M') }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                                @break
                            @case('real_estate')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Real estate')" :href="route('real-estate.index')" />
                        @forelse ($realEstates as $row)
                            <a href="{{ route('real-estate.show', $row['model']) }}" wire:navigate wire:key="dashboard-real-estate-{{ $row['model']->id }}" class="mt-3 block rounded-lg p-2 hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                <p class="flex justify-between gap-2 text-sm"><span class="truncate font-medium text-gray-900 dark:text-gray-100">🏠 {{ $row['model']->name }}</span><span class="shrink-0 text-gray-500 dark:text-gray-400">{{ \App\Models\RealEstate::statusLabels()[$row['model']->status] ?? '' }}</span></p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ __(':paid of :total paid', ['paid' => number_format($row['summary']['paid_total'], 0, ',', '.').' €', 'total' => number_format($row['summary']['expected_total'], 0, ',', '.').' €']) }}
                                    · <span @class(['text-red-700 dark:text-red-400' => $row['summary']['funding']['gap'] > 0])>{{ $row['summary']['funding']['gap'] > 0 ? '⚠ '.__('gap :amount', ['amount' => number_format($row['summary']['funding']['gap'], 0, ',', '.').' €']) : '✓ '.__('financed') }}</span>
                                </p>
                                @if ($row['summary']['progress'] !== null)
                                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $row['summary']['progress'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ __('Renovation progress') }}"><div class="h-full rounded-full bg-indigo-500" style="width: {{ $row['summary']['progress'] }}%"></div></div>
                                @endif
                            </a>
                        @empty
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No property yet.') }} <a href="{{ route('real-estate.index') }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Plan a property') }}</a></p>
                        @endforelse
                        @if ($realEstateEvents !== [])
                            <ul class="mt-3 space-y-1 border-t border-gray-100 pt-2 text-xs dark:border-gray-700">
                                @foreach ($realEstateEvents as $event)
                                    <li @class(['text-red-700 dark:text-red-400' => $event['overdue'], 'text-gray-600 dark:text-gray-300' => ! $event['overdue']])>{{ \Illuminate\Support\Carbon::parse($event['date'])->translatedFormat('j. M') }} · {{ $event['title'] }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                                @break
                            @case('tax')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Tax :year', ['year' => now()->year])" :href="route('finance.index', ['tab' => 'tax'])" />
                        @if ($taxYear)
                            <p @class(['mt-2 text-3xl font-semibold', 'text-green-700 dark:text-green-400' => $taxYear['effect'] >= 0, 'text-red-700 dark:text-red-400' => $taxYear['effect'] < 0])>≈ {{ number_format(abs($taxYear['effect']), 0, ',', '.') }} €</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $taxYear['effect'] >= 0 ? __('less income tax (estimate)') : __('more income tax (estimate)') }}</p>
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ trans_choice(':count tax-relevant booking|:count tax-relevant bookings', $taxYear['bookings']->count()) }} · {{ __('deductible :amount', ['amount' => number_format($taxYear['deductible'], 0, ',', '.').' €']) }}</p>
                        @endif
                    </section>
                                @break
                            @case('costs')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Fixed costs per month')" />
                        @if ($monthlyCosts['collections'] === [])
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Add contracts with a monthly cost to see your fixed costs here.') }}</p>
                        @else
                            <p class="mt-2 text-3xl font-semibold text-gray-900 dark:text-gray-100">{{ \App\Support\PropertyDisplay::number($monthlyCosts['total'], true) }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('≈ :amount per year', ['amount' => \App\Support\PropertyDisplay::number($monthlyCosts['total'] * 12, true)]) }}</p>
                            <ul class="mt-3 space-y-1 text-sm">
                                @foreach ($monthlyCosts['collections'] as $row)
                                    <li wire:key="dashboard-costs-{{ $row['collection']->id }}" class="flex items-center justify-between gap-2">
                                        <a href="{{ route('collections.show', $row['collection']) }}" wire:navigate class="truncate text-gray-700 hover:underline dark:text-gray-300">{{ $row['collection']->displayIcon() }} {{ $row['collection']->name }} <span class="text-gray-500 dark:text-gray-400">({{ $row['count'] }})</span></a>
                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ \App\Support\PropertyDisplay::number($row['sum'], true) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                                @break
                            @case('life')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Life & provisions: next dates')" :href="route('emergency.index')" />
                        @if ($lifeDates === [])
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No dates in the next 60 days – documents, vehicles and maintenance are all fine.') }}</p>
                        @else
                            <ul class="mt-3 space-y-1.5 text-sm">
                                @foreach ($lifeDates as $event)
                                    <li class="flex items-center justify-between gap-2">
                                        <a href="{{ $event['url'] }}" wire:navigate class="truncate text-gray-700 hover:underline dark:text-gray-300">{{ $event['title'] }}</a>
                                        <span class="shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($event['date'])->format('d.m.') }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                                @break
                            @case('freedom')
                    <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5">
                        <x-dashboard-card-header :title="__('Financial freedom')" :href="route('cashflow.index')" />
                        @if ($freedom && $freedom['has_data'])
                            @php($freedomPercent = (int) round(min(1, $freedom['freedom']) * 100))
                            <p class="mt-2 text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $freedomPercent }} %</p>
                            <div class="mt-2 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><div class="h-full rounded-full bg-emerald-600 dark:bg-emerald-500" style="width: {{ $freedomPercent }}%"></div></div>
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('Monthly cashflow') }}: <span @class(['font-medium tabular-nums', 'text-emerald-700 dark:text-emerald-400' => $freedom['cashflow'] >= 0, 'text-rose-700 dark:text-rose-400' => $freedom['cashflow'] < 0])>{{ number_format($freedom['cashflow'], 0, ',', '.') }} €</span></p>
                        @else
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Import bank transactions in Finances, add your portfolio or properties – the analysis builds itself from them.') }}</p>
                        @endif
                    </section>
                                @break
                        @endswitch
                        @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>
