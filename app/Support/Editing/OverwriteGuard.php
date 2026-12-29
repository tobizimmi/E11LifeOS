<?php

namespace App\Support\Editing;

use App\Models\Item;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Keeps two people from overwriting each other: compares what a form started from with what is
 * stored now. A field only the other one changed keeps their value, long texts are put together,
 * and only when both changed the same field the form says so ({@see ChangedMeanwhile}).
 *
 * Forms of the web pages need nothing for it, see {@see WatchesForms}; the app sends what it had
 * loaded as "_known" with its change.
 */
class OverwriteGuard
{
    private const HOURS = 12;

    /** What changes along with everything else and is nobody's input. */
    private const TECHNICAL = ['id', 'created_at', 'updated_at', 'position'];

    /** @var array{form: string, saving: bool}|null the form whose action is running */
    private static ?array $running = null;

    /**
     * Remembers a record as the form starts from it.
     */
    public static function opened(string $form, Model $record): void
    {
        Cache::put(self::key($form, $record), Crypt::encryptString((string) json_encode($record->getAttributes(), JSON_INVALID_UTF8_SUBSTITUTE)), now()->addHours(self::HOURS));
    }

    public static function run(?string $form, bool $saving = false): void
    {
        self::$running = $form === null ? null : ['form' => $form, 'saving' => $saving];
    }

    /**
     * Before a record is saved.
     */
    public static function updating(Model $record): void
    {
        if (self::$running !== null) {
            $known = self::$running['saving'] ? self::known(self::$running['form'], $record) : null;

            if ($known !== null) {
                self::reconcile($record, $known);
            }

            return;
        }

        $request = request();
        $known = $request->is('api/v1/*') && $request->isMethod('PUT') ? $request->input('_known') : null;

        if (is_array($known) && self::isMeant($record, $request->path())) {
            self::reconcileSent($record, $known, $request->all());
        }
    }

    /**
     * After a record was saved the form goes on from there.
     */
    public static function updated(Model $record): void
    {
        if (self::$running !== null && Cache::has(self::key(self::$running['form'], $record))) {
            self::opened(self::$running['form'], $record);
        }
    }

    private static function known(string $form, Model $record): ?Model
    {
        $stored = Cache::get(self::key($form, $record));
        $attributes = is_string($stored) ? json_decode(Crypt::decryptString($stored), true) : null;

        return is_array($attributes) ? (clone $record)->setRawAttributes($attributes) : null;
    }

    private static function reconcile(Model $record, Model $known): void
    {
        $stored = (clone $record)->setRawAttributes($record->getRawOriginal());
        $clashes = [];

        foreach (array_keys($record->getDirty()) as $name) {
            if (in_array($name, self::TECHNICAL, true) || ! array_key_exists($name, $known->getAttributes())) {
                continue;
            }

            [$before, $theirs, $mine] = [$known->getAttribute($name), $stored->getAttribute($name), $record->getAttribute($name)];

            if (self::same($theirs, $before) || self::same($mine, $theirs)) {
                continue;
            }

            if ($record instanceof Item && in_array($name, ['content', 'properties'], true) && is_array($mine)) {
                $clash = false;
                $record->setAttribute($name, self::contents((array) $before, $mine, (array) $theirs, $clash));
                $clashes += $clash ? [$name => null] : [];
            } elseif (self::same($mine, $before)) {
                self::keep($record, $name);
            } elseif (self::isText($before, $mine, $theirs)) {
                $record->setAttribute($name, TextMerge::merge((string) $before, (string) $mine, (string) $theirs));
            } else {
                $clashes[$name] = self::shown($theirs);
            }
        }

        self::stopFor($clashes, fn () => self::opened((string) self::$running['form'], $stored));
    }

    /**
     * The same for the app: it says under the names of the request what it had loaded.
     *
     * @param  array<array-key, mixed>  $known
     * @param  array<array-key, mixed>  $sent
     */
    private static function reconcileSent(Model $record, array $known, array $sent): void
    {
        $stored = (clone $record)->setRawAttributes($record->getRawOriginal());
        $clashes = [];

        foreach (array_keys($record->getDirty()) as $name) {
            if (in_array($name, self::TECHNICAL, true) || ! array_key_exists($name, $known) || ! array_key_exists($name, $sent)) {
                continue;
            }

            [$before, $theirs, $mine] = [$known[$name], $stored->getAttribute($name), $record->getAttribute($name)];

            if (self::same($sent[$name], $before)) {
                self::keep($record, $name);
            } elseif (is_array($before) || is_array($theirs) || self::same($theirs, $before) || self::same($mine, $theirs)) {
                continue;
            } elseif (self::isText($before, $mine, $theirs)) {
                $record->setAttribute($name, TextMerge::merge((string) $before, (string) $mine, (string) $theirs));
            } else {
                $clashes[$name] = self::shown($theirs);
            }
        }

        self::stopFor($clashes);
    }

    /**
     * @param  array<string, ?string>  $clashes
     */
    private static function stopFor(array $clashes, ?\Closure $before = null): void
    {
        if ($clashes !== []) {
            if ($before !== null) {
                $before();
            }

            throw new ChangedMeanwhile($clashes);
        }
    }

    /**
     * The contents of a page or the columns of an entry: key by key, texts line by line.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @return array<string, mixed>
     */
    private static function contents(array $before, array $mine, array $theirs, bool &$clash): array
    {
        $result = [];

        foreach (array_keys($mine + $theirs) as $key) {
            [$was, $own, $other] = [$before[$key] ?? null, $mine[$key] ?? null, $theirs[$key] ?? null];
            $clashes = ! self::same($own, $was) && ! self::same($other, $was) && ! self::same($own, $other);
            $joined = $clashes && ($key === 'body' || self::isText($was, $own, $other));
            $clash = $clash || ($clashes && ! $joined);
            $value = match (true) {
                self::same($own, $was) => $other,
                $joined => TextMerge::merge((string) $was, (string) $own, (string) $other),
                default => $own,
            };

            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private static function keep(Model $record, string $name): void
    {
        $record->setRawAttributes([...$record->getAttributes(), $name => $record->getRawOriginal($name)]);
    }

    /** Longer texts can be put together; a name or a number cannot. */
    private static function isText(mixed ...$values): bool
    {
        $texts = array_filter($values, fn (mixed $value): bool => $value !== null);

        return count(array_filter($texts, is_string(...))) === count($texts)
            && array_any($texts, fn (string $text): bool => mb_strlen($text) > 80 || str_contains($text, "\n"));
    }

    private static function same(mixed $one, mixed $other): bool
    {
        [$one, $other] = [self::plain($one), self::plain($other)];

        if (is_numeric($one) && is_numeric($other)) {
            return abs((float) $one - (float) $other) < 0.000001;
        }

        // A date is sent without the time it is stored with.
        if (is_string($one) && is_string($other) && preg_match('/^\d{4}-\d{2}-\d{2}/', $one) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}/', $other) === 1) {
            $length = min(strlen($one), strlen($other), 16);

            return str_replace('T', ' ', substr($one, 0, $length)) === str_replace('T', ' ', substr($other, 0, $length));
        }

        return $one === $other;
    }

    /** Nothing, an empty text and an empty list are the same; the order of keys does not count. */
    private static function plain(mixed $value): mixed
    {
        $value = match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof BackedEnum => $value->value,
            $value instanceof Collection => $value->all(),
            is_bool($value) => (int) $value,
            is_string($value) => trim(str_replace("\r\n", "\n", $value)),
            default => $value,
        };

        if (is_array($value)) {
            $value = array_map(self::plain(...), $value);

            if (! array_is_list($value)) {
                $value = array_filter($value, fn (mixed $part): bool => $part !== null);
                ksort($value);
            }

            return $value === [] ? null : json_encode($value);
        }

        return $value === '' ? null : $value;
    }

    private static function shown(mixed $value): ?string
    {
        $value = $value instanceof DateTimeInterface ? $value->format('d.m.Y') : self::plain($value);

        return is_scalar($value) && ! str_starts_with((string) $value, '{') && ! str_starts_with((string) $value, '[') ? Str::limit((string) $value, 60) : null;
    }

    /** The record in the address of the request, not one that is changed along with it. */
    private static function isMeant(Model $record, string $path): bool
    {
        return preg_match('/(\d+)(?:\/[a-z-]+)?$/', $path, $match) === 1 && (int) $match[1] === (int) $record->getKey();
    }

    private static function key(string $form, Model $record): string
    {
        return 'editing:'.sha1($form.'|'.$record->getTable().'|'.$record->getKey().'|'.auth()->id());
    }
}
