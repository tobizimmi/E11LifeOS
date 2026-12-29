<?php

namespace App\Support\Pages;

use App\Events\HouseholdItemsChanged;
use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\Import\CollectionImporter;
use App\Support\NoteMarkdown;
use App\Support\PageRevisions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The plain tables of a page (Markdown), and how one becomes a collection standing in the same
 * place: with filters, sorting, sums and formulas. The earlier text stays in the versions of the page.
 *
 * @phpstan-type NoteTable array{key: string, start: int, length: int, head: list<string>, rows: list<list<string>>}
 */
class NoteTables
{
    private const RULE = '/^ {0,3}\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/';

    private const WIDTHS = '/^<!--colwidths:[\d,]*-->\s*$/';

    /** Cells that hold nothing but files of the page. */
    private const FILES_ONLY = '#^(?:\s|<br\s*/?>|!?\[[^\]]*\]\([^)\s]*/attachments/\d+[^)\s]*\))+$#i';

    /** What an empty column will hold, by its name. */
    private const BY_NAME = [
        CollectionProperty::TYPE_TEXT => '/nummer|\bnr\b|code|pin\b|number/iu',
        CollectionProperty::TYPE_IMAGE => '/\b(bild|foto|image|photo|picture)/iu',
        CollectionProperty::TYPE_DATE => '/datum|date\b|gültig|ablauf|fällig|\bbis\b|expir/iu',
        CollectionProperty::TYPE_NUMBER => '/betrag|preis|kosten|summe|wert\b|guthaben|anzahl|menge|amount|price|cost|€/iu',
        CollectionProperty::TYPE_URL => '/\b(link|url|webseite|website)\b/iu',
        CollectionProperty::TYPE_CHECKBOX => '/^(erledigt|eingelöst|bezahlt|gekauft|done|paid)\??$/iu',
    ];

    /**
     * The tables that stand on their own (not in a quote, a list or code), from top to bottom.
     *
     * @return list<NoteTable>
     */
    public static function find(string $markdown): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $markdown) ?: [];
        $tables = [];
        $fence = null;

        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            if (NoteMarkdown::togglesFence($lines[$i], $fence) || $fence !== null) {
                continue;
            }

            $rule = $lines[$i + 1] ?? '';

            if (preg_match('/^ {0,3}[^\s>]/', $lines[$i]) !== 1 || ! str_contains($lines[$i], '|') || ! str_contains($rule, '|') || preg_match(self::RULE, $rule) !== 1) {
                continue;
            }

            $head = self::cells($lines[$i]);

            if (count($head) !== count(self::cells($rule))) {
                continue;
            }

            $end = $i + 2;
            $rows = [];

            while ($end < $count && str_contains($lines[$end], '|') && preg_match('/^ {0,3}[^\s>]/', $lines[$end]) === 1) {
                $cells = self::cells($lines[$end++]);
                $rows[] = array_map(fn (int $at): string => $cells[$at] ?? '', array_keys($head));
            }

            $key = md5((string) json_encode([$head, $rows]));
            $end += preg_match(self::WIDTHS, $lines[$end] ?? '');
            $tables[] = ['key' => $key, 'start' => $i, 'length' => $end - $i, 'head' => $head, 'rows' => $rows];
            $i = $end - 1;
        }

        return $tables;
    }

    /**
     * Puts a collection with the same content in the place of the table.
     *
     * @param  NoteTable  $table  as found in the text of the page just now
     */
    public static function convert(Item $page, array $table, User $user): Collection
    {
        $collection = DB::transaction(function () use ($page, $table, $user): Collection {
            $collection = self::collection($page, $table, $user);
            $lines = preg_split('/\r\n|\n|\r/', $page->body()) ?: [];
            array_splice($lines, $table['start'], $table['length'], [self::embed($collection)]);
            $body = implode("\n", $lines);

            PageRevisions::record($page, $user, (string) $page->title, $body, true);
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);

            return $collection;
        });

        HouseholdItemsChanged::dispatch($collection->household_id, 'collection');

        return $collection;
    }

    public static function embed(Collection $collection): string
    {
        return ':::embed {type="collection" collection="'.$collection->id.'"} :::';
    }

    /**
     * A new collection below the page, as private as the page, with the lines of the table.
     *
     * @param  NoteTable  $table
     */
    public static function collection(Item $page, array $table, User $user): Collection
    {
        return DB::transaction(function () use ($page, $table, $user): Collection {
            $rows = array_values(array_filter($table['rows'], fn (array $row): bool => trim(implode('', $row)) !== ''));
            $names = array_map(fn (string $head, int $at): string => mb_substr(self::plain($head), 0, 100) ?: __('Column :number', ['number' => $at + 1]), $table['head'], array_keys($table['head']));
            // The first column names the entries, unless there is more in it than a name can hold.
            $first = array_column($rows, 0);
            $isName = collect($first)->every(fn (string $cell): bool => ! self::isFiles($cell) && ! str_contains(self::plain($cell), "\n") && mb_strlen(self::plain($cell)) <= 255);

            $collection = Collection::create([
                'household_id' => $page->household_id, 'parent_id' => $page->id, 'name' => mb_substr((string) $page->title, 0, 255), 'icon' => Collection::DEFAULT_ICON, 'title_name' => $isName ? $names[0] : null, 'default_view' => 'table',
                'visibility' => $page->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED, 'created_by' => $user->id,
            ]);
            /** @var array<int, CollectionProperty> $columns */
            $columns = [];

            foreach ($names as $at => $name) {
                if ($at > 0 || ! $isName) {
                    $columns[$at] = CollectionProperty::create(['collection_id' => $collection->id, 'name' => $name, 'position' => $at, ...self::column($table['head'][$at], array_column($rows, $at), $page)]);
                }
            }

            foreach ($rows as $number => $row) {
                $title = Str::squish(self::plain($row[0]));
                $entry = Item::create([
                    'household_id' => $page->household_id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => $collection->entryVisibility(),
                    'title' => match (true) {
                        self::isFiles($row[0]) => __('Entry').' '.($number + 1),
                        $title === '' => __('Untitled'),
                        default => mb_substr($title, 0, 255),
                    },
                    'created_by' => $user->id, 'position' => $number + 1,
                ]);

                foreach ($columns as $at => $property) {
                    $entry->setPropertyValue($property, $property->isFiles() ? self::copyFiles($row[$at], $entry, $page, $user) : CollectionImporter::value($property, self::plain($row[$at])));
                }

                $entry->saveQuietly();
            }

            return $collection;
        });
    }

    /**
     * Kind and look of a column: from what is in it, or from its name while it is empty.
     *
     * @param  list<string>  $cells
     * @return array{type: string, options?: array<string, string>|array{}, layout?: array<string, string>}
     */
    private static function column(string $head, array $cells, Item $page): array
    {
        $cells = array_values(array_filter($cells, fn (string $cell): bool => trim($cell) !== ''));

        if ($cells === []) {
            foreach (self::BY_NAME as $type => $pattern) {
                if (preg_match($pattern, self::plain($head)) === 1) {
                    return ['type' => $type];
                }
            }

            return ['type' => CollectionProperty::TYPE_TEXT];
        }

        if (collect($cells)->every(self::isFiles(...))) {
            $files = self::files(implode(' ', $cells), $page);

            if ($files !== null) {
                return ['type' => $files->every(fn (Attachment $file): bool => $file->isImage()) ? CollectionProperty::TYPE_IMAGE : CollectionProperty::TYPE_FILE];
            }
        }

        $texts = array_map(self::plain(...), $cells);
        $all = fn (string $pattern): bool => collect($texts)->every(fn (string $text): bool => preg_match($pattern, $text) === 1);
        $any = fn (string $pattern): bool => collect($texts)->contains(fn (string $text): bool => preg_match($pattern, $text) === 1);

        if (collect($texts)->contains(fn (string $text): bool => str_contains($text, "\n") || mb_strlen($text) > 1000)) {
            return ['type' => CollectionProperty::TYPE_LONG_TEXT];
        }

        // Voucher, phone and post codes are no amounts: as a number they would lose digits.
        if ($any('/^\+?0\d/') || $any('/^\d{9,}$/') || ($all('/^\d+$/') && preg_match(self::BY_NAME[CollectionProperty::TYPE_TEXT], self::plain($head)) === 1)) {
            return ['type' => CollectionProperty::TYPE_TEXT];
        }

        // Not as a day count from Excel.
        $type = $all('/^\d+$/') ? CollectionProperty::TYPE_NUMBER : CollectionImporter::guessType($texts);

        // Dates and numbers one could not get back exactly stay text.
        if ($type === CollectionProperty::TYPE_NUMBER) {
            [$money, $percent] = [$any('/€/'), $any('/%/')];

            return match (true) {
                $money && $percent => ['type' => CollectionProperty::TYPE_TEXT],
                $money => ['type' => $type, 'options' => ['format' => 'eur'], 'layout' => ['summary' => 'sum']],
                $percent => ['type' => $type, 'options' => ['format' => 'percent']],
                default => ['type' => $type],
            };
        }

        return $type === CollectionProperty::TYPE_SELECT ? ['type' => $type, 'options' => []] : ['type' => $type];
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $line = (string) preg_replace('/^\||(?<!\\\\)\|$/', '', trim($line));
        // A "|" inside [[Page|Name]] or `code` with "\|" does not end the cell.
        $cells = preg_split('/\[\[[^\[\]]*\]\](*SKIP)(*FAIL)|(?<!\\\\)\|/', $line) ?: [];

        return array_map(fn (string $cell): string => trim(str_replace('\|', '|', $cell)), $cells);
    }

    /** The words of a cell without the signs of its look; the address of a link stays. */
    private static function plain(string $cell): string
    {
        $text = (string) preg_replace('#<br\s*/?>#i', "\n", $cell);
        $text = (string) preg_replace('/\{(?:color|size)=[a-z]+\}|\{\/(?:color|size)\}/', '', $text);
        $text = (string) preg_replace_callback('/!?\[([^\[\]]*)\]\((\S+?)\)/', fn (array $match): string => $match[1] === '' || $match[1] === $match[2] ? $match[2] : $match[1].' ('.$match[2].')', $text);
        $text = (string) preg_replace_callback('/\[\[([^\[\]|]+)(?:\|([^\[\]]+))?\]\]/', fn (array $match): string => trim($match[2] ?? $match[1]), $text);
        $text = (string) preg_replace(['/@\[\d+:([^\]]+)\]/u', '/(\*\*|~~|==|`)(.+?)\1/u', '/(?<![\w*])\*([^*\n]+)\*(?![\w*])/u', '/^<(https?:\/\/\S+)>$/'], ['@$1', '$2', '$1', '$1'], $text);
        $text = (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!~<>=])/', '$1', $text);

        return trim(str_replace("\u{00A0}", ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
    }

    private static function isFiles(string $cell): bool
    {
        return preg_match(self::FILES_ONLY, $cell) === 1;
    }

    /**
     * The files a text refers to; null unless all of them belong to the page and are still there.
     *
     * @return ?\Illuminate\Support\Collection<int, Attachment>
     */
    private static function files(string $text, Item $page): ?\Illuminate\Support\Collection
    {
        preg_match_all(Attachment::URL_PATTERN, $text, $matches);
        $ids = array_values(array_unique(array_map('intval', $matches[1])));
        $files = Attachment::query()->where('household_id', $page->household_id)->where('item_id', $page->id)->whereKey($ids)->get()
            ->filter(fn (Attachment $file): bool => Storage::disk(Attachment::DISK)->exists($file->path));

        return $files->count() === count($ids) ? $files->sortBy(fn (Attachment $file) => array_search($file->id, $ids, true))->values()->toBase() : null;
    }

    /**
     * Copies, because the earlier versions of the page still show the originals.
     *
     * @return ?list<int>
     */
    private static function copyFiles(string $cell, Item $entry, Item $page, User $user): ?array
    {
        $ids = [];

        foreach (self::files($cell, $page) ?? [] as $file) {
            $path = 'attachments/'.$entry->household_id.'/'.Str::uuid().'.'.pathinfo($file->path, PATHINFO_EXTENSION);
            abort_unless(Storage::disk(Attachment::DISK)->copy($file->path, $path), 500);
            $ids[] = Attachment::create([
                'household_id' => $entry->household_id, 'item_id' => $entry->id, 'created_by' => $user->id, 'path' => $path,
                'original_name' => $file->original_name, 'mime_type' => $file->mime_type, 'size' => $file->size,
            ])->id;
        }

        return $ids ?: null;
    }
}
