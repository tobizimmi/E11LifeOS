<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\Comment;
use App\Models\Item;
use App\Models\User;

/**
 * Comments on collection entries and tasks: whoever made the entry or is assigned to it hears about it.
 */
class EntryComments
{
    public static function add(Item $item, User $author, string $body): Comment
    {
        $comment = Comment::create(['item_id' => $item->id, 'user_id' => $author->id, 'body' => trim($body)]);

        if (! $item->isPrivate()) {
            $collection = $item->collection;
            $assignee = $collection instanceof Collection ? $collection->systemProperty('assignee') : null;
            $recipients = collect([$item->created_by, $assignee ? $item->propertyValue($assignee) : null])
                ->filter()->map(fn ($id) => (int) $id)->unique()->reject(fn (int $id) => $id === $author->id);

            User::whereIn('id', $recipients)->whereHas('households', fn ($query) => $query->whereKey($item->household_id))->get()
                ->each(fn (User $user) => app(WebPush::class)->send($user, '💬 '.__(':name commented', ['name' => $author->name]), $item->title, route('items.show', $item)));
        }

        return $comment;
    }
}
