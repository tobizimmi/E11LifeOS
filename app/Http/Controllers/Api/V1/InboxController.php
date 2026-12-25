<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Support\InboxActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The inbox of the app: what was captured waits here until it becomes a task, a page or an article
 * on the shopping list. What "undo" needs stays on the server for a few minutes.
 */
class InboxController extends ApiController
{
    private const UNDO_MINUTES = 10;

    public function index(): JsonResponse
    {
        return $this->ok(Item::query()->forHousehold($this->household()->id)->ofType(Item::TYPE_INBOX)->visibleTo($this->user())
            ->with('creator', 'tags')->withCount('attachments')->latest()->latest('id')->limit(200)->get()
            ->map(fn (Item $entry): array => [
                'id' => $entry->id,
                'title' => $entry->title,
                'body' => Str::limit(trim(strip_tags((string) data_get($entry->content, 'body', ''))), 300),
                'private' => $entry->isPrivate(),
                'by' => $entry->created_by === $this->user()->id ? null : $entry->creator?->name,
                'tags' => $entry->tags->pluck('name')->all(),
                'attachments' => (int) $entry->attachments_count,
                'created_at' => $entry->created_at?->toIso8601String(),
            ])->all());
    }

    /**
     * Turns an entry into a task, a page or an article. The list is shared, so private ones stay off it.
     */
    public function sort(Request $request, int $entry): JsonResponse
    {
        $target = $request->validate(['to' => ['required', 'in:task,page,shopping']])['to'];
        $item = $this->find($entry);
        abort_if($target === 'shopping' && $item->isPrivate(), 422, __('Private entries cannot go on the shared shopping list.'));

        $undo = $target === 'task' ? $this->remember(['task' => $item->id, 'content' => $item->content]) : null;
        match ($target) {
            'task' => InboxActions::toTask($item),
            'page' => InboxActions::toPage($item),
            default => InboxActions::toShoppingList($item, $this->user()->id),
        };

        return $this->ok(['undo' => $undo]);
    }

    public function destroy(int $entry): JsonResponse
    {
        $item = $this->find($entry);
        // Attached files are gone for good, so such an entry cannot come back.
        $undo = $item->attachments()->exists() ? null : $this->remember(['row' => $item->only(['title', 'content', 'visibility', 'created_by']), 'tags' => $item->tags()->pluck('name')->all()]);
        $item->delete();

        return $this->ok(['undo' => $undo]);
    }

    /**
     * Takes back the last step with the key it answered (works once).
     */
    public function undo(Request $request): JsonResponse
    {
        $key = $request->validate(['undo' => ['required', 'string', 'size:32', 'alpha_num']])['undo'];
        $step = Cache::pull($this->cacheKey($key)) ?? abort(404, __('This entry no longer exists.'));

        if (isset($step['task'])) {
            Item::query()->forHousehold($this->household()->id)->ofType(Item::TYPE_TODO)->visibleTo($this->user())->findOrFail($step['task'])
                ->update(['type' => Item::TYPE_INBOX, 'content' => $step['content'], 'done' => false]);
        } else {
            Item::create($step['row'] + ['household_id' => $this->household()->id, 'type' => Item::TYPE_INBOX])->syncTagNames($step['tags']);
        }

        return $this->ok();
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function remember(array $step): string
    {
        $key = Str::random(32);
        Cache::put($this->cacheKey($key), $step, now()->addMinutes(self::UNDO_MINUTES));

        return $key;
    }

    /** Bound to the member and the household, so a key is worth nothing to anybody else. */
    private function cacheKey(string $key): string
    {
        return 'inbox:undo:'.$this->user()->id.':'.$this->household()->id.':'.$key;
    }

    private function find(int $id): Item
    {
        return Item::query()->forHousehold($this->household()->id)->ofType(Item::TYPE_INBOX)->visibleTo($this->user())->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
