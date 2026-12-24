<?php

namespace App\Support;

/**
 * Nutrition values a source already states – as schema.org data or as text ("pro Portion: 450 kcal,
 * 20 g Eiweiß …") – in the shape of the recipe: kcal and grams per serving.
 */
class RecipeNutrition
{
    private const SCHEMA_KEYS = ['calories' => 'calories', 'proteinContent' => 'protein', 'carbohydrateContent' => 'carbs', 'fatContent' => 'fat', 'fiberContent' => 'fiber'];

    private const LABELS = [
        'protein' => 'Eiwei(?:ß|ss)|Proteine?|Protein',
        'carbs' => 'Kohlenhydrate|Kohlenhydr\.|Carbohydrates?|Carbs|KH',
        'fat' => '(?<!ges\.\s)(?<!gesättigtes\s)Fett|(?<!saturated\s)Fat',
        'fiber' => 'Ballaststoffe|Fib(?:er|re)',
    ];

    private const NUMBER = '\d[\d.,]*';

    /**
     * schema.org NutritionInformation, also as flat microdata.
     *
     * @return array<string, float>
     */
    public static function fromSchema(mixed $nutrition): array
    {
        if (is_array($nutrition) && array_is_list($nutrition)) {
            $nutrition = $nutrition[0] ?? null;
        }

        if (! is_array($nutrition) || preg_match('/^\D{0,8}100\s*(?:g|ml)/iu', is_scalar($nutrition['servingSize'] ?? null) ? trim((string) $nutrition['servingSize']) : '')) {
            return [];
        }

        $values = [];

        foreach (self::SCHEMA_KEYS as $schemaKey => $key) {
            $value = $nutrition[$schemaKey] ?? null;

            if (is_scalar($value)) {
                $values[$key] = $key === 'calories' ? self::energy((string) $value) : self::number((string) $value);
            }
        }

        return self::clean($values);
    }

    /**
     * Values written in the text of a page or file; nothing unless calories per serving are stated.
     *
     * @return array<string, float>
     */
    public static function fromText(string $text): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (! preg_match_all('/Nährwert|Nährstoff|Brennwert|Kalorien|Nutrition|kcal/iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($matches[0] as [$word, $offset]) {
            // The number may stand right before "kcal"; before a heading there are only ingredients.
            $lead = in_array(mb_strtolower($word), ['kcal', 'kalorien'], true) ? min($offset, 10) : 0;
            $part = mb_strcut($text, $offset - $lead, 420);
            $context = mb_strcut($text, max(0, $offset - 80), 500);

            if (! preg_match('/kcal|Kalorien|calories/iu', $part) || self::isPer100($context)) {
                continue;
            }

            $values = self::readPart($part);

            // Calories alone may be anything (an advert, a tip); together with a macro it is the table.
            if (isset($values['calories']) && count($values) > 1) {
                return $values;
            }
        }

        return [];
    }

    /**
     * Only known keys with sensible numbers; values without any meaning (all zero) are dropped.
     *
     * @return array<string, float>
     */
    public static function clean(mixed $values): array
    {
        $clean = [];

        foreach (['calories' => 10000, 'protein' => 1000, 'carbs' => 1000, 'fat' => 1000, 'fiber' => 500] as $key => $maximum) {
            $value = is_array($values) ? ($values[$key] ?? null) : null;

            if (is_numeric($value) && (float) $value >= 0 && (float) $value <= $maximum) {
                $clean[$key] = round((float) $value, 1);
            }
        }

        // Zero calories is a placeholder of the source or of the AI for "unknown".
        if (($clean['calories'] ?? 0) <= 0) {
            unset($clean['calories']);
        }

        return array_filter($clean) === [] ? [] : $clean;
    }

    /**
     * @return array<string, float>
     */
    private static function readPart(string $part): array
    {
        $labels = implode('|', self::LABELS);
        // "Eiweiß 20 g Fett 5 g" or "20 g Eiweiß 5 g Fett": what comes first decides the reading.
        $firstLabel = preg_match('/(?:'.$labels.')/iu', $part, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : PHP_INT_MAX;
        $firstAmount = preg_match('/'.self::NUMBER.'\s*g\b/iu', $part, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : PHP_INT_MAX;
        $values = [];

        if (preg_match('/('.self::NUMBER.')\s*(?:kcal|Kalorien|calories)/iu', $part, $match) || preg_match('/(?:kcal|Kalorien|calories)\W{0,4}('.self::NUMBER.')/iu', $part, $match)) {
            $values['calories'] = self::energy($match[1]);
        }

        foreach (self::LABELS as $key => $label) {
            $pattern = $firstLabel < $firstAmount
                ? '/(?:'.$label.')[^\d]{0,12}('.self::NUMBER.')\s*g?\b/iu'
                : '/('.self::NUMBER.')\s*g\s*(?:'.$label.')/iu';

            if (preg_match($pattern, $part, $match)) {
                $values[$key] = self::number($match[1]);
            }
        }

        return self::clean($values);
    }

    private static function isPer100(string $text): bool
    {
        return preg_match('/(?:pro|je|per)\s*100\s*(?:g|ml|gramm)\b/iu', $text) === 1 && preg_match('/(?:pro|je|per)\s*(?:Portion|Person|serving|Stück)/iu', $text) !== 1;
    }

    /**
     * "450 kcal", "1.234 kcal", "1884 kJ (450 kcal)" or only "1884 kJ" → kcal.
     */
    private static function energy(string $text): ?float
    {
        if (preg_match('/('.self::NUMBER.')\s*(?:kcal|kalorien|cal)/iu', $text, $match)) {
            $text = $match[1];
        } elseif (preg_match('/('.self::NUMBER.')\s*kJ/iu', $text, $match)) {
            $joule = self::energy($match[1]);

            return $joule === null ? null : round($joule / 4.184);
        }

        // A thousands separator: energy never comes with three decimals.
        return self::number((string) preg_replace('/(\d)[.,](\d{3})(?!\d)/', '$1$2', $text));
    }

    private static function number(string $text): ?float
    {
        return preg_match('/\d+(?:[.,]\d+)?/', $text, $match) ? (float) str_replace(',', '.', $match[0]) : null;
    }
}
