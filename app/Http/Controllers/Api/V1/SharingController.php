<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\ExpenseGroup;
use App\Models\Item;
use App\Models\Place;
use App\Models\Recipe;
use App\Models\ShareGroup;
use App\Models\ShoppingList;
use App\Models\Trip;
use App\Support\Sharing;
use Illuminate\Http\JsonResponse;

/**
 * Mobile API: who sees a trip, page, recipe, list … and sharing it with groups beyond the household.
 */
class SharingController extends ApiController
{
    public function show(string $type, int $id): JsonResponse
    {
        return $this->ok($this->audience($type, $this->content($type, $id)));
    }

    public function store(string $type, int $id, int $group): JsonResponse
    {
        $content = $this->managed($type, $id);
        $target = ShareGroup::query()->ofMember($this->user())->findOrFail($group);
        $content->shares()->firstOrCreate(['share_group_id' => $target->id], ['shared_by' => $this->user()->id]);

        return $this->ok($this->audience($type, $content), 201);
    }

    public function destroy(string $type, int $id, int $group): JsonResponse
    {
        $content = $this->managed($type, $id);
        $target = ShareGroup::query()->ofMember($this->user())->findOrFail($group);
        $content->shares()->where('share_group_id', $target->id)->delete();

        return $this->ok($this->audience($type, $content));
    }

    private function content(string $type, int $id): Trip|ExpenseGroup|Item|Recipe|ShoppingList|Place|Collection
    {
        return Sharing::find($type, $id, $this->user(), $this->householdId()) ?? abort(404);
    }

    private function managed(string $type, int $id): Trip|ExpenseGroup|Item|Recipe|ShoppingList|Place|Collection
    {
        $content = $this->content($type, $id);
        abort_unless($content->canManageSharing($this->user()), 403);

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function audience(string $type, Trip|ExpenseGroup|Item|Recipe|ShoppingList|Place|Collection $content): array
    {
        $content->load('shareGroups', 'creator');
        $manages = $content->canManageSharing($this->user());
        $shared = $content->shareGroups->pluck('id')->all();
        $groups = [];

        if ($manages) {
            foreach (ShareGroup::query()->ofMember($this->user())->withCount('members')->orderBy('name')->get() as $group) {
                $groups[] = ['id' => $group->id, 'name' => $group->name, 'icon' => $group->icon, 'members' => (int) $group->getAttribute('members_count'), 'shared' => in_array($group->id, $shared, true)];
            }
        }

        return [
            'private' => $content->visibility === Item::VISIBILITY_PRIVATE,
            'foreign' => (int) $content->household_id !== $this->householdId(),
            'manages' => $manages,
            'manager' => $manages ? null : $content->sharingManagerName(),
            'sharer' => $manages ? null : $content->sharerName(),
            'shared_with' => array_values($content->shareGroups->pluck('name')->all()),
            'groups' => $groups,
            'permissions' => Sharing::permissions($type),
        ];
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }
}
