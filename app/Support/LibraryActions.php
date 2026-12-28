<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\CollectionTemplate;
use App\Models\Item;
use App\Models\LibraryMark;
use App\Models\User;

/**
 * What one does with a page or a table right in the tree, for the menu of the browser and the app.
 * Whether the member may do it is decided before (LibraryTree::mayChange).
 */
class LibraryActions
{
    public static function rename(Item|Collection|LibraryMark $record, string $name, ?string $icon, User $user): void
    {
        if ($record instanceof LibraryMark) {
            $record->update(['title' => mb_substr(trim($name), 0, 100)]);

            return;
        }

        $icon = mb_substr(trim((string) $icon), 0, 16) ?: null;

        if ($record instanceof Item) {
            $name = mb_substr(trim($name), 0, 255);
            PageRevisions::record($record, $user, $name, $record->body());
            $record->update(['title' => $name, 'icon' => $icon]);

            return;
        }

        $record->update(['name' => mb_substr(trim($name), 0, 100), 'icon' => $icon]);
    }

    /**
     * A page with its text and tags; of a table the columns, not the entries.
     */
    public static function duplicate(Item|Collection $record, User $user, int $householdId): Item|Collection
    {
        $name = __(':title (copy)', ['title' => mb_substr((string) ($record instanceof Item ? $record->title : $record->name), 0, 85)]);

        if ($record instanceof Item) {
            $copy = $record->replicate(['public_token', 'public_expires_at']);
            $copy->forceFill(['title' => $name, 'created_by' => $user->id, 'position' => PageMover::positionForNewChild($householdId, $record->parent_id)])->save();
            $copy->syncTagNames($record->tags->pluck('name')->all());

            return $copy;
        }

        $copy = (new CollectionTemplate(['icon' => $record->icon, 'definition' => CollectionTemplate::definitionOf($record)]))->createCollection($householdId, $user, $name, $record->visibility);
        $copy->update(['parent_id' => $record->parent_id, 'protected' => $record->protected]);

        return $copy;
    }
}
