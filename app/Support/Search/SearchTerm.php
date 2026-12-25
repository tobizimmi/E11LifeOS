<?php

namespace App\Support\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * What was typed into the search: every word has to occur, "two words" in quotes only together,
 * and a word with a minus in front must not occur.
 */
class SearchTerm
{
    private const MAX_PARTS = 6;

    /**
     * @param  list<string>  $needles  lower-case words and phrases that have to occur
     * @param  list<string>  $excluded  lower-case words and phrases that must not occur
     */
    private function __construct(public readonly string $raw, public readonly array $needles, public readonly array $excluded) {}

    public static function parse(string $term): self
    {
        $raw = mb_substr(trim($term), 0, 200);
        $needles = [];
        $excluded = [];
        preg_match_all('/(?<!\S)(-?)(?|["„“]([^"„“”]+)["“”]|(\S+))/u', $raw, $parts, PREG_SET_ORDER);

        foreach ($parts as $part) {
            $text = mb_strtolower(trim($part[2], " \t\"„“”"));

            if ($text === '') {
                continue;
            }

            if ($part[1] === '-') {
                $excluded[] = $text;
            } else {
                $needles[] = $text;
            }
        }

        return new self($raw, array_slice(array_values(array_unique($needles)), 0, self::MAX_PARTS), array_slice(array_values(array_unique($excluded)), 0, self::MAX_PARTS));
    }

    public function tooShort(): bool
    {
        return mb_strlen(implode('', $this->needles)) < 2;
    }

    /**
     * The words without quotes and exclusions, for searches that only know plain words.
     */
    public function plain(): string
    {
        return implode(' ', $this->needles);
    }

    public function matches(string $text): bool
    {
        $text = mb_strtolower($text);

        foreach ($this->needles as $needle) {
            if (! str_contains($text, $needle)) {
                return false;
            }
        }

        return ! $this->hitsExcluded($text);
    }

    public function hitsExcluded(string $text): bool
    {
        $text = mb_strtolower($text);

        foreach ($this->excluded as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Narrows the query: each part in one of the columns, excluded parts in none of them.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns  columns or SQL expressions written in the code, never input
     * @param  (callable(Builder<TModel>, string): mixed)|null  $or  a further place to look in, given the LIKE pattern
     * @return Builder<TModel>
     */
    public function apply(Builder $query, array $columns, ?callable $or = null): Builder
    {
        $anywhere = function (string $needle) use ($columns, $or): callable {
            return function (Builder $query) use ($columns, $or, $needle): void {
                foreach ($columns as $column) {
                    $query->orWhereRaw('LOWER(COALESCE('.$column.", '')) LIKE ? ESCAPE '|'", [self::like($needle)]);
                }

                if ($or !== null) {
                    $or($query, '%'.$needle.'%');
                }
            };
        };

        foreach ($this->needles as $needle) {
            $query->where($anywhere($needle));
        }

        foreach ($this->excluded as $needle) {
            $query->whereNot($anywhere($needle));
        }

        return $query;
    }

    /**
     * LIKE pattern in which % and _ are ordinary characters (needs ESCAPE '|').
     */
    public static function like(string $needle): string
    {
        return '%'.str_replace(['|', '%', '_'], ['||', '|%', '|_'], $needle).'%';
    }

    /**
     * The text with the found parts marked; everything else is escaped.
     */
    public function highlight(string $text): HtmlString
    {
        if ($this->needles === []) {
            return new HtmlString(e($text));
        }

        $pattern = '/('.implode('|', array_map(fn (string $needle): string => preg_quote($needle, '/'), $this->needles)).')/iu';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        return new HtmlString(implode('', array_map(
            fn (string $part, int $index): string => $index % 2 === 1 ? '<mark class="rounded-sm bg-amber-200 text-inherit dark:bg-amber-500/40">'.e($part).'</mark>' : e($part),
            $parts, array_keys($parts),
        )));
    }
}
