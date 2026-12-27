<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\QuickCapture;
use App\Support\TaskContext;
use App\Support\Today\DayLoad;
use App\Support\Today\Replan;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * On every page: gives overdue tasks a new day with a suggestion for the week, asks what to do with a
 * task that keeps being postponed, and takes a move back. Opened with the browser event open-replan.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    public bool $open = false;

    /** Only this task (what now?), otherwise everything that needs a new day. */
    #[Locked]
    public ?int $only = null;

    /** @var array<int, string> task id => new day ("" = no date) */
    public array $days = [];

    /** @var list<array{id: int, due: ?string, time: ?string, postponed: int}> */
    #[Locked]
    public array $undo = [];

    protected function requiresHousehold(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        return [];
    }

    #[On('open-replan')]
    public function show(?int $task = null): void
    {
        if ($this->householdId === null) {
            return;
        }

        $this->only = $task && $this->find($task) ? $task : null;
        $this->days = $this->only === null ? $this->suggestions() : [];
        $this->open = true;
    }

    public function close(): void
    {
        $this->reset('open', 'only', 'days');
    }

    /**
     * Moves everything to the chosen days.
     */
    public function apply(): void
    {
        $undo = [];

        foreach ($this->days as $id => $date) {
            $task = $this->find((int) $id);
            $date = (string) $date;

            if ($task && ! $task->done && ($date === '' || Replan::isDay($date)) && $date !== (string) $task->dueDate()) {
                $undo[] = Replan::move($task, $date === '' ? null : $date);
            }
        }

        $this->undo = $undo;
        $this->close();
        $this->dispatch('task-updated');
        $this->dispatch('toast', message: trans_choice(':count task has a new day.|:count tasks have a new day.', count($undo)), action: ['label' => __('Undo'), 'event' => 'replan-undo']);
    }

    #[On('replan-undo')]
    public function undoPlan(): void
    {
        foreach ($this->undo as $entry) {
            if ($task = $this->find($entry['id'])) {
                Replan::back($task, $entry);
            }
        }

        $this->undo = [];
        $this->dispatch('task-updated');
    }

    /**
     * @param  list<array<string, mixed>>  $undos
     */
    #[On('task-moves-undo')]
    public function undoMoves(array $undos): void
    {
        foreach (array_slice($undos, 0, 20) as $undo) {
            $this->undoMove($undo);
        }
    }

    /**
     * Takes back a single move made elsewhere (overview, task list).
     *
     * @param  array<string, mixed>  $undo
     */
    #[On('task-move-undo')]
    public function undoMove(array $undo): void
    {
        $task = $this->find((int) ($undo['id'] ?? 0));
        $due = $undo['due'] ?? null;
        $time = $undo['time'] ?? null;

        if ($task && ($due === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $due)) && ($time === null || preg_match('/^\d{2}:\d{2}$/', (string) $time))) {
            Replan::back($task, ['id' => $task->id, 'due' => $due, 'time' => $time, 'postponed' => max(0, min(999, (int) ($undo['postponed'] ?? 0)))]);
            $this->dispatch('task-updated');
        }
    }

    public function done(int $id): void
    {
        $this->find($id)?->update(['done' => true]);
        $this->drop($id);
        $this->dispatch('celebrate');
    }

    public function remove(int $id): void
    {
        $this->deleteWithUndo($this->find($id));
        $this->drop($id);
    }

    /**
     * No date any more: it stays in the list without pushing.
     */
    public function someday(int $id): void
    {
        if ($task = $this->find($id)) {
            Replan::move($task, null);
        }

        $this->drop($id);
    }

    public function handOver(int $id, int $userId): void
    {
        $task = $this->find($id);
        $property = $task?->collection?->systemProperty('assignee');

        if ($task && $property && ! $task->isPrivate() && isset(QuickCapture::members((int) $this->householdId)[$userId])) {
            $task->setPropertyValue($property, $userId);
            $task->setPostponed(0);
            $task->save();
            $this->drop($id);
        }
    }

    public function setMinutes(string $kind, string $minutes): void
    {
        DayLoad::save($this->currentUser(), $kind, (int) $minutes);
        $this->days = $this->suggestions();
    }

    private function drop(int $id): void
    {
        unset($this->days[$id]);
        $this->dispatch('task-updated');

        if ($this->only === $id || $this->days === []) {
            $this->close();
        }
    }

    private function find(int $id): ?Item
    {
        return $this->householdId === null ? null : Item::query()->forHousehold((int) $this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->currentUser())->with('collection.properties')->find($id);
    }

    /**
     * @return array<int, string>
     */
    private function suggestions(): array
    {
        return Replan::suggest($this->currentUser(), (int) $this->householdId, TaskContext::active())->mapWithKeys(fn (array $row): array => [$row['task']->id => $row['date']])->all();
    }

    public function with(): array
    {
        if (! $this->open) {
            return ['tasks' => collect(), 'members' => [], 'choices' => [], 'minutes' => []];
        }

        $ids = $this->only !== null ? [$this->only] : array_keys($this->days);
        $choices = [];

        for ($offset = 0; $offset < Replan::DAYS; $offset++) {
            $day = today()->addDays($offset);
            $choices[$day->toDateString()] = $offset === 0 ? __('Today') : ($offset === 1 ? __('Tomorrow') : $day->isoFormat('dddd, D.M.'));
        }

        return [
            'tasks' => collect($ids)->map(fn (int $id): ?Item => $this->find($id))->filter()->values(),
            'members' => array_diff_key(QuickCapture::members((int) $this->householdId), [$this->currentUser()->id => true]),
            'choices' => $choices,
            'minutes' => DayLoad::minutes($this->currentUser()),
        ];
    }
}; ?>

<div>
    @if ($open)
        @php($select = 'rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200')
        @php($link = 'inline-flex min-h-9 items-center text-indigo-600 underline dark:text-indigo-300')
        <x-sheet close="close" :label="$only !== null ? __('What now?') : __('Plan anew')" size="lg" wire:key="replan">
            <x-slot:header><strong class="text-base text-gray-900 dark:text-gray-100">{{ $only !== null ? __('What now?') : __('Plan anew') }}</strong></x-slot:header>
            <div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
                @if ($only === null)
                    <p>{{ $tasks->isEmpty() ? __('Nothing needs a new day.') : __('A suggestion for the week, at most three per day. Change what does not fit.') }}</p>
                @endif
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($tasks as $task)
                        @php($postponed = $task->postponed())
                        <li class="space-y-2 py-3" wire:key="replan-{{ $task->id }}">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span class="min-w-0 flex-1 basis-44"><span class="block break-words font-medium text-gray-900 dark:text-gray-100">{{ $task->title }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$task->dueDate() ? __('was due on :date', ['date' => \Illuminate\Support\Carbon::parse($task->dueDate())->isoFormat('D. MMM')]) : null, $task->estimateLabel()])) }}</span></span>
                                @if ($only === null)
                                    <select wire:model="days.{{ $task->id }}" class="{{ $select }}" aria-label="{{ __('New day for :title', ['title' => $task->title]) }}">
                                        @foreach ($choices as $date => $label)<option value="{{ $date }}">{{ $label }}</option>@endforeach
                                        <option value="">{{ __('No date') }}</option>
                                    </select>
                                @endif
                            </div>
                            @if ($only !== null || $postponed >= Replan::ASK_AT)
                                <div class="rounded-xl bg-amber-50 px-3 py-2 text-amber-950 dark:bg-amber-900/30 dark:text-amber-100">
                                    <p>{{ trans_choice('Postponed :count time so far. What would help?|Postponed :count times so far. What would help?', $postponed) }}</p>
                                    <div class="mt-1 flex flex-wrap items-center gap-x-4">
                                        <button type="button" wire:click="close" x-on:click="$dispatch('open-task', { id: {{ $task->id }} })" class="min-h-9 font-medium underline">{{ __('Make it smaller') }}</button>
                                        @if ($members !== [] && ! $task->isPrivate())
                                            <select x-on:change="if ($event.target.value) $wire.handOver({{ $task->id }}, Number($event.target.value))" class="{{ $select }} py-1" aria-label="{{ __('Hand over') }}"><option value="">{{ __('Hand over to …') }}</option>@foreach ($members as $memberId => $name)<option value="{{ $memberId }}">{{ $name }}</option>@endforeach</select>
                                        @endif
                                        <button type="button" wire:click="someday({{ $task->id }})" class="min-h-9 underline">{{ __('Someday') }}</button>
                                        <button type="button" wire:click="remove({{ $task->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question($task, __('Delete this task?'))) wire:confirm="{{ $undoQuestion }}" @endif class="min-h-9 underline">{{ __('Drop it') }}</button>
                                    </div>
                                </div>
                            @endif
                            <button type="button" wire:click="done({{ $task->id }})" class="{{ $link }}">{{ __('Already done') }}</button>
                        </li>
                    @endforeach
                </ul>
                @if ($only === null)
                    <details class="text-sm">
                        <summary class="min-h-9 cursor-pointer text-gray-600 dark:text-gray-300">{{ __('Time for tasks per day') }}</summary>
                        <div class="mt-2 flex flex-wrap gap-4">
                            @foreach (['weekday' => __('Monday to Friday'), 'weekend' => __('Weekend')] as $kind => $label)
                                <label class="flex items-center gap-2">{{ $label }} <select wire:change="setMinutes('{{ $kind }}', $event.target.value)" class="{{ $select }}">@foreach (DayLoad::CHOICES as $choice)<option value="{{ $choice }}" @selected($minutes[$kind] === $choice)>{{ DayLoad::label($choice) }}</option>@endforeach</select></label>
                            @endforeach
                        </div>
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Appointments from 5 pm and at the weekend take an hour each. A task without a duration counts as half an hour.') }}</p>
                    </details>
                @endif
            </div>
            <x-slot:footer>
                @if ($only === null && $tasks->isNotEmpty())
                    <x-primary-button type="button" wire:click="apply" wire:loading.attr="disabled" class="min-h-11">{{ __('Use this plan') }}</x-primary-button>
                @endif
                <x-secondary-button type="button" wire:click="close" class="min-h-11">{{ __('Close') }}</x-secondary-button>
            </x-slot:footer>
        </x-sheet>
    @endif
</div>
