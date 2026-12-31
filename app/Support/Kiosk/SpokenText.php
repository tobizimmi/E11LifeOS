<?php

namespace App\Support\Kiosk;

/**
 * Makes what speech recognition writes readable for the parsers of the app: "am 5. Januar um halb neun" for
 * TaskInput, and "zwei Liter Milch Brot und Butter" as single items, because nobody dictates commas.
 */
class SpokenText
{
    private const NUMBERS = ['null' => 0, 'eins' => 1, 'ein' => 1, 'eine' => 1, 'einen' => 1, 'einer' => 1, 'einem' => 1, 'zwei' => 2, 'zwo' => 2, 'drei' => 3, 'vier' => 4, 'fünf' => 5, 'sechs' => 6, 'sieben' => 7, 'acht' => 8, 'neun' => 9, 'zehn' => 10, 'elf' => 11, 'zwölf' => 12, 'dreizehn' => 13, 'vierzehn' => 14, 'fünfzehn' => 15, 'sechzehn' => 16, 'siebzehn' => 17, 'achtzehn' => 18, 'neunzehn' => 19, 'zwanzig' => 20, 'einundzwanzig' => 21, 'zweiundzwanzig' => 22, 'dreiundzwanzig' => 23];

    private const MONTHS = ['januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];

    private const UNITS = 'kilogramm|kilo|kg|gramm|g|milliliter|ml|liter|l|packungen|packung|päckchen|pack|pck|dosen|dose|flaschen|flasche|kästen|kasten|kisten|kiste|bund|beutel|becher|gläser|glas|tüten|tüte|köpfe|kopf|netze|netz|tafeln|tafel|rollen|rolle|stück|stk|scheiben|scheibe|tuben|tube|riegel';

    /**
     * An appointment as TaskInput reads it.
     */
    public static function appointment(string $text): string
    {
        $text = self::clean($text);
        $text = (string) preg_replace('/^(?:bitte\s+)?(?:(?:trage?|setze?|schreibe?|mache?)\s+)?(?:(?:einen|den|mir|uns)\s+)*(?:neue[rn]?\s+)?termin\s*(?:ein|an)?\s*[:,\-]?\s+/iu', '', $text);
        $text = (string) preg_replace('/\s+(?:in den kalender\s*)?(?:eintragen|ein|hinzufügen)$/iu', '', $text);
        $text = (string) preg_replace('/\s+in den kalender$/iu', '', $text);
        $months = implode('|', array_keys(self::MONTHS));
        $words = implode('|', array_reverse(array_keys(self::NUMBERS)));

        $text = (string) preg_replace_callback('/(?<![\p{L}\d.])(\d{1,2})\.?\s+('.$months.')(?:\s+(\d{4}))?(?!\p{L})/iu', fn (array $match): string => $match[1].'.'.self::MONTHS[mb_strtolower($match[2])].'.'.($match[3] ?? ''), $text);
        $text = (string) preg_replace_callback('/(?<!\p{L})in\s+('.$words.')\s+(tag|tagen|woche|wochen|monat|monaten)(?!\p{L})/iu', fn (array $match): string => 'in '.self::NUMBERS[mb_strtolower($match[1])].' '.$match[2], $text);

        // "halb neun", "Viertel nach drei", "drei viertel acht"
        $hour = '(\d{1,2}|'.$words.')';
        $text = (string) preg_replace_callback('/(?<!\p{L})(dreiviertel|drei viertel|halb|viertel vor|viertel nach)\s+'.$hour.'(?:\s+uhr)?(?![\p{L}\d:.])/iu', function (array $match): string {
            $at = self::number($match[2]);
            [$minus, $minute] = match (mb_strtolower($match[1])) {
                'halb' => [1, 30],
                'viertel nach' => [0, 15],
                default => [1, 45],
            };

            return sprintf('%d:%02d Uhr', ($at - $minus + 24) % 24, $minute);
        }, $text);

        // "um acht", "um 8 Uhr 30", "um 3 Uhr nachmittags"
        $text = (string) preg_replace_callback('/(?<!\p{L})('.$words.')\s+uhr(?!\p{L})/iu', fn (array $match): string => self::number($match[1]).' Uhr', $text);
        $text = (string) preg_replace_callback('/(?<!\p{L})um\s+('.$words.')(?!\p{L})/iu', fn (array $match): string => 'um '.self::number($match[1]).' Uhr', $text);
        $text = (string) preg_replace('/(?<!\p{L})um\s+(\d{1,2})(?![\d:.]|\s*uhr)/iu', 'um $1 Uhr', $text);
        $text = (string) preg_replace_callback('/(?<!\d)(\d{1,2})\s+uhr\s+(\d{1,2}|'.$words.')(?![\p{L}\d.])/iu', fn (array $match): string => sprintf('%d:%02d Uhr', $match[1], self::number($match[2])), $text);
        $text = (string) preg_replace_callback('/(?<!\d)(\d{1,2})((?::\d\d)?)\s+uhr\s+(?:nachmittags|abends|am nachmittag|am abend)(?!\p{L})/iu', fn (array $match): string => ((int) $match[1] < 12 ? (int) $match[1] + 12 : $match[1]).$match[2].' Uhr', $text);

        $text = self::clean($text);

        // The dot at the end belongs to the date ("am 3.3.").
        return preg_match('/(?<![\d:])\d{1,2}\.\d{1,2}$/', $text) ? $text.'.' : $text;
    }

    /**
     * What is to be bought, one entry per item.
     *
     * @param  callable(string): bool  $isKnown  whether a single word is something one buys
     * @return list<array{label: string, quantity: ?string}>
     */
    public static function items(string $text, callable $isKnown): array
    {
        $text = self::clean($text);
        $text = (string) preg_replace('/^(?:bitte\s+)?(?:wir brauchen|ich brauche|wir müssen noch|(?:setze?|schreibe?|packe?|füge?)(?=\s)|einkaufsliste|einkauf(?:en)?|kaufen)\s*(?:noch\s+)?[:\-]?\s*/iu', '', $text);
        $text = (string) preg_replace('/\s+(?:(?:bitte\s+)?auf die (?:einkaufs)?liste(?:\s+(?:setzen|schreiben))?|zur einkaufsliste(?:\s+hinzu(?:fügen)?)?|kaufen|einkaufen)$/iu', '', $text);
        $items = [];

        foreach (preg_split('/\s*(?:[,;\n]|(?<!\p{L})(?:und|sowie|dann noch|außerdem)(?!\p{L}))\s*/iu', $text) ?: [] as $part) {
            // A number in the middle begins the next item: "2 Gurken 3 Tomaten", but not "Cola 2 Liter".
            foreach (preg_split('/\s+(?=(?:\d+(?:[.,]\d+)?|'.implode('|', array_keys(self::NUMBERS)).')\s+(?:(?:'.self::UNITS.')\s+)?(?!(?:'.self::UNITS.')(?!\p{L}))\p{L})/iu', trim($part)) ?: [] as $piece) {
                array_push($items, ...self::apart($piece, $isKnown));
            }
        }

        return array_values(array_filter($items, fn (array $item): bool => $item['label'] !== ''));
    }

    /**
     * @param  callable(string): bool  $isKnown
     * @return list<array{label: string, quantity: ?string}>
     */
    private static function apart(string $piece, callable $isKnown): array
    {
        $quantity = null;

        // "Cola 2 Liter"
        if (preg_match('/^(\p{L}.*?)\s+(\d+(?:[.,]\d+)?\s+(?:'.self::UNITS.'))$/iu', trim($piece), $match)) {
            $items = self::apart($match[1], $isKnown);
            $items[array_key_last($items)]['quantity'] = $match[2];

            return $items;
        }

        if (preg_match('/^(\d+(?:[.,]\d+)?|'.implode('|', array_reverse(array_keys(self::NUMBERS))).')\s+(?:('.self::UNITS.')\s+)?(.+)$/iu', trim($piece), $match)) {
            $number = is_numeric($match[1][0]) ? $match[1] : (string) self::number($match[1]);
            // "eine Gurke" is just a cucumber, "eine Packung Butter" is an amount.
            $quantity = $match[2] === '' && ! is_numeric($match[1][0]) && $number === '1' ? null : trim($number.' '.$match[2]);
            $piece = $match[3];
        }

        $words = preg_split('/\s+/u', trim($piece), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $labels = [];
        $held = [];

        // "Reis mit Gemüse" is one thing, and so is a name with nothing known in it ("Nivea Soft").
        if (preg_grep('/^(?:mit|ohne|für|aus|in|zum|zur|vom|von|oder)$/iu', $words) === []) {
            foreach ($words as $word) {
                $isNoun = (bool) preg_match('/^\p{Lu}/u', $word);

                if ($labels !== [] && $held === [] && ! $isNoun && ! self::isFollowedByNoun($words, $word)) {
                    $labels[array_key_last($labels)] .= ' '.$word;

                    continue;
                }

                $held[] = $word;

                if ($isNoun && $isKnown($word)) {
                    $labels[] = implode(' ', $held);
                    $held = [];
                }
            }
        }

        if ($labels === []) {
            $labels = [implode(' ', $words)];
        } elseif ($held !== []) {
            $labels[] = implode(' ', $held);
        }

        return array_map(fn (string $label, int $index): array => ['label' => mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1), 'quantity' => $index === 0 ? $quantity : null], $labels, array_keys($labels));
    }

    /**
     * @param  list<string>  $words
     */
    private static function isFollowedByNoun(array $words, string $word): bool
    {
        $index = array_search($word, $words, true);

        return $index !== false && array_filter(array_slice($words, $index + 1), fn (string $next): bool => (bool) preg_match('/^\p{Lu}/u', $next)) !== [];
    }

    private static function number(string $text): int
    {
        return self::NUMBERS[mb_strtolower($text)] ?? (int) $text;
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text), " \t\n\r.!?");
    }
}
