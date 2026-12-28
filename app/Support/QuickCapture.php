<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\Space;
use App\Models\User;
use App\Support\Concerns\AssignsNextPosition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates inbox entries and tasks from one line of text – used by the forms and by the
 * endpoint that receives entries captured while offline.
 */
class QuickCapture
{
    use AssignsNextPosition;

    /**
     * "#tags" in the text become tags of the entry.
     */
    public static function inbox(User $user, int $householdId, string $text, bool $private = false): ?Item
    {
        [$title, $tags] = Item::splitHashtags(trim($text));

        if ($title === '') {
            return null;
        }

        $item = Item::create([
            'household_id' => $householdId,
            'type' => Item::TYPE_INBOX,
            'visibility' => $private ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'title' => mb_substr($title, 0, 255),
            'created_by' => $user->id,
        ]);
        $item->syncTagNames($tags);

        return $item;
    }

    /**
     * A quick note in the household's "Notes" inbox space. Like in the notes area, the first line
     * becomes the title and the rest the body; null when no title is left.
     */
    public static function note(User $user, int $householdId, string $text): ?Item
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [$text];
        $title = Str::limit(trim((string) array_shift($lines)), 252);

        if ($title === '') {
            return null;
        }

        return Item::create([
            'household_id' => $householdId,
            'space_id' => Space::notesInboxFor($householdId)->id,
            'type' => Item::TYPE_NOTE,
            'visibility' => Item::VISIBILITY_SHARED,
            'title' => $title,
            'content' => ['body' => trim(implode("\n", $lines))],
            'created_by' => $user->id,
            'position' => PageMover::positionForNewChild($householdId, null),
        ]);
    }

    /**
     * A task from natural language (see TaskInput); null if no title is left.
     *
     * @param  array<int, string>  $ignored  Recognised phrases to keep in the title.
     * @param  array<int, string>  $extraTags
     */
    public static function task(User $user, int $householdId, string $text, ?string $defaultDue = null, array $ignored = [], array $extraTags = [], bool $private = false): ?Item
    {
        $parsed = TaskInput::parse(mb_substr($text, 0, 500), self::members($householdId), $user->id, $ignored);

        if ($parsed['title'] === '') {
            return null;
        }

        $collection = Collection::tasksFor($householdId)->load('properties');
        $task = new Item([
            'household_id' => $householdId,
            'collection_id' => $collection->id,
            'type' => Item::TYPE_TODO,
            'visibility' => $private ? Item::VISIBILITY_PRIVATE : $collection->entryVisibility(),
            'title' => mb_substr($parsed['title'], 0, 255),
            'created_by' => $user->id,
        ]);

        // "Dentist 3 pm" on a chosen day: a time alone names no day, so the chosen one counts.
        if ($defaultDue !== null && $defaultDue !== today()->toDateString() && array_intersect(['due', 'repeat'], array_column($parsed['tokens'], 'kind')) === []) {
            $parsed['due'] = $defaultDue;
        }

        $values = ['due' => $parsed['due'] ?? $defaultDue, 'repeat' => $parsed['repeat'], 'priority' => $parsed['priority'], 'assignee' => $parsed['assignee']];

        foreach ($values as $key => $value) {
            if ($value !== null && ($property = $collection->systemProperty($key))) {
                $task->setPropertyValue($property, $property->normalizeValue($value, array_keys(self::members($householdId))));
            }
        }

        $task->due_time = $parsed['time'];

        // The position read and the insert must commit together (see AssignsNextPosition), so
        // the save() that actually creates the row happens inside this transaction too.
        DB::transaction(function () use ($task, $collection) {
            $task->position = self::nextPosition(Item::where('collection_id', $collection->id));
            $task->save();
        });

        $task->syncTagNames([...$parsed['tags'], ...$extraTags]);

        return $task;
    }

    /**
     * @return array<int, string>
     */
    public static function members(int $householdId): array
    {
        return User::whereIn('id', HouseholdMember::where('household_id', $householdId)->pluck('user_id'))
            ->orderBy('name')->pluck('name', 'id')->all();
    }
}
