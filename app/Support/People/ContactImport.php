<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Takes over people chosen from the contacts of a phone. Somebody who is here already is completed,
 * never overwritten: what differs stays as it is here and is only reported.
 */
class ContactImport
{
    /**
     * @param  list<array{name: string, phones?: list<array{label?: ?string, value: string}>, emails?: list<array{label?: ?string, value: string}>, birthday?: ?string, birth_year_known?: bool, address?: ?string}>  $people
     * @return array{created: list<string>, completed: list<string>, unchanged: list<string>, different: list<array{name: string, field: string, here: string, phone: string}>}
     */
    public static function take(User $user, int $householdId, array $people): array
    {
        $result = ['created' => [], 'completed' => [], 'unchanged' => [], 'different' => []];
        $known = Contact::query()->visibleTo($user, $householdId)->get();

        foreach ($people as $row) {
            $card = ContactSync::card($row);
            $row = ['name' => trim($row['name']), 'phones' => self::values($row['phones'] ?? []), 'emails' => self::values($row['emails'] ?? []), 'birthday' => $row['birthday'] ?? null, 'birth_year_known' => $row['birth_year_known'] ?? true, 'address' => trim((string) ($row['address'] ?? '')) ?: null];
            $person = self::match($known, $row);

            if (! $person) {
                $known->push(Contact::create([
                    'household_id' => $householdId, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'name' => $row['name'],
                    'phone' => $row['phones'][0]['value'] ?? null, 'more_phones' => array_slice($row['phones'], 1) ?: null,
                    'email' => $row['emails'][0]['value'] ?? null, 'more_emails' => array_slice($row['emails'], 1) ?: null,
                    'birthday' => $row['birthday'], 'birth_year_known' => $row['birth_year_known'], 'address' => $row['address'], 'phone_copy' => $card,
                ])->refresh());
                $result['created'][] = $row['name'];

                continue;
            }

            foreach (['birthday' => $person->birthday?->toDateString(), 'address' => $person->address] as $field => $here) {
                if ($row[$field] === null || $row[$field] === $here) {
                    continue;
                }

                if ($here === null) {
                    $person->fill([$field => $row[$field]] + ($field === 'birthday' ? ['birth_year_known' => $row['birth_year_known']] : []));
                } else {
                    $result['different'][] = ['name' => $person->name, 'field' => $field, 'here' => $here, 'phone' => $row[$field]];
                }
            }

            self::add($person, 'phone', 'more_phones', $person->phones(), $row['phones'], fn (string $a, string $b): bool => PhoneNumber::same($a, $b) || preg_replace('/\D/', '', $a) === preg_replace('/\D/', '', $b));
            self::add($person, 'email', 'more_emails', $person->emails(), $row['emails'], fn (string $a, string $b): bool => mb_strtolower($a) === mb_strtolower($b));

            $result[$person->isDirty() ? 'completed' : 'unchanged'][] = $person->name;
            $person->save();
        }

        return $result;
    }

    /**
     * The same number or address, else the same name; two people of one name are nobody's match.
     *
     * @param  Collection<int, Contact>  $known
     * @param  array{name: string, phones: list<array{label: string, value: string}>, emails: list<array{label: string, value: string}>, birthday: ?string, birth_year_known: bool, address: ?string}  $row
     */
    private static function match(Collection $known, array $row): ?Contact
    {
        $named = $known->filter(fn (Contact $person): bool => mb_strtolower($person->name) === mb_strtolower($row['name']));

        if ($named->count() === 1) {
            return $named->first();
        }

        // A family shares a line: the number alone only counts together with a part of the name.
        $first = mb_strtolower(explode(' ', $row['name'])[0]);

        return $known->first(fn (Contact $person): bool => mb_strtolower(explode(' ', $person->name)[0]) === $first && (
            collect($person->phones())->contains(fn (array $mine): bool => collect($row['phones'])->contains(fn (array $new): bool => PhoneNumber::same($mine['value'], $new['value'])))
            || collect($person->emails())->contains(fn (array $mine): bool => collect($row['emails'])->contains(fn (array $new): bool => mb_strtolower($mine['value']) === mb_strtolower($new['value'])))
        ));
    }

    /**
     * @param  list<array{label: string, value: string}>  $here
     * @param  list<array{label: string, value: string}>  $new
     * @param  callable(string, string): bool  $same
     */
    private static function add(Contact $person, string $main, string $more, array $here, array $new, callable $same): void
    {
        foreach ($new as $entry) {
            if (array_filter($here, fn (array $row): bool => $same($row['value'], $entry['value'])) !== []) {
                continue;
            }

            $here[] = $entry;

            if ($person->{$main} === null) {
                $person->{$main} = $entry['value'];
            } else {
                $person->{$more} = [...($person->{$more} ?? []), $entry];
            }
        }
    }

    /**
     * Only what is filled, each value once.
     *
     * @param  array<int, array{label?: ?string, value?: ?string}>  $entries
     * @return list<array{label: string, value: string}>
     */
    public static function values(array $entries): array
    {
        $values = [];

        foreach ($entries as $entry) {
            $value = trim((string) ($entry['value'] ?? ''));

            if ($value !== '') {
                $values[mb_strtolower($value)] ??= ['label' => mb_substr(trim((string) ($entry['label'] ?? '')), 0, 40), 'value' => $value];
            }
        }

        return array_values($values);
    }
}
