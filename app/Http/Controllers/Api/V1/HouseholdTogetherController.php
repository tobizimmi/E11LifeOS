<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\HouseholdArea;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\MealPlan;
use App\Support\Addons;
use App\Support\Life\HouseholdAreas;
use App\Support\Life\HouseholdLoad;
use App\Support\Life\WeekSync;
use App\Support\Today\TaskHandover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sharing the household for the app: who looks after what, and the weekly talk (dates, dinners,
 * tasks and how evenly it is split).
 */
class HouseholdTogetherController extends ApiController
{
    public function areas(): JsonResponse
    {
        return $this->ok($this->areaData($this->household()));
    }

    /**
     * A new area: one of the ready-made ones (`template`) or an own one (`name`).
     */
    public function storeArea(Request $request): JsonResponse
    {
        $household = $this->household();
        $key = $request->validate(['template' => ['sometimes', 'string', 'max:40']])['template'] ?? null;

        if ($key !== null) {
            $template = HouseholdAreas::templates()[$key] ?? abort(404);
            HouseholdArea::firstOrCreate(['household_id' => $household->id, 'name' => $template['name']], $template);
        } else {
            HouseholdArea::create(['household_id' => $household->id] + $this->areaValues($request, $household));
        }

        return $this->ok($this->areaData($household), 201);
    }

    public function updateArea(Request $request, int $area): JsonResponse
    {
        $household = $this->household();
        $this->area($household, $area)->update($this->areaValues($request, $household, new: false));

        return $this->ok($this->areaData($household));
    }

    public function destroyArea(int $area): JsonResponse
    {
        $household = $this->household();
        $this->area($household, $area)->delete();

        return $this->ok($this->areaData($household));
    }

    /**
     * Everything for the weekly talk at once, so the app can go through it step by step.
     */
    public function week(): JsonResponse
    {
        $household = $this->household();
        $meals = $this->user()->canUseAddon(Addons::RECIPES);
        $dates = WeekSync::dates($this->user(), $household->id);

        return $this->ok([
            'dates' => array_map(fn (string $date, array $events): array => [
                'date' => $date,
                'events' => array_map(fn (array $event): array => ['time' => $event['time'], 'title' => $event['title']], $events),
            ], array_keys($dates), $dates),
            'dinners' => $meals ? $this->dinners($household) : null,
            'tasks' => array_map(fn (array $row): array => ['id' => $row['task']->id, 'title' => $row['task']->title, 'due' => $row['due'] ?: null, 'user_id' => $row['person']], WeekSync::tasks($household->id)),
            'members' => $this->members($household),
            'load' => HouseholdLoad::for($household, WeekSync::DAYS)['members'],
        ]);
    }

    /**
     * Gives a shared task to somebody (`user_id`, null = nobody) or ticks it off (`done`).
     */
    public function weekTask(Request $request, int $task): JsonResponse
    {
        $household = $this->household();
        $data = $request->validate(['done' => ['sometimes', 'boolean'], 'user_id' => ['sometimes', 'nullable', 'integer']]);
        $item = Item::query()->where('household_id', $household->id)->ofType(Item::TYPE_TODO)->where('visibility', Item::VISIBILITY_SHARED)->with('collection.properties')->findOrFail($task);

        if (array_key_exists('done', $data)) {
            $item->update(['done' => (bool) $data['done']]);
        }

        if (array_key_exists('user_id', $data) && ($property = TaskHandover::assigneeProperty($item))) {
            $this->isMember($household, $data['user_id']);
            $item->setPropertyValue($property, $data['user_id']);
            $item->save();
        }

        return $this->ok();
    }

    public function finishWeek(): JsonResponse
    {
        WeekSync::finish($this->household());

        return $this->ok();
    }

    /**
     * @return list<array{date: string, titles: list<string>}>
     */
    private function dinners(Household $household): array
    {
        $until = today()->addDays(WeekSync::DAYS - 1);
        $entries = MealPlan::query()->visibleTo($this->user(), $household->id)->where('meal_type', 'dinner')
            ->whereDate('date', '>=', today())->whereDate('date', '<=', $until)->with('recipe')->orderBy('id')->get();
        $planned = MealPlan::withVisibleRecipes($entries, $this->user(), $household->id)->groupBy(fn (MealPlan $entry): string => $entry->date->toDateString());

        return array_map(function (int $offset) use ($planned): array {
            $date = today()->addDays($offset)->toDateString();

            return ['date' => $date, 'titles' => array_values($planned->get($date, collect())->map(fn (MealPlan $entry): string => $entry->recipe->title ?? (string) $entry->title)->all())];
        }, range(0, WeekSync::DAYS - 1));
    }

    /**
     * @return array<string, mixed>
     */
    private function areaValues(Request $request, Household $household, bool $new = true): array
    {
        $data = $request->validate([
            'name' => [$new ? 'required' : 'sometimes', 'string', 'max:60'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:8'],
            'words' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $this->isMember($household, $data['user_id'] ?? null);
        $values = array_intersect_key($data, ['user_id' => true]);

        if (isset($data['name'])) {
            $values['name'] = trim($data['name']);
        }

        if ($new || array_key_exists('icon', $data)) {
            $values['icon'] = trim((string) ($data['icon'] ?? '')) ?: '🏷️';
        }

        if ($new || array_key_exists('words', $data)) {
            // Without words of its own an area is found by its name.
            $values['words'] = HouseholdAreas::words((string) ($data['words'] ?? '')) ?: HouseholdAreas::words($data['name'] ?? '');
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function areaData(Household $household): array
    {
        $areas = HouseholdArea::where('household_id', $household->id)->orderBy('name')->get();
        $open = array_filter(HouseholdAreas::templates(), fn (array $template): bool => ! $areas->contains('name', $template['name']));

        return [
            'areas' => $areas->map(fn (HouseholdArea $area): array => ['id' => $area->id, 'name' => $area->name, 'icon' => $area->icon, 'words' => $area->words ?? [], 'user_id' => $area->user_id])->all(),
            'members' => $this->members($household),
            'templates' => array_map(fn (string $key, array $template): array => ['key' => $key, 'name' => $template['name'], 'icon' => $template['icon']], array_keys($open), $open),
        ];
    }

    /**
     * @return list<array{id: int, name: string, me: bool}>
     */
    private function members(Household $household): array
    {
        return array_values(HouseholdMember::where('household_id', $household->id)->with('user:id,name')->get()->filter(fn (HouseholdMember $member): bool => $member->user !== null)
            ->map(fn (HouseholdMember $member): array => ['id' => $member->user_id, 'name' => $member->user->name, 'me' => $member->user_id === $this->user()->id])->all());
    }

    private function isMember(Household $household, ?int $userId): void
    {
        abort_if($userId !== null && ! HouseholdMember::where('household_id', $household->id)->where('user_id', $userId)->exists(), 422);
    }

    private function area(Household $household, int $id): HouseholdArea
    {
        return HouseholdArea::where('household_id', $household->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
