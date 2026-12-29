<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ChecklistTemplate;
use App\Models\Household;
use App\Models\Item;
use App\Support\Life\TripPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Own checklist templates for the app: simple lists to tick off, or packing lists with a quantity
 * per 7 days. The same template works for tasks, pages and trips.
 */
class ChecklistTemplateController extends ApiController
{
    private const MAX_ITEMS = 100;

    public function index(): JsonResponse
    {
        return $this->ok([
            'templates' => ChecklistTemplate::query()->visibleTo($this->user(), $this->household()->id)->orderBy('name')->get()
                ->map(fn (ChecklistTemplate $template) => $this->templateData($template))->all(),
            'categories' => collect(TripPlanner::categories())->map(fn (array $category, string $key) => ['key' => $key] + $category)->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $template = ChecklistTemplate::create($this->attributes($request) + ['household_id' => $this->household()->id, 'created_by' => $this->user()->id]);

        return $this->ok($this->templateData($template), 201);
    }

    public function update(Request $request, int $template): JsonResponse
    {
        $model = $this->find($template);
        $model->update($this->attributes($request, $model));

        return $this->ok($this->templateData($model));
    }

    public function destroy(int $template): JsonResponse
    {
        return $this->deleted($this->find($template), ['id' => $template]);
    }

    private function find(int $id): ChecklistTemplate
    {
        return ChecklistTemplate::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request, ?ChecklistTemplate $existing = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:8'],
            'private' => ['sometimes', 'boolean'],
            'quantities' => ['required', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.label' => ['required', 'string', 'max:150'],
            'items.*.category' => ['nullable', Rule::in(array_keys(TripPlanner::categories()))],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'items.*.scale' => ['nullable', 'boolean'],
        ], attributes: ['name' => __('Name'), 'items.*.label' => __('Item')]);

        $quantities = (bool) $data['quantities'];
        $name = trim($data['name']);
        // Only the member who made a template can turn a shared one into a private one.
        $mayHide = $existing === null || $existing->created_by === $this->user()->id;
        $visibility = $mayHide
            ? (($data['private'] ?? $existing?->isPrivate() ?? false) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED)
            : $existing->visibility;

        return [
            'name' => $name,
            'icon' => trim((string) ($data['icon'] ?? '')) ?: ($quantities ? '🧳' : '📋'),
            'visibility' => $visibility,
            'tasks' => [['title' => $name, 'offset' => (int) ($existing->tasks[0]['offset'] ?? -1), 'subtasks' => array_values(array_map(fn (array $item) => trim($item['label']), $data['items']))]],
            'packing' => $quantities
                ? array_values(array_map(fn (array $item) => [trim($item['label']), $item['category'] ?? 'other', (int) ($item['quantity'] ?? 1), (bool) ($item['scale'] ?? false)], $data['items']))
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function templateData(ChecklistTemplate $template): array
    {
        $quantities = (bool) $template->packing;
        $items = $quantities
            ? array_map(fn (array $item) => ['label' => $item[0], 'category' => $item[1], 'quantity' => $item[2], 'scale' => $item[3]], $template->packingPlan())
            : array_map(fn (string $label) => ['label' => $label, 'category' => 'other', 'quantity' => 1, 'scale' => false], array_merge([], ...array_column($template->taskPlan(), 'subtasks')));

        return [
            'id' => $template->id,
            'key' => 'own-'.$template->id,
            'name' => $template->name,
            'icon' => $template->icon ?: ($quantities ? '🧳' : '📋'),
            'private' => $template->isPrivate(),
            'mine' => $template->created_by === $this->user()->id,
            'quantities' => $quantities,
            'items' => $items,
        ];
    }
}
