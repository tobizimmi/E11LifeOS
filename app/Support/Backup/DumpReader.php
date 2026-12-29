<?php

namespace App\Support\Backup;

use Generator;
use RuntimeException;

/**
 * Reads single rows out of a backup (ZIP with database.sql, or the database alone as .sql.gz)
 * without loading it into a database.
 */
class DumpReader
{
    public function __construct(private string $path) {}

    public function hasFiles(): bool
    {
        return str_ends_with($this->path, '.zip');
    }

    /**
     * The rows of some tables, one by one.
     *
     * @param  list<string>  $tables
     * @return Generator<int, array{0: string, 1: array<string, mixed>}>
     */
    public function rows(array $tables): Generator
    {
        $source = $this->hasFiles() ? 'zip://'.$this->path.'#database.sql' : 'compress.zlib://'.$this->path;
        $wanted = array_fill_keys($tables, true);
        $sqlite = $this->isSqlite($source);

        foreach ($sqlite ? BackupVerifier::statements($source, true) : $this->lines($source) as $statement) {
            if (preg_match('/^INSERT INTO [`"]([^`"]+)[`"] \(([^)]*)\) VALUES \(/', $statement, $match) === 1 && isset($wanted[$match[1]])) {
                $columns = array_map(fn (string $column): string => trim($column, ' `"'), explode(',', $match[2]));
                $values = self::values($statement, strlen($match[0]), $sqlite);

                if (count($columns) === count($values)) {
                    yield [$match[1], array_combine($columns, $values)];
                }
            }
        }
    }

    /**
     * MySQL escapes line breaks: every row is one line, so most of them need no closer look.
     *
     * @return Generator<int, string>
     */
    private function lines(string $source): Generator
    {
        $handle = $this->open($source);

        try {
            while (($line = fgets($handle)) !== false) {
                if (str_starts_with($line, 'INSERT INTO ')) {
                    yield $line;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function isSqlite(string $source): bool
    {
        $handle = $this->open($source);
        $first = (string) fgets($handle);
        fclose($handle);

        return str_contains($first, ' backup, sqlite,');
    }

    /**
     * @return resource
     */
    private function open(string $source)
    {
        $handle = @fopen($source, 'r');

        return $handle === false ? throw new RuntimeException("Cannot read {$this->path}.") : $handle;
    }

    /**
     * @return list<string|int|float|null>
     */
    private static function values(string $statement, int $at, bool $sqlite): array
    {
        $values = [];
        $length = strlen($statement);

        while ($at < $length && $statement[$at] !== ')') {
            if ($statement[$at] !== "'") {
                $end = $at + strcspn($statement, ',)', $at);
                $plain = trim(substr($statement, $at, $end - $at));
                $values[] = $plain === 'NULL' ? null : (preg_match('/^-?\d+$/', $plain) === 1 ? (int) $plain : (float) $plain);
                $at = $end;
            } else {
                $text = '';

                for ($at++; $at < $length; $at++) {
                    $run = strcspn($statement, $sqlite ? "'" : "'\\", $at);
                    $text .= substr($statement, $at, $run);
                    $at += $run;
                    $char = $statement[$at] ?? '';

                    if ($char === '\\') {
                        $next = $statement[++$at] ?? '';
                        $text .= ['n' => "\n", 'r' => "\r", '0' => "\0", 'Z' => "\x1a", 't' => "\t"][$next] ?? $next;
                    } elseif (($statement[$at + 1] ?? '') === "'") {
                        $text .= "'";
                        $at++;
                    } else {
                        break;
                    }
                }

                $values[] = $text;
                $at++;
            }

            $at += strspn($statement, ', ', $at);
        }

        return $values;
    }
}
