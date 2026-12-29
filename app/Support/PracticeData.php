<?php

namespace App\Support;

use App\Models\Item;
use App\Models\MealPlan;
use App\Models\PracticeRecord;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A few examples to try things out. All are private to the member except the shopping list, as lists
 * always belong to the household. Removing takes away exactly these records and nothing else.
 */
class PracticeData
{
    /** @var array<string, class-string<Model>> */
    private const KINDS = ['item' => Item::class, 'recipe' => Recipe::class, 'meal' => MealPlan::class, 'list' => ShoppingList::class];

    public static function exists(User $user): bool
    {
        return PracticeRecord::where('user_id', $user->id)->exists();
    }

    public static function create(User $user, int $householdId): void
    {
        DB::transaction(function () use ($user, $householdId): void {
            if (PracticeRecord::where('user_id', $user->id)->lockForUpdate()->exists()) {
                return;
            }

            $tasks = ['Beispiel: Nach rechts wischen, um mich abzuhaken' => today(), 'Beispiel: Nach links wischen verschiebt mich auf morgen' => today(), 'Beispiel: Blumen gießen' => today()->addDays(2)];

            foreach ($tasks as $title => $due) {
                self::remember($user, 'item', QuickCapture::task($user, $householdId, $title, $due->toDateString(), private: true));
            }

            self::remember($user, 'item', QuickCapture::inbox($user, $householdId, 'Beispiel: Mach aus mir eine Aufgabe oder Notiz', private: true));
            $note = QuickCapture::note($user, $householdId, "Beispiel: Meine erste Notiz\nTippe „/“ für Überschriften, Listen und Checklisten.");
            $note?->forceFill(['visibility' => Item::VISIBILITY_PRIVATE])->save();
            self::remember($user, 'item', $note);

            $recipe = Recipe::create([
                'household_id' => $householdId, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'title' => 'Beispiel: Tomatennudeln',
                'description' => 'Zum Ausprobieren: Portionen ändern, Kochansicht starten, Zutaten auf die Einkaufsliste setzen.',
                'ingredients' => [['amount' => '250', 'unit' => 'g', 'name' => 'Nudeln'], ['amount' => '400', 'unit' => 'g', 'name' => 'Tomaten'], ['amount' => '1', 'unit' => '', 'name' => 'Zwiebel']],
                'instructions' => [['text' => 'Nudeln in Salzwasser kochen.'], ['text' => 'Zwiebel würfeln und anbraten, Tomaten dazugeben und zehn Minuten köcheln.'], ['text' => 'Alles mischen und servieren.']],
                'prep_time' => 10, 'cook_time' => 15, 'servings' => 2, 'difficulty' => 'easy',
            ]);
            self::remember($user, 'recipe', $recipe);
            self::remember($user, 'meal', MealPlan::create(['household_id' => $householdId, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'date' => today()->addDay()->toDateString(), 'meal_type' => 'dinner', 'recipe_id' => $recipe->id, 'title' => $recipe->title, 'servings' => 2]));

            // The household's own list comes first, so the example never becomes the default one.
            ShoppingList::defaultFor($householdId);
            $list = ShoppingList::create(['household_id' => $householdId, 'name' => 'Beispielliste', 'icon' => '🎉', 'position' => 999, 'created_by' => $user->id]);
            self::remember($user, 'list', $list);

            foreach (['Milch' => '2', 'Brot' => null, 'Äpfel' => '1 kg'] as $label => $quantity) {
                ShoppingLists::add($list, $label, $quantity, $user->id);
            }
        });
    }

    public static function remove(User $user): void
    {
        $records = PracticeRecord::where('user_id', $user->id)->orderByRaw("case when kind = 'meal' then 0 else 1 end")->get();

        foreach ($records as $record) {
            $class = self::KINDS[$record->kind] ?? null;
            $class !== null && Trash::without(fn () => $class::query()->find($record->record_id)?->delete());
            $record->delete();
        }
    }

    private static function remember(User $user, string $kind, ?Model $model): void
    {
        if ($model !== null) {
            PracticeRecord::create(['user_id' => $user->id, 'kind' => $kind, 'record_id' => $model->getKey()]);
        }
    }
}
