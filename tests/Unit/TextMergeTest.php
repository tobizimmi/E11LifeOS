<?php

namespace Tests\Unit;

use App\Support\Editing\TextMerge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextMergeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function texts(): array
    {
        return [
            'only mine' => ["a\nb", "a\nB", "a\nb", "a\nB"],
            'only theirs' => ["a\nb", "a\nb", "A\nb", "A\nb"],
            'different lines' => ["a\nb\nc", "a1\nb\nc", "a\nb\nc3", "a1\nb\nc3"],
            'both add below' => ["a\n\nz", "a\nmine\n\nz", "a\n\nz\ntheirs", "a\nmine\n\nz\ntheirs"],
            'different words of a line' => ['Der Hund schläft heute', 'Der große Hund schläft heute', 'Der Hund schläft morgen', 'Der große Hund schläft morgen'],
            'the same words' => ['Termin um 8', 'Termin um 9', 'Termin um 10', "Termin um 10\nTermin um 9"],
            'both add at the same place' => ["a\nz", "a\nmine\nz", "a\ntheirs\nz", "a\ntheirs\nmine\nz"],
            'both add the same' => ["a\nz", "a\nneu\nz", "a\nneu\nz", "a\nneu\nz"],
            'one deletes, one adds elsewhere' => ["a\nb\nc", "a\nc", "a\nb\nc\nd", "a\nc\nd"],
            'one empties what the other changed' => ["a\nb", '', "a\nb wichtig", "a\nb wichtig"],
            'an empty beginning' => ['', 'mine', 'theirs', "theirs\nmine"],
        ];
    }

    #[DataProvider('texts')]
    public function test_both_changes_are_kept(string $base, string $mine, string $theirs, string $expected): void
    {
        $this->assertSame($expected, TextMerge::merge($base, $mine, $theirs));
    }

    public function test_no_added_line_is_ever_lost(): void
    {
        mt_srand(7);

        for ($round = 0; $round < 150; $round++) {
            $base = array_map(fn (int $n): string => 'Zeile '.mt_rand(1, 9), range(1, 12));
            [$mine, $theirs] = [$base, $base];

            for ($n = 0; $n < 4; $n++) {
                array_splice($mine, mt_rand(0, count($mine)), 0, ["mine $round $n"]);
                array_splice($theirs, mt_rand(0, count($theirs)), 0, ["theirs $round $n"]);
            }

            $merged = explode("\n", TextMerge::merge(implode("\n", $base), implode("\n", $mine), implode("\n", $theirs)));
            $this->assertSame([], array_diff([...$mine, ...$theirs], $merged));
        }
    }

    public function test_long_texts_are_joined_quickly(): void
    {
        $base = array_map(fn (int $n): string => "Zeile $n mit etwas Text", range(1, 3000));
        [$mine, $theirs] = [$base, $base];
        $mine[10] = 'mine';
        $theirs[2900] = 'theirs';
        $started = microtime(true);
        $merged = explode("\n", TextMerge::merge(implode("\n", $base), implode("\n", $mine), implode("\n", $theirs)));

        $this->assertSame(['mine', 'theirs'], [$merged[10], $merged[2900]]);
        $this->assertLessThan(2, microtime(true) - $started);
    }
}
