<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An own checklist of the household or a member: tasks with sub-items and a day offset each, and
 * optionally packing items with their category. The same template creates tasks, a checklist
 * page or a trip packing list.
 *
 * @property int $id
 * @property int $household_id
 * @property ?int $created_by
 * @property string $name
 * @property ?string $icon
 * @property string $visibility
 * @property array<int, array<string, mixed>> $tasks title, offset and subtasks each
 * @property ?array<int, mixed> $packing [label, category] each
 */
#[Fillable(['household_id', 'created_by', 'name', 'icon', 'visibility', 'tasks', 'packing'])]
class ChecklistTemplate extends Model
{
    protected function casts(): array
    {
        return [
            'tasks' => 'array',
            'packing' => 'array',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * Shared templates of the household and the member's private ones.
     *
     * @param  Builder<ChecklistTemplate>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere('created_by', $user->id));
    }

    public function isPrivate(): bool
    {
        return $this->visibility === Item::VISIBILITY_PRIVATE;
    }

    /**
     * Every item of the template with its category: the packing items or else all sub-items.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function items(): array
    {
        if ($this->packing) {
            return array_values(array_map(fn (array $item) => [(string) $item[0], (string) $item[1]], array_filter($this->packing, fn ($item) => is_array($item) && isset($item[0], $item[1]))));
        }

        $items = [];

        foreach ($this->tasks as $task) {
            foreach ((array) ($task['subtasks'] ?? []) as $subtask) {
                $items[] = [(string) $subtask, 'other'];
            }
        }

        return $items;
    }

    /**
     * Packing items with their per-7-days quantity and whether they scale with the trip length.
     * Falls back to a fixed quantity of one for templates saved before quantities existed.
     *
     * @return list<array{0: string, 1: string, 2: int, 3: bool}>
     */
    public function packingPlan(): array
    {
        if (! $this->packing) {
            return array_map(fn (array $item) => [$item[0], $item[1], 1, false], $this->items());
        }

        return array_values(array_map(
            fn (array $item) => [(string) $item[0], (string) $item[1], max(1, (int) ($item[2] ?? 1)), (bool) ($item[3] ?? false)],
            array_filter($this->packing, fn ($item) => is_array($item) && isset($item[0], $item[1])),
        ));
    }

    /**
     * A sub-item label with its quantity shown when more than one is needed ("Shirt × 4").
     */
    public static function labelWithQuantity(string $label, int $quantity): string
    {
        return $quantity > 1 ? $label.' × '.$quantity : $label;
    }

    /**
     * The tasks of the template for creating to-dos or a page. For a packing template the quantity
     * is shown in each sub-item ("Shirt × 4"); tasks have no trip length, so the per-7-days number
     * is used as the count.
     *
     * @return list<array{title: string, offset: int, subtasks: list<string>}>
     */
    public function taskPlan(): array
    {
        if ($this->packing) {
            $title = (string) ($this->tasks[0]['title'] ?? $this->name);
            $offset = (int) ($this->tasks[0]['offset'] ?? 0);
            $subtasks = array_map(fn (array $item) => self::labelWithQuantity($item[0], $item[2]), $this->packingPlan());

            return [['title' => $title, 'offset' => $offset, 'subtasks' => $subtasks]];
        }

        return array_values(array_map(fn (array $task) => [
            'title' => (string) ($task['title'] ?? ''),
            'offset' => (int) ($task['offset'] ?? 0),
            'subtasks' => array_values(array_map('strval', (array) ($task['subtasks'] ?? []))),
        ], $this->tasks));
    }

    /**
     * The template as a Markdown checklist for a page (one heading per task).
     */
    public function toMarkdown(): string
    {
        $blocks = [];
        $tasks = $this->taskPlan();

        foreach ($tasks as $task) {
            $lines = count($tasks) > 1 ? ['## '.$task['title'], ''] : [];

            foreach ($task['subtasks'] as $subtask) {
                $lines[] = '- [ ] '.$subtask;
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }
}
