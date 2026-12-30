<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * What the iPhone shows when somebody rings whose number is stored here: the name, a birthday that is
 * near, and the points the member chose for it. Others can read along on that screen, so confidential
 * notes are never part of it. Apple only asks for numbers that are not in the contacts of the phone.
 */
class CallerHints
{
    /** Longer texts are cut off on the call screen. */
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
        $points = ContactNote::query()->visibleTo($user, $householdId)->where('on_call', true)->where('confidential', false)->whereNull('done_at')
            ->orderByDesc('pinned')->orderByDesc('happened_at')->orderByDesc('id')->get()->groupBy('contact_id');
        $rows = [];

        foreach ($people as $person) {
            $hint = self::hint($person, array_values($points->get($person->id)?->map(fn (ContactNote $note): string => (string) $note->body)->all() ?? []));

            foreach ($person->phones() as $phone) {
                $number = PhoneNumber::digits($phone['value']);

                if ($number !== null) {
                    $rows[$number] ??= ['number' => $number, 'label' => Str::limit($person->name.($hint !== '' ? ' · '.$hint : ''), self::LENGTH, '…'), 'hint' => $hint, 'contact_id' => $person->id, 'name' => $person->name];
                }
            }
        }

        // As numbers, not as text: "4915…" comes after "431…".
        uksort($rows, fn (int|string $a, int|string $b): int => (int) $a <=> (int) $b);

        return array_values($rows);
    }

    /**
     * @param  list<string>  $points
     */
    private static function hint(Contact $person, array $points): string
    {
        $birthday = $person->nextBirthday();
        $parts = $birthday && $birthday->lte(today()->addDays(self::BIRTHDAY_DAYS)) ? [__('Birthday on :date', ['date' => $birthday->format('d.m.')])] : [];

        foreach ($points as $point) {
            $parts[] = trim((string) preg_replace('/\s+/', ' ', $point));
        }

        return Str::limit(implode(' · ', array_filter($parts)), self::LENGTH, '…');
    }
}
