<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\User;

/**
 * Keeps people in step with the contacts of the member's iPhone. By itself only in this direction; what
 * was changed here is offered for the phone ({@see ahead()}) and written there by the app after a yes. Three states are
 * compared: what last came from the phone (`phone_copy`), what stands here, and what the phone says now.
 * What nobody touched here follows the phone; what was changed on both sides is asked about. An empty field
 * on the phone never empties one here, and notes, points and gift ideas are not part of it at all.
 *
 * @phpstan-type Line array{label: string, value: string}
 * @phpstan-type Change array{field: string, here: string, phone: ?string, label: string, sure: bool}
 * @phpstan-type Card array{name: string, phones: list<Line>, emails: list<Line>, birthday: ?string, birth_year_known: bool, address: ?string}
 */
class ContactSync
{
    /** Fields that can differ; numbers and addresses for mail are lists and grow together. */
    public const FIELDS = ['name', 'birthday', 'address'];

    /**
     * @param  list<array<string, mixed>>  $cards  with the id of the person here
     * @param  array<int|string, array<string, string>>  $answers  person => field => "here" or "phone"
     * @return array{updated: list<string>, different: list<array{id: int, name: string, field: string, here: string, phone: string}>, ahead: list<array{id: int, name: string, changes: list<Change>}>}
     */
    public static function take(User $user, int $householdId, array $cards, array $answers = []): array
    {
        $result = ['updated' => [], 'different' => [], 'ahead' => []];
        $people = Contact::query()->visibleTo($user, $householdId)->where('created_by', $user->id)->whereIn('id', array_column($cards, 'id'))->get()->keyBy('id');

        foreach ($cards as $row) {
            if (! $person = $people->get((int) $row['id'])) {
                continue;
            }

            $card = self::card($row);
            $before = $person->phone_copy;
            $copy = $card;
            $years = $person->birth_year_known && $card['birth_year_known'];
            $here = ['name' => $person->name, 'birthday' => $person->birthday?->toDateString(), 'address' => $person->address];

            foreach (self::FIELDS as $field) {
                $answer = $answers[$person->id][$field] ?? null;

                if ($card[$field] === null || self::same($field, $card[$field], $here[$field], $years)) {
                    // Gone from the phone, or the same on both sides.
                    $copy[$field] = $card[$field] ?? ($before[$field] ?? null);
                } elseif ($here[$field] === null || $answer === 'phone' || ($before !== null && self::same($field, $before[$field] ?? null, $here[$field], $years))) {
                    $person->fill([$field => $card[$field]] + ($field === 'birthday' ? ['birth_year_known' => $card['birth_year_known']] : []));
                } elseif ($field === 'name' && $answer === null && ($before['name'] ?? null) === null) {
                    // Somebody the member simply calls differently here: neither side follows the other.
                    $copy['name'] = null;
                } elseif ($answer === 'here' || ($before !== null && self::same($field, $before[$field] ?? null, $card[$field], $years))) {
                    // Decided, or only changed here.
                    continue;
                } else {
                    $copy[$field] = $before[$field] ?? null;
                    $result['different'][] = ['id' => $person->id, 'name' => $person->name, 'field' => $field, 'here' => $here[$field], 'phone' => $card[$field]];
                }
            }

            foreach (['phones' => $person->phones(), 'emails' => $person->emails()] as $field => $lines) {
                // Empty on the phone is no news. What was only here when both met first is nothing the member changed.
                $copy[$field] = $card[$field] === [] ? $before[$field] ?? [] : $card[$field];
                $copy['own'][$field] = $before === null ? array_map(fn (array $line): string => self::key($field, $line['value']), self::missing($lines, $card[$field], $field)) : $before['own'][$field] ?? [];
            }

            // Before the lists grow together: what is missing on the phone because of a change here.
            $gone = ['phones' => self::missing($before['phones'] ?? [], $person->phones(), 'phones'), 'emails' => self::missing($before['emails'] ?? [], $person->emails(), 'emails')];

            [$person->phone, $person->more_phones] = self::lines($person->phones(), $before['phones'] ?? [], $card['phones'], fn (string $value): string => self::key('phones', $value));
            [$person->email, $person->more_emails] = self::lines($person->emails(), $before['emails'] ?? [], $card['emails'], fn (string $value): string => self::key('emails', $value));

            if ($person->isDirty()) {
                $result['updated'][] = $person->name;
            }

            // One not decided yet stays an open question also after the first time.
            // A number taken out here stays known until it is gone on the phone too, or was put back there.
            $person->phone_copy = $copy;
            $person->save();

            $changes = array_values(array_filter(self::ahead($person, $card, $gone), fn (array $change): bool => $change['sure']));

            if ($changes !== []) {
                $result['ahead'][] = ['id' => $person->id, 'name' => $person->name, 'changes' => $changes];
            }
        }

        return $result;
    }

    /**
     * What would change on the phone if it followed what stands here. `sure` is what the member changed here
     * since the last time; the rest only differs and is offered when they ask for it. Nothing here never
     * empties something there.
     *
     * @param  Card  $card
     * @param  ?array{phones: list<Line>, emails: list<Line>}  $gone  taken out here
     * @return list<Change>
     */
    public static function ahead(Contact $person, array $card, ?array $gone = null): array
    {
        $before = $person->phone_copy;
        $years = $person->birth_year_known && $card['birth_year_known'];
        $changes = [];

        foreach (['name' => $person->name, 'birthday' => $person->birthday?->toDateString(), 'address' => $person->address] as $field => $here) {
            if ($here !== null && ! self::same($field, $here, $card[$field], $years)) {
                $changes[] = ['field' => $field, 'here' => $here, 'phone' => $card[$field], 'label' => '', 'sure' => $before !== null && ($field !== 'name' || ($before['name'] ?? null) !== null) && self::same($field, $before[$field] ?? null, $card[$field], $years)];
            }
        }

        foreach (['phones' => $person->phones(), 'emails' => $person->emails()] as $field => $lines) {
            foreach (self::missing($lines, $card[$field], $field) as $line) {
                // Without area code it may well be the same as a longer one there.
                if ($field !== 'phones' || PhoneNumber::digits($line['value']) !== null) {
                    $changes[] = ['field' => $field, 'here' => $line['value'], 'phone' => null, 'label' => $line['label'], 'sure' => $before !== null && ! in_array(self::key($field, $line['value']), $before['own'][$field] ?? [], true)];
                }
            }

            $taken = $gone[$field] ?? self::missing($before[$field] ?? [], $lines, $field);

            foreach ($card[$field] as $line) {
                if (in_array(self::key($field, $line['value']), array_map(fn (array $row): string => self::key($field, $row['value']), $taken), true)) {
                    $changes[] = ['field' => 'remove_'.$field, 'here' => '', 'phone' => $line['value'], 'label' => $line['label'], 'sure' => true];
                }
            }
        }

        return $changes;
    }

    /**
     * Lines whose number or address the others do not have.
     *
     * @param  list<Line>  $lines
     * @param  list<Line>  $others
     * @return list<Line>
     */
    private static function missing(array $lines, array $others, string $field): array
    {
        $known = array_map(fn (array $line): string => self::key($field, $line['value']), $others);

        return array_values(array_filter($lines, fn (array $line): bool => ! in_array(self::key($field, $line['value']), $known, true)));
    }

    private static function key(string $field, string $value): string
    {
        return $field === 'emails' ? mb_strtolower(trim($value)) : (PhoneNumber::digits($value) ?? (string) preg_replace('/\D/', '', $value));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return Card
     */
    public static function card(array $row): array
    {
        return [
            'name' => trim((string) $row['name']), 'phones' => ContactImport::values($row['phones'] ?? []), 'emails' => ContactImport::values($row['emails'] ?? []),
            'birthday' => $row['birthday'] ?? null, 'birth_year_known' => (bool) ($row['birth_year_known'] ?? true), 'address' => trim((string) ($row['address'] ?? '')) ?: null,
        ];
    }

    /**
     * Written differently is not different: commas and line breaks of an address, and a birthday whose year
     * one side does not know.
     */
    private static function same(string $field, ?string $one, ?string $other, bool $yearsKnown = true): bool
    {
        if ($field === 'birthday' && ! $yearsKnown && $one !== null && $other !== null) {
            return substr($one, 5) === substr($other, 5);
        }

        $plain = fn (?string $text): string => trim((string) preg_replace('/[\s,]+/', ' ', (string) $text));

        return $plain($one) === $plain($other);
    }

    /**
     * New ones come along, ones that came from the phone and are gone there go, own ones stay.
     *
     * @param  list<Line>  $here
     * @param  list<Line>  $before
     * @param  list<Line>  $phone
     * @param  callable(string): string  $key
     * @return array{0: ?string, 1: ?list<Line>}
     */
    private static function lines(array $here, array $before, array $phone, callable $key): array
    {
        $index = fn (array $lines): array => array_combine(array_map(fn (array $line): string => '#'.$key($line['value']), $lines), $lines);
        [$known, $new] = [$index($before), $index($phone)];
        $lines = [];

        foreach ($index($here) as $id => $line) {
            // An empty card says nothing about numbers here.
            if (isset($known[$id]) && ! isset($new[$id]) && $phone !== []) {
                continue;
            }

            $lines[$id] = isset($new[$id]) && ($line['label'] === '' || $line['label'] === ($known[$id]['label'] ?? null)) ? ['label' => $new[$id]['label'], 'value' => $line['value']] : $line;
        }

        foreach ($new as $id => $line) {
            // Taken out here on purpose: then it does not come back with every sync.
            if (! isset($known[$id])) {
                $lines[$id] ??= $line;
            }
        }

        $lines = array_values($lines);

        // The first one has no label here.
        return [$lines[0]['value'] ?? null, array_slice($lines, 1) ?: null];
    }
}
