<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\HouseholdItemsChanged;
use App\Models\Household;
use App\Models\Item;
use App\Models\PageRevision;
use App\Models\Space;
use App\Support\ConvertsToTask;
use App\Support\NoteMarkdown;
use App\Support\PageBookmarks;
use App\Support\PageLook;
use App\Support\PageRevisions;
use App\Support\Pages\NoteTables;
use App\Support\Shopping\MyLists;
use App\Support\ShoppingLists;
use App\Support\TaskPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API: what one does with a page besides writing – favorite, public link, earlier versions,
 * tasks, and handing it or a checklist item on. The text itself is served by {@see PageController}.
 */
class PageActionsController extends ApiController
{
    public function show(int $page): JsonResponse
    {
        $model = $this->find($page);
        PageBookmarks::recordVisit($model, $this->user());

        return $this->ok($this->state($model));
    }

    /**
     * Favorites and the pages opened last, for the top of the list.
     */
    public function bookmarks(): JsonResponse
    {
        $household = $this->household();
        $ids = fn (iterable $pages): array => collect($pages)->map(fn (Item $page): int => $page->id)->values()->all();

        return $this->ok(['favorites' => $ids(PageBookmarks::favorites($this->user(), $household->id)), 'recent' => $ids(PageBookmarks::recent($this->user(), $household->id))]);
    }

    public function favorite(int $page): JsonResponse
    {
        $model = $this->find($page);
        PageBookmarks::toggleFavorite($model, $this->user());

        return $this->ok($this->state($model));
    }

    /**
     * A colour above the page or its full width.
     */
    public function look(Request $request, int $page): JsonResponse
    {
        $model = $this->find($page);
        $data = $request->validate(['key' => ['required', 'string'], 'value' => ['present', 'nullable', 'string']]);
        PageLook::set($model, $data['key'], (string) $data['value']);

        return $this->ok($this->state($model));
    }

    public function share(Request $request, int $page): JsonResponse
    {
        $model = $this->find($page);
        $data = $request->validate(['days' => ['present', 'nullable', 'integer', Rule::in([7, 30, 90])]]);

        $model->forceFill(['public_token' => $model->public_token ?: Str::random(40), 'public_expires_at' => $this->linkExpiry($data['days'])])->save();

        return $this->ok($this->state($model));
    }

    public function unshare(int $page): JsonResponse
    {
        $model = $this->find($page);
        $model->forceFill(['public_token' => null, 'public_expires_at' => null])->save();

        return $this->ok($this->state($model));
    }

    public function revisions(int $page): JsonResponse
    {
        $model = $this->find($page);

        $revisions = [];

        foreach (PageRevision::where('item_id', $model->id)->with('user')->latest('id')->get() as $revision) {
            $revisions[] = ['id' => $revision->id, 'title' => $revision->title, 'body' => (string) $revision->body, 'name' => $revision->user?->name, 'created_at' => $this->moment($revision->created_at)];
        }

        return $this->ok($revisions);
    }

    public function restore(int $page, int $revision): JsonResponse
    {
        $model = $this->find($page);
        PageRevisions::restore($model, PageRevision::where('item_id', $model->id)->findOrFail($revision), $this->user());

        return $this->ok(['title' => $model->title, 'body' => $model->body()]);
    }

    /**
     * Makes the whole page a task; its text stays as the notes of the task.
     */
    public function toTask(int $page): JsonResponse
    {
        $model = $this->find($page);
        abort_if($this->pages()->where('parent_id', $model->id)->exists(), 422, __('This page still has subpages – move or delete them first.'));
        ConvertsToTask::convert($model);

        return $this->ok(['id' => $model->id]);
    }

    /**
     * A new task that belongs to the page.
     */
    public function addTask(Request $request, int $page): JsonResponse
    {
        $model = $this->find($page);
        TaskPages::createOnPage($model, $this->user(), $request->validate(['text' => ['required', 'string', 'max:500']])['text']) ?? abort(422);

        return $this->ok($this->state($model), 201);
    }

    public function toShopping(int $page): JsonResponse
    {
        $model = $this->find($page);

        return $this->ok(['added' => count(ShoppingLists::addFromText(MyLists::standard($this->user(), (int) $model->household_id), $model->title, $this->user()->id))]);
    }

    /**
     * One checklist item (counted from the top of the text) becomes a linked task or goes to the
     * shopping list, where it is ticked off on the page.
     */
    public function checklist(Request $request, int $page): JsonResponse
    {
        $model = $this->find($page);
        $data = $request->validate(['index' => ['required', 'integer', 'min:0'], 'to' => ['required', 'in:task,shopping']]);
        $index = (int) $data['index'];
        $item = NoteMarkdown::taskLine($model->body(), $index) ?? abort(404);
        abort_if(preg_match(NoteMarkdown::TASK_LINK_PATTERN, $item['text']) === 1, 422, __('This item is already a task.'));

        if ($data['to'] === 'shopping') {
            $text = (string) preg_replace([NoteMarkdown::DUE_PATTERN, NoteMarkdown::PERSON_PATTERN], '', $item['text']);
            abort_if(ShoppingLists::addFromText(MyLists::standard($this->user(), (int) $model->household_id), trim($text), $this->user()->id) === [], 422);
            $body = $item['done'] ? null : NoteMarkdown::toggleTask($model->body(), $index);
        } else {
            $text = (string) preg_replace_callback(NoteMarkdown::DUE_PATTERN, fn (array $match) => NoteMarkdown::parseDue($match[1])?->format('d.m.Y') ?? $match[1], $item['text']);
            $task = TaskPages::createOnPage($model, $this->user(), mb_substr(trim($text), 0, 500)) ?? abort(422);
            $item['done'] && $task->update(['done' => true]);
            $body = NoteMarkdown::appendToTask($model->body(), $index, '{task:'.$task->id.'}');
        }

        if ($body !== null) {
            PageRevisions::record($model, $this->user(), (string) $model->title, $body);
            $model->update(['content' => ['body' => $body] + ($model->content ?? [])]);
        }

        return $this->ok($this->state($model) + ['body' => $model->body()]);
    }

    /**
     * A plain table of the page as a collection. The app puts the returned line in its place, so that
     * the text goes through the usual way of saving.
     */
    public function table(Request $request, int $page): JsonResponse
    {
        $model = $this->find($page);
        $table = NoteTables::find($request->validate(['source' => ['required', 'string', 'max:100000']])['source'])[0] ?? abort(422);
        $collection = NoteTables::collection($model, $table, $this->user());
        HouseholdItemsChanged::dispatch($collection->household_id, 'collection');

        return $this->ok(['id' => $collection->id, 'embed' => NoteTables::embed($collection)], 201);
    }

    private function find(int $id): Item
    {
        return $this->pages()->findOrFail($id);
    }

    /**
     * @return Builder<Item>
     */
    private function pages(): Builder
    {
        return Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->ofType(Item::TYPE_NOTE);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Item $page): array
    {
        return [
            'id' => $page->id,
            'favorite' => in_array($page->id, PageBookmarks::favoriteIds($this->user()), true),
            'private' => $page->isPrivate(),
            'space_id' => $page->space_id !== null ? (int) $page->space_id : null,
            'spaces' => Space::query()->visibleTo($this->user(), (int) $page->household_id)->get()->map(fn (Space $space): array => ['id' => $space->id, 'name' => $space->name, 'icon' => $space->icon])->all(),
            'look' => (object) PageLook::of($page),
            'share_url' => $page->public_token ? route('pages.public', $page->public_token) : null,
            'share_expires_at' => $this->moment($page->public_expires_at),
            'revisions' => PageRevision::where('item_id', $page->id)->count(),
            'subpages' => $this->pages()->where('parent_id', $page->id)->orderBy('position')->get()->map(fn (Item $child): array => ['id' => $child->id, 'title' => $child->title, 'icon' => $child->icon])->all(),
            'tasks' => TaskPages::tasksOf($page, $this->user())->map(fn (Item $task): array => ['id' => $task->id, 'title' => $task->title, 'done' => (bool) $task->done])->all(),
        ];
    }
}
