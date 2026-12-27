<?php

namespace App\Support\Today;

use App\Models\Collection as TaskCollection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\TaskContext;
use Illuminate\Support\Collection;

/**
 * The open tasks a member has to do: assigned to them or to nobody. The basis for the decisions of
 * the day, the load of a day and the new plan for what is overdue.
 */
class OpenTasks
{
    private const PRIORITY = [TaskCollection::TASK_PRIORITY_HIGH => 0, TaskCollection::TASK_PRIORITY_MEDIUM => 1, TaskCollection::TASK_PRIORITY_LOW => 2];

    public readonly ?CollectionProperty $due;

    private readonly ?CollectionProperty $assignee;

    private readonly ?CollectionProperty $priority;

    /** @var Collection<int, Item> */
    public readonly Collection $all;

    /**
     * @param  string  $lens  see {@see TaskContext}
     */
    public function __construct(public readonly User $user, public readonly int $householdId, string $lens)
    {
        $tasks = TaskCollection::tasksFor($householdId)->load('properties');
        $this->due = $tasks->systemProperty('due');
        $this->assignee = $tasks->systemProperty('assignee');
        $this->priority = $tasks->systemProperty('priority');
        $this->all = Item::query()->forHousehold($householdId)->ofType(Item::TYPE_TODO)->visibleTo($user)->where('collection_id', $tasks->id)->where('done', false)
            ->inTaskLens($lens, $householdId)->orderBy('position')->limit(2000)->get()->toBase()
            ->filter(fn (Item $task): bool => ! $this->assignee || in_array((int) $task->propertyValue($this->assignee), [0, $user->id], true))
            ->each(fn (Item $task) => $task->setRelation('collection', $tasks))->values();
        Durations::teach($this->all, $user, $householdId);
    }

    public function dueOn(Item $task): string
    {
        return $this->due ? (string) $task->propertyValue($this->due) : '';
    }

    /**
     * @return Collection<int, Item>
     */
    public function overdue(): Collection
    {
        return $this->important($this->all->filter(fn (Item $task): bool => $this->dueOn($task) !== '' && $this->dueOn($task) < today()->toDateString()));
    }

    /**
     * @return Collection<int, Item>
     */
    public function on(string $date): Collection
    {
        return $this->important($this->all->filter(fn (Item $task): bool => $this->dueOn($task) === $date));
    }

    /**
     * Most important first, then the oldest.
     *
     * @param  Collection<int, Item>  $tasks
     * @return Collection<int, Item>
     */
    private function important(Collection $tasks): Collection
    {
        return $tasks->sortBy(fn (Item $task): array => [$this->rank($task), $this->dueOn($task), $task->position, $task->id])->values();
    }

    public function rank(Item $task): int
    {
        return self::PRIORITY[$this->priority ? (string) $task->propertyValue($this->priority) : ''] ?? 1;
    }
}
