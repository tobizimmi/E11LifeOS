<?php

namespace App\Support\Today;

use App\Models\Item;
use Illuminate\Support\Carbon;

/**
 * Things to do out of the house that can be done on the way when somebody goes shopping. Recognised by
 * the words of the title.
 */
class Errands
{
    private const MAX = 5;

    /** Errands due within these days are worth doing ahead. */
    private const AHEAD = 7;

    private const WORDS = '/(?:\b(?:kaufen|einkaufen|besorg\w*|holen|abholen|abgeben|wegbringen|vorbeibringen|zurückbringen|zurückgeben|zurückschicken|umtauschen|einwerfen|tanken|einlösen|pick up|drop off|buy|return)\b|paket|päckchen|briefmarken|apotheke|rezept abholen|drogerie|baumarkt|bäcker|metzger|wertstoffhof|recyclinghof|altglas|pfandflaschen|bücherei|schneiderei|textilreinigung|\bzur (?:post|bank)\b|parcel|pharmacy|post office)/iu';

    public static function is(string $title): bool
    {
        return preg_match(self::WORDS, $title) === 1;
    }

    /**
     * Open errands that could be done on the day somebody goes shopping anyway.
     *
     * @return list<Item>
     */
    public static function for(OpenTasks $tasks, string $day): array
    {
        $going = $tasks->on($day)->contains(fn (Item $task): bool => $task->shopping_list_id !== null);

        if (! $going) {
            return [];
        }

        $until = Carbon::parse($day)->addDays(self::AHEAD)->toDateString();

        return array_values($tasks->all->filter(function (Item $task) use ($tasks, $day, $until): bool {
            $due = $tasks->dueOn($task);

            return $due !== $day && $due <= $until && $task->shopping_list_id === null && $task->start_time === null && $task->due_time === null
                && TaskHandover::giver($task) === null && self::is((string) $task->title);
        })->take(self::MAX)->all());
    }

    /**
     * Moves the errands to the day; returns what "undo" needs.
     *
     * @return list<array{id: int, due: ?string, time: ?string, postponed: int}>
     */
    public static function takeAlong(OpenTasks $tasks, string $day): array
    {
        return array_map(fn (Item $task): array => Replan::move($task, $day), self::for($tasks, $day));
    }
}
