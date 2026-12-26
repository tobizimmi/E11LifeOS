<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Comment;
use App\Models\Item;
use App\Models\ItemActivity;
use App\Support\ActivityLog;
use App\Support\EntryComments;
use App\Support\Security\ApiTaskLens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API: comments and history of a collection entry or task.
 */
class EntryCommentsController extends ApiController
{
    private const LIMIT = 100;

    public function index(int $item): JsonResponse
    {
        return $this->ok($this->conversation($this->entry($item)));
    }

    public function store(Request $request, int $item): JsonResponse
    {
        $entry = $this->entry($item);
        $body = $request->validate(['body' => ['required', 'string', 'max:5000']])['body'];
        EntryComments::add($entry, $this->user(), $body);

        return $this->ok($this->conversation($entry), 201);
    }

    public function destroy(int $item, int $comment): JsonResponse
    {
        $record = Comment::where('item_id', $this->entry($item)->id)->findOrFail($comment);
        abort_unless((int) $record->user_id === $this->user()->id, 403);

        return $this->deleted($record);
    }

    /**
     * Newest first, like in the web version.
     *
     * @return array<string, mixed>
     */
    private function conversation(Item $item): array
    {
        return [
            'comments' => array_values(Comment::where('item_id', $item->id)->with('user:id,name')->latest()->latest('id')->limit(self::LIMIT)->get()->map(fn (Comment $comment): array => [
                'id' => $comment->id,
                'author' => $comment->user->name ?? __('Former member'),
                'mine' => (int) $comment->user_id === $this->user()->id,
                'body' => $comment->body,
                'at' => $this->moment($comment->created_at),
            ])->all()),
            'history' => array_values(ItemActivity::where('item_id', $item->id)->with('user:id,name')->latest('created_at')->latest('id')->limit(self::LIMIT)->get()->map(fn (ItemActivity $activity): array => [
                'id' => $activity->id,
                'author' => $activity->user->name ?? __('Someone'),
                'text' => ActivityLog::describe($activity),
                'at' => $this->moment($activity->created_at),
            ])->all()),
        ];
    }

    private function entry(int $id): Item
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
        $item = Item::query()->forHousehold($household->id)->visibleTo($this->user())->whereNotNull('collection_id')->findOrFail($id);
        ApiTaskLens::guard($item);

        return $item;
    }
}
