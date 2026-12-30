<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * What the iPhone shows when somebody rings whose number is stored here: the name, a birthday that is near,
 * and how many points under "do not forget" are open. Never a text: others can read along on that screen,
 * and there is room for a few characters only. Apple only asks for numbers that are not in the contacts of
 * the phone; for those the app puts the hint behind the name there.
 */
class CallerHints
{
    /** Longer names are cut off on the call screen. */
    private const LENGTH = 80;

    /** Days before a birthday from which on it is mentioned, as a date: the text may be a few days old. */
    private const BIRTHDAY_DAYS = 14;

    /**
     * Ascending by number, each number once: that is how iOS wants them.
     *
     * @return list<array{number: string, label: string, hint: string, contact_id: int, name: string}>
     */
    public static function for(User $user, int $householdId): array
    {
        $people = Contact::query()->visibleTo($user, $householdId)->where('call_hint', true)->orderBy('id')->get();
        $points = PersonNotes::openPoints($user, $householdId);
        $rows = [];

        foreach ($people as $person) {
            $hint = self::hint($person, $points[$person->id] ?? 0);

            foreach ($person->phones() as $phone) {
                $number = PhoneNumber::digits($phone['value']);

                if ($number !== null) {
                    $rows[$number] ??= ['number' => $number, 'label' => Str::limit($person->name, self::LENGTH, '…').($hint !== '' ? ' · '.$hint : ''), 'hint' => $hint, 'contact_id' => $person->id, 'name' => $person->name];
                }
            }
        }

        // As numbers, not as text: "4915…" comes after "431…".
        uksort($rows, fn (int|string $a, int|string $b): int => (int) $a <=> (int) $b);

        return array_values($rows);
    }

    /**
     * "🎂 05.01. · 📌 2": short, and nobody who reads along learns what it is about.
     */
    private static function hint(Contact $person, int $points): string
    {
        $birthday = $person->nextBirthday();

        return implode(' · ', array_filter([$birthday?->lte(today()->addDays(self::BIRTHDAY_DAYS)) ? '🎂 '.$birthday->format('d.m.') : null, $points > 0 ? '📌 '.$points : null]));
    }
}
