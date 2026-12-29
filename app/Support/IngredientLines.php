<?php

namespace App\Support;

/**
 * The ingredients of a recipe in one shape. The app sends and once saved them as plain lines
 * ("250 g Mehl"); everything else works with amount, unit and name.
 *
 * @phpstan-type Row array{amount?: string, unit?: string, name: string, isSection?: bool}
 */
class IngredientLines
{
    /**
     * @param  array<int|string, mixed>  $ingredients  rows or lines, also mixed
     * @param  array<int|string, mixed>  $known  The rows before: a line that did not change keeps its row, a heading stays one.
     * @return list<Row>
     */
    public static function rows(array $ingredients, array $known = []): array
    {
        $before = [];

        foreach (array_filter($known, is_array(...)) as $row) {
            $before[self::line($row)] = $row;
        }

        $rows = [];

        foreach ($ingredients as $ingredient) {
            if (is_array($ingredient)) {
                if (is_scalar($ingredient['name'] ?? null) && trim((string) $ingredient['name']) !== '') {
                    $rows[] = $ingredient;
                }

                continue;
            }

            $line = is_scalar($ingredient) ? trim((string) preg_replace('/\s+/u', ' ', (string) $ingredient)) : '';

            if ($line !== '') {
                $rows[] = $before[$line] ?? self::row($line);
            }
        }

        return $rows;
    }

    /**
     * "Für den Teig:" and "# Für den Teig" are headings, all else is an ingredient.
     *
     * @return Row
     */
    private static function row(string $line): array
    {
        if (preg_match('/^#+\s*(.+)$/u', $line, $match) || preg_match('/^(\D+):$/u', $line, $match)) {
            return ['name' => mb_substr(trim($match[1]), 0, 255), 'isSection' => true];
        }

        $row = RecipeImporter::parseIngredient($line);

        // An amount alone is no ingredient: the line stays as it was written.
        return $row['name'] === '' ? ['amount' => '', 'unit' => '', 'name' => mb_substr($line, 0, 255)] : [...$row, 'name' => mb_substr($row['name'], 0, 255)];
    }

    /**
     * A row as the app shows it for editing.
     *
     * @param  array<int|string, mixed>  $row
     */
    private static function line(array $row): string
    {
        $parts = array_filter(array_map(fn (string $key): string => is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '', ['amount', 'unit', 'name']), fn (string $part): bool => $part !== '');

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }
}
