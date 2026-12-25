<?php

namespace App\Support\Life;

use App\Models\Household;
use App\Models\HouseholdArea;
use App\Models\Item;
use App\Support\Today\TaskHandover;

/**
 * Responsibilities instead of single tasks: whoever takes "School" gets every new task about it,
 * also the ones made from a mail or by a deadline. Only shared tasks without a person are given on.
 */
class HouseholdAreas
{
    /**
     * Ready-made areas to start with.
     *
     * @return array<string, array{icon: string, name: string, words: list<string>}>
     */
    public static function templates(): array
    {
        return [
            'school' => ['icon' => '🎒', 'name' => __('School & daycare'), 'words' => ['schule', 'schul', 'kita', 'kindergarten', 'elternabend', 'hort', 'klassenfahrt', 'lehrer', 'lehrerin']],
            'health' => ['icon' => '🩺', 'name' => __('Doctor’s appointments'), 'words' => ['arzt', 'ärztin', 'zahnarzt', 'kinderarzt', 'impfung', 'rezept abholen', 'apotheke', 'vorsorge']],
            'shopping' => ['icon' => '🛒', 'name' => __('Doing the shopping'), 'words' => ['einkaufen', 'einkauf', 'supermarkt', 'drogerie', 'getränke holen']],
            'laundry' => ['icon' => '🧺', 'name' => __('Laundry'), 'words' => ['wäsche', 'bügeln', 'waschmaschine', 'trockner']],
            'waste' => ['icon' => '🗑️', 'name' => __('Bins & recycling'), 'words' => ['müll', 'mülltonne', 'altpapier', 'gelber sack', 'biotonne', 'glascontainer', 'wertstoffhof']],
            'garden' => ['icon' => '🌿', 'name' => __('Garden'), 'words' => ['garten', 'rasen', 'hecke', 'gießen', 'blumen']],
            'car' => ['icon' => '🚗', 'name' => __('Car'), 'words' => ['auto', 'tüv', 'werkstatt', 'reifen', 'tanken', 'inspektion']],
            'money' => ['icon' => '💶', 'name' => __('Money & contracts'), 'words' => ['rechnung', 'überweisen', 'steuer', 'versicherung', 'vertrag', 'kündigen']],
            'house' => ['icon' => '🔧', 'name' => __('Repairs'), 'words' => ['reparieren', 'handwerker', 'klempner', 'heizung', 'elektriker', 'schornsteinfeger']],
            'pets' => ['icon' => '🐾', 'name' => __('Pets'), 'words' => ['tierarzt', 'hund', 'katze', 'futter']],
        ];
    }

    /**
     * The area a text belongs to: the longest matching word wins ("Zahnarzt" before "Arzt").
     */
    public static function match(int $householdId, string $text): ?HouseholdArea
    {
        $text = mb_strtolower($text);
        $best = null;
        $length = 0;

        foreach (HouseholdArea::where('household_id', $householdId)->whereNotNull('user_id')->orderBy('id')->get() as $area) {
            foreach ($area->words ?? [] as $word) {
                // At the start of a word: "Schul" finds "Schulfest", "Auto" does not find "Kautomat".
                if (mb_strlen($word) > $length && preg_match('/(?<!\pL)'.preg_quote(mb_strtolower($word), '/').'/u', $text)) {
                    [$best, $length] = [$area, mb_strlen($word)];
                }
            }
        }

        return $best;
    }

    /**
     * Gives a new shared task without a person to whoever looks after it.
     */
    public static function assign(Item $task): void
    {
        if ($task->type !== Item::TYPE_TODO || $task->done || $task->isPrivate() || $task->collection_id === null) {
            return;
        }

        $property = TaskHandover::assigneeProperty($task);

        if (! $property || $task->propertyValue($property)) {
            return;
        }

        $area = self::match((int) $task->household_id, (string) $task->title);

        if ($area && Household::find($task->household_id)?->members()->where('user_id', $area->user_id)->exists()) {
            $task->setPropertyValue($property, $area->user_id);
        }
    }

    /**
     * Comma-separated words as a clean list.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return array_slice(array_values(array_unique(array_filter(
            array_map(fn (string $word): string => mb_substr(mb_strtolower(trim($word)), 0, 40), explode(',', $text)),
            fn (string $word): bool => mb_strlen($word) >= 3,
        ))), 0, 30);
    }
}
