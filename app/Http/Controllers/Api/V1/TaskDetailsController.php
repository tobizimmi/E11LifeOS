<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ChecklistTemplate;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Support\ChecklistTemplates;
use App\Support\Links;
use App\Support\QuickCapture;
use App\Support\Security\ApiTaskLens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Everything a task has besides title, date and priority: notes, time, repeat, assignee, category,
 * tags, subtasks (checklist), rotation and linked pages. Mirrors the task panel of the web app.
 */
class TaskDetailsController extends ApiController
{
    private const MAX_SUBTASKS = 100;

    /**
     * Categories and members for filters and pickers.
     */
    public function options(): JsonResponse
    {
        $household = $this->household();
        $collection = Collection::tasksFor($household->id)->load('properties');
        $members = QuickCapture::members($household->id);

        return $this->ok([
            'category' => array_map(fn (array $option) => ['id' => $option['id'], 'name' => $option['name']], $collection->systemProperty('category')->selectOptions()),
            'members' => array_map(fn (int $id, string $name) => ['id' => $id, 'name' => $name], array_keys($members), array_values($members)),
            'me' => $this->user()->id,
            'has_work' => Space::query()->visibleTo($this->user(), $household->id)->where('context', Space::CONTEXT_WORK)->exists(),
        ]);
    }

    /**
     * Checklist templates (built in and the household's own).
     */
    public function templates(): JsonResponse
    {
        $household = $this->household();
        $list = [];

        foreach ($this->allTemplates($household->id) as $key => $template) {
            $list[] = ['key' => $key, 'name' => $template['name'], 'icon' => $template['icon'], 'anchor' => $template['anchor'], 'default_offset' => $template['default_offset'], 'own' => $template['own'], 'tasks' => count($template['tasks']), 'preview' => array_map(fn (array $task) => $task['title'], array_slice($template['tasks'], 0, 6))];
        }

        return $this->ok($list);
    }

    /**
     * Creates the tasks of a template around a date.
     */
    public function applyTemplate(Request $request, string $template): JsonResponse
    {
        $household = $this->household();
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $found = $this->allTemplates($household->id)[$template] ?? abort(404);
        $count = ChecklistTemplates::apply($this->user(), $household->id, $found, Carbon::parse($data['date']));

        return $this->ok(['created' => $count], 201);
    }

    public function destroyTemplate(int $template): JsonResponse
    {
        $household = $this->household();
        ChecklistTemplate::query()->visibleTo($this->user(), $household->id)->findOrFail($template)->delete();

        return $this->ok();
    }

    public function saveAsTemplate(Request $request, int $task): JsonResponse
    {
        $item = $this->find($task);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120']]);
        abort_if($item->subtasks() === [], 422, __('Add subtasks first.'));
        ChecklistTemplates::saveFromTask($item, $this->user(), $data['name'] ?? null);

        return $this->ok(null, 201);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $property = $this->categoryProperty();
        $colors = ['green', 'blue', 'purple', 'orange', 'red', 'pink', 'gray'];
        $options = $property->selectOptions();
        $property->update(['options' => [...$options, ['id' => Str::lower(Str::random(8)), 'name' => trim($data['name']), 'color' => $colors[count($options) % count($colors)]]]]);

        return $this->options();
    }

    public function updateCategory(Request $request, string $category): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $property = $this->categoryProperty();
        $property->update(['options' => array_map(fn (array $option) => $option['id'] === $category ? [...$option, 'name' => trim($data['name'])] : $option, $property->selectOptions())]);

        return $this->options();
    }

    /**
     * Manual order: the tasks get the positions 1..n in the order of the given ids.
     */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $household = $this->household();
        $position = 0;

        foreach (array_values(array_unique(array_map('intval', $data['ids']))) as $id) {
            $task = Item::query()->forHousehold($household->id)->visibleTo($this->user())
                ->where('collection_id', Collection::tasksFor($household->id)->id)->find($id);

            if ($task !== null && (ApiTaskLens::unlocked() || ! ApiTaskLens::isWork($task))) {
                $task->forceFill(['position' => ++$position])->saveQuietly();
            }
        }

        return $this->ok();
    }

    public function destroyCategory(string $category): JsonResponse
    {
        $property = $this->categoryProperty();
        $property->update(['options' => array_values(array_filter($property->selectOptions(), fn (array $option) => $option['id'] !== $category))]);

        return $this->options();
    }

    private function categoryProperty(): CollectionProperty
    {
        return Collection::tasksFor($this->household()->id)->load('properties')->systemProperty('category') ?? abort(422);
    }

    /**
     * @return array<string, array{name: string, icon: string, anchor: string, default_offset: int, tasks: list<array{title: string, offset: int, subtasks: list<string>}>, own: bool}>
     */
    private function allTemplates(int $householdId): array
    {
        $own = [];

        foreach (ChecklistTemplate::query()->visibleTo($this->user(), $householdId)->orderBy('name')->get() as $template) {
            $own['own-'.$template->id] = ['name' => $template->name, 'icon' => $template->icon ?: '📋', 'anchor' => __('Due'), 'default_offset' => 0, 'tasks' => $template->taskPlan(), 'own' => true];
        }

        return array_map(fn (array $template) => $template + ['own' => false], ChecklistTemplates::builtIn()) + $own;
    }

    public function show(int $task): JsonResponse
    {
        return $this->ok($this->detail($this->find($task)));
    }

    public function update(Request $request, int $task): JsonResponse
    {
        $item = $this->find($task);
        $collection = Collection::tasksFor($item->household_id)->load('properties');
        $members = array_keys(QuickCapture::members($item->household_id));

        $data = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'time' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'estimate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10080'],
            'start_time' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_time' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'repeat' => ['sometimes', 'nullable', 'string', 'max:20'],
            'assignee' => ['sometimes', 'nullable', 'integer'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'tags' => ['sometimes', 'array', 'max:30'],
            'tags.*' => ['string', 'max:40'],
        ]);

        if (array_key_exists('notes', $data)) {
            $content = $item->content ?? [];
            $content['body'] = (string) ($data['notes'] ?? '');
            $item->content = $content;
        }

        if (array_key_exists('time', $data)) {
            $item->due_time = $data['time'];
            $due = $collection->systemProperty('due');

            if ($data['time'] !== null && $due !== null && ! $item->dueDate()) {
                $item->setPropertyValue($due, now()->format('H:i') < $data['time'] ? today()->toDateString() : today()->addDay()->toDateString());
            }
        }

        $this->plan($item, $data, $collection->systemProperty('due'));

        foreach (['repeat' => 'repeat', 'category' => 'category'] as $field => $key) {
            $property = $collection->systemProperty($key);

            if (array_key_exists($field, $data) && $property !== null) {
                $value = $data[$field] === '' ? null : $data[$field];
                $item->setPropertyValue($property, $property->normalizeValue($value, $members));
            }
        }

        $assignee = $collection->systemProperty('assignee');

        if (array_key_exists('assignee', $data) && $assignee !== null) {
            abort_if($data['assignee'] !== null && ! in_array((int) $data['assignee'], $members, true), 422);
            $item->setPropertyValue($assignee, $data['assignee'] !== null ? (int) $data['assignee'] : null);
        }

        $item->save();

        if (array_key_exists('tags', $data)) {
            $item->syncTagNames($data['tags']);
        }

        return $this->ok($this->detail($item->refresh()));
    }

    /**
     * A task is either roughly estimated or exactly planned: one clears the other. An exact time
     * needs a date, which is today unless one is set.
     *
     * @param  array<string, mixed>  $data
     */
    private function plan(Item $item, array $data, ?CollectionProperty $due): void
    {
        if (array_key_exists('estimate', $data)) {
            $item->estimate_minutes = $data['estimate'] ?: null;

            if ($item->estimate_minutes !== null) {
                $item->start_time = null;
                $item->end_time = null;
            }
        }

        if (! array_key_exists('start_time', $data)) {
            return;
        }

        $start = $data['start_time'];
        $end = $data['end_time'] ?? null;
        $item->start_time = $start;
        $item->end_time = $start !== null && $end !== null && $end > $start ? $end : null;

        if ($start !== null) {
            $item->estimate_minutes = null;

            if ($due !== null && ! $item->dueDate()) {
                $item->setPropertyValue($due, today()->toDateString());
            }
        }
    }

    public function addSubtask(Request $request, int $task): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:255']]);
        $item = $this->find($task);
        $subtasks = $item->subtasks();
        abort_if(count($subtasks) >= self::MAX_SUBTASKS, 422, __('Too many entries.'));

        $subtasks[] = Item::makeSubtask($data['text']);
        $item->setSubtasks($subtasks);
        $item->save();

        return $this->ok($this->detail($item), 201);
    }

    public function toggleSubtask(int $task, string $subtask): JsonResponse
    {
        $item = $this->find($task);
        $item->setSubtasks($item->subtasksWithToggled($subtask));
        $item->save();

        return $this->ok($this->detail($item));
    }

    /**
     * Moves a quantity subtask's packed count by the given delta (clamped to 0..qty).
     */
    public function adjustSubtask(Request $request, int $task, string $subtask): JsonResponse
    {
        $data = $request->validate(['delta' => ['required', 'integer', 'min:-1', 'max:1']]);
        $item = $this->find($task);
        $item->setSubtasks($item->subtasksWithAdjusted($subtask, (int) $data['delta']));
        $item->save();

        return $this->ok($this->detail($item));
    }

    public function destroySubtask(int $task, string $subtask): JsonResponse
    {
        $item = $this->find($task);
        $item->setSubtasks(array_filter($item->subtasks(), fn (array $entry) => $entry['id'] !== $subtask));
        $item->save();

        return $this->ok($this->detail($item));
    }

    public function toggleRotation(int $task, int $member): JsonResponse
    {
        $item = $this->find($task);
        abort_unless(array_key_exists($member, QuickCapture::members($item->household_id)), 404);

        $rotation = $item->rotation();
        $item->setRotation(in_array($member, $rotation, true) ? array_values(array_diff($rotation, [$member])) : [...$rotation, $member]);
        $assignee = Collection::tasksFor($item->household_id)->load('properties')->systemProperty('assignee');

        if ($assignee !== null && count($item->rotation()) > 1 && ! in_array((int) $item->propertyValue($assignee), $item->rotation(), true)) {
            $item->setPropertyValue($assignee, $item->rotation()[0]);
        }

        $item->save();

        return $this->ok($this->detail($item));
    }

    /**
     * Pages linked to the task (manual links).
     */
    public function linkPage(Request $request, int $task): JsonResponse
    {
        $data = $request->validate(['page' => ['required', 'integer']]);
        $item = $this->find($task);
        $page = Item::query()->forHousehold($item->household_id)->visibleTo($this->user())->where('type', Item::TYPE_NOTE)->find($data['page']) ?? abort(404);
        Links::addManual(Links::ITEM, $item->id, Links::ITEM, $page->id, $item->household_id, $this->user()->id);

        return $this->ok($this->detail($item), 201);
    }

    public function unlinkPage(int $task, int $page): JsonResponse
    {
        $item = $this->find($task);
        Links::removeManual(Links::ITEM, $item->id, Links::ITEM, $page);

        return $this->ok($this->detail($item));
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    private function find(int $id): Item
    {
        $household = $this->household();

        $task = Item::query()->forHousehold($household->id)->visibleTo($this->user())
            ->where('collection_id', Collection::tasksFor($household->id)->id)->find($id) ?? abort(404);
        ApiTaskLens::guard($task);

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Item $task): array
    {
        $collection = Collection::tasksFor($task->household_id)->load('properties');
        $members = QuickCapture::members($task->household_id);
        $value = fn (string $key) => ($property = $collection->systemProperty($key)) ? $task->propertyValue($property) : null;
        $options = fn (string $key) => array_map(fn (array $option) => ['id' => $option['id'], 'name' => $option['name']], $collection->systemProperty($key)->selectOptions());
        $assignee = $value('assignee');
        $overview = Links::overview(Links::ITEM, $task->id, $this->user(), $task->household_id);

        return [
            'id' => $task->id,
            'title' => $task->title,
            'done' => (bool) $task->done,
            'due' => $task->dueDate(),
            'time' => $task->due_time,
            'estimate' => $task->estimate_minutes,
            'start_time' => $task->start_time,
            'end_time' => $task->end_time,
            'needs_info' => $task->needsSchedulingInfo(),
            'priority' => $value('priority') !== null ? (string) $value('priority') : null,
            'repeat' => $value('repeat') !== null ? (string) $value('repeat') : null,
            'category' => $value('category') !== null ? (string) $value('category') : null,
            'assignee' => $assignee !== null ? ['id' => (int) $assignee, 'name' => $members[(int) $assignee] ?? null] : null,
            'space' => $task->space_id,
            'notes' => $task->body(),
            'tags' => $task->tags()->pluck('name')->all(),
            'subtasks' => array_map(fn (array $entry) => array_filter([
                'id' => (string) $entry['id'],
                'text' => (string) $entry['text'],
                'done' => $entry['done'],
                'qty' => $entry['qty'] ?? null,
                'packed' => $entry['packed'] ?? null,
            ], fn ($value) => $value !== null), $task->subtasks()),
            'rotation' => $task->rotation(),
            'pages' => collect($overview['linked'])->filter(fn (array $node) => ($node['page'] ?? false) === true)->map(fn (array $node) => ['id' => $node['id'] ?? null, 'title' => $node['title'] ?? '', 'removable' => (bool) ($node['removable'] ?? false)])->values()->all(),
            'options' => [
                'repeat' => $options('repeat'),
                'category' => $options('category'),
                'spaces' => Space::query()->visibleTo($this->user(), $task->household_id)->get()->map(fn (Space $space) => ['id' => $space->id, 'name' => $space->name, 'icon' => $space->icon])->all(),
                'members' => array_map(fn (int $id, string $name) => ['id' => $id, 'name' => $name], array_keys($members), array_values($members)),
            ],
        ];
    }
}
