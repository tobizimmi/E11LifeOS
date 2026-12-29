<?php

namespace App\Support\Editing;

/**
 * Two people changed the same text: puts both changes together. What only one of them touched is
 * taken over as it is, line by line and within a line word by word. Where both changed the very same
 * words, both versions stay below each other: nothing is ever dropped.
 */
class TextMerge
{
    /** Above this many comparisons a changed stretch counts as one piece. */
    private const MOST_STEPS = 1_500_000;

    /**
     * @param  string  $base  the text both started from
     */
    public static function merge(string $base, string $mine, string $theirs): string
    {
        if ($mine === $theirs || $theirs === $base) {
            return $mine;
        }

        if ($mine === $base) {
            return $theirs;
        }

        [$base, $mine, $theirs] = array_map(fn (string $text): array => explode("\n", str_replace("\r\n", "\n", $text)), [$base, $mine, $theirs]);

        return implode("\n", self::pieces($base, $mine, $theirs, self::bothLines(...)));
    }

    /**
     * Both changed the same lines: tries word by word, else keeps both.
     *
     * @param  list<string>  $base
     * @param  list<string>  $mine
     * @param  list<string>  $theirs
     * @return list<string>
     */
    private static function bothLines(array $base, array $mine, array $theirs): array
    {
        $clash = false;
        $words = fn (array $lines): array => preg_split('/(?<=\s)|(?=\s)/u', implode("\n", $lines), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($base !== []) {
            $merged = self::pieces($words($base), $words($mine), $words($theirs), function (array $base, array $mine, array $theirs) use (&$clash): array {
                $clash = true;

                return $mine;
            });

            if (! $clash) {
                return explode("\n", implode('', $merged));
            }
        }

        // One of them emptied what the other one wrote on: the writing counts.
        if (trim(implode('', $mine)) === '') {
            return $theirs;
        }

        if (trim(implode('', $theirs)) === '') {
            return $mine;
        }

        // Lines both have in common stand there once.
        return [...$theirs, ...array_values(array_filter($mine, fn (string $line): bool => trim($line) === '' || ! in_array($line, $theirs, true)))];
    }

    /**
     * Walks along the parts all three have in common; in between one, the other or both changed something.
     *
     * @param  list<string>  $base
     * @param  list<string>  $mine
     * @param  list<string>  $theirs
     * @param  callable(list<string>, list<string>, list<string>): list<string>  $both
     * @return list<string>
     */
    private static function pieces(array $base, array $mine, array $theirs, callable $both): array
    {
        $inMine = self::common($base, $mine);
        $inTheirs = self::common($base, $theirs);
        $result = [];
        $b = $m = $t = 0;

        for ($i = 0; $i <= count($base); $i++) {
            $end = $i === count($base);

            if (! $end && ! (isset($inMine[$i], $inTheirs[$i]))) {
                continue;
            }

            [$nextMine, $nextTheirs] = $end ? [count($mine), count($theirs)] : [$inMine[$i], $inTheirs[$i]];
            $was = array_slice($base, $b, $i - $b);
            $own = array_slice($mine, $m, $nextMine - $m);
            $other = array_slice($theirs, $t, $nextTheirs - $t);
            array_push($result, ...match (true) {
                $own === $other, $other === $was => $own,
                $own === $was => $other,
                default => $both($was, $own, $other),
            });

            if (! $end) {
                $result[] = $base[$i];
            }

            [$b, $m, $t] = [$i + 1, $nextMine + 1, $nextTheirs + 1];
        }

        return $result;
    }

    /**
     * The longest common sequence: position in $from => position in $to.
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     * @return array<int, int>
     */
    private static function common(array $from, array $to): array
    {
        $pairs = [];
        $start = 0;
        [$fromEnd, $toEnd] = [count($from), count($to)];

        while ($start < $fromEnd && $start < $toEnd && $from[$start] === $to[$start]) {
            $pairs[$start] = $start;
            $start++;
        }

        while ($fromEnd > $start && $toEnd > $start && $from[$fromEnd - 1] === $to[$toEnd - 1]) {
            $pairs[--$fromEnd] = --$toEnd;
        }

        [$rows, $columns] = [$fromEnd - $start, $toEnd - $start];

        if ($rows === 0 || $columns === 0 || $rows * $columns > self::MOST_STEPS) {
            return $pairs;
        }

        $length = array_fill(0, $rows + 1, null);
        $length[$rows] = array_fill(0, $columns + 1, 0);

        for ($i = $rows - 1; $i >= 0; $i--) {
            $row = array_fill(0, $columns + 1, 0);

            for ($j = $columns - 1; $j >= 0; $j--) {
                $row[$j] = $from[$start + $i] === $to[$start + $j] ? $length[$i + 1][$j + 1] + 1 : max($length[$i + 1][$j], $row[$j + 1]);
            }

            $length[$i] = $row;
        }

        for ($i = $j = 0; $i < $rows && $j < $columns;) {
            if ($from[$start + $i] === $to[$start + $j]) {
                $pairs[$start + $i++] = $start + $j++;
            } elseif ($length[$i + 1][$j] >= $length[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $pairs;
    }
}
