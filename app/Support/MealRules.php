<?php

namespace App\Support;

use App\Models\Household;
use App\Models\Recipe;
use Illuminate\Support\Carbon;

/**
 * Fixed patterns of a household's dinners: a word for a weekday ("Friday: pizza") and how often a
 * week should be vegetarian. The suggestions and the AI planner keep to them where they can.
 */
class MealRules
{
    private const MEAT = 'hähnchen|huhn|hühner|pute|puten|rind|schwein|hack|speck|schinken|salami|wurst|würst|bacon|steak|lamm|kalb|ente|gans|chorizo|fleisch|gulasch|schnitzel|lachs|thunfisch|fisch|garnele|shrimp|krabben|sardell|anchovis|forelle|kabeljau|gelatine|chicken|beef|pork|ham\\b|turkey|salmon|tuna|shrimps';

    private const VEGGIE = '/vegetari|vegan|veggie|fleischlos/iu';

    /**
     * @param  array<int, string>  $days  1 = Monday => word
     */
    public function __construct(public readonly array $days = [], public readonly int $veggie = 0) {}

    public static function of(int $householdId): self
    {
        $stored = Household::find($householdId)->meal_rules ?? [];

        return new self(array_filter(array_map(strval(...), $stored['days'] ?? [])), max(0, min(7, (int) ($stored['veggie'] ?? 0))));
    }

    /**
     * @param  array<int|string, ?string>  $days
     */
    public static function save(Household $household, array $days, int $veggie): void
    {
        $clean = [];

        foreach (range(1, 7) as $day) {
            $word = mb_substr(trim((string) ($days[$day] ?? '')), 0, 40);

            if ($word !== '') {
                $clean[$day] = $word;
            }
        }

        $household->update(['meal_rules' => $clean === [] && $veggie <= 0 ? null : ['days' => $clean, 'veggie' => max(0, min(7, $veggie))]]);
    }

    public function isEmpty(): bool
    {
        return $this->days === [] && $this->veggie === 0;
    }

    public function wordFor(string $date): ?string
    {
        return $this->days[Carbon::parse($date)->dayOfWeekIso] ?? null;
    }

    /**
     * Whether a recipe is what a word asks for: in the title, a category, or "vegetarian" by its ingredients.
     */
    public static function fits(Recipe $recipe, string $word): bool
    {
        $word = mb_strtolower(trim($word));

        if (preg_match(self::VEGGIE, $word)) {
            return self::isVeggie($recipe);
        }

        // "Nudeln" also finds "Nudelauflauf", "Suppe" also "Kürbissuppe".
        $stem = mb_strlen($word) > 5 ? (string) preg_replace('/(?:en|n|e|s)$/u', '', $word) : $word;
        $text = mb_strtolower($recipe->title.' '.$recipe->categories->pluck('name')->implode(' '));

        return $stem !== '' && str_contains($text, $stem);
    }

    public static function isVeggie(Recipe $recipe): bool
    {
        $names = $recipe->title.' '.$recipe->categories->pluck('name')->implode(' ');

        if (preg_match(self::VEGGIE, $names)) {
            return true;
        }

        $ingredients = collect($recipe->scaledIngredients())->reject(fn (array $ingredient): bool => $ingredient['isSection'])->pluck('name');

        return $ingredients->isNotEmpty() && ! preg_match('/'.self::MEAT.'/iu', $names.' '.$ingredients->implode(' '));
    }

    /**
     * For the AI planner (1 = Monday), null without rules.
     */
    public function prompt(): ?string
    {
        $parts = array_map(fn (int $day, string $word): string => 'Tag '.$day.': '.$word, array_keys($this->days), $this->days);

        if ($this->veggie > 0) {
            $parts[] = 'mindestens '.$this->veggie.' vegetarische Abendessen in der Woche';
        }

        return $parts === [] ? null : 'Feste Muster des Haushalts fürs Abendessen (Tag 1 = Montag), unbedingt einhalten: '.implode('; ', $parts).'.';
    }
}
