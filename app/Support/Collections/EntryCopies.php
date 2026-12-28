<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copies of entries: a duplicate, or a template that new entries start from. Files stay with the
 * original. Templates are kept in collections.entry_templates.
 */
class EntryCopies
{
    private const MAX_TEMPLATES = 30;

    /**
     * A second entry with the same fields, notes and tags; entries below come along.
     */
    public static function duplicate(Item $entry, User $user): Item
    {
        return DB::transaction(fn (): Item => self::copy($entry, $user, $entry->parent_id, __(':title (copy)', ['title' => mb_substr($entry->title, 0, 240)]), 0));
    }

    private static function copy(Item $entry, User $user, ?int $parentId, string $title, int $depth): Item
    {
        $isTask = $entry->type === Item::TYPE_TODO;
        $copy = new Item([
            'household_id' => $entry->household_id,
            'collection_id' => $entry->collection_id,
            'parent_id' => $parentId,
            'space_id' => $entry->space_id,
            'type' => $entry->type,
            'visibility' => $entry->visibility,
            'title' => $title,
            'icon' => $entry->icon,
            'content' => ['body' => $isTask ? self::unticked($entry->body()) : $entry->body()],
            'properties' => self::values($entry) ?: null,
            'created_by' => $user->id,
            'position' => (int) Item::where('collection_id', $entry->collection_id)->max('position') + 1,
        ]);
        $copy->save();
        $copy->syncTagNames($entry->tags->pluck('name')->all());

        if ($depth < 10) {
            foreach (Item::query()->forHousehold($entry->household_id)->visibleTo($user)->where('collection_id', $entry->collection_id)->where('parent_id', $entry->id)->orderBy('position')->orderBy('id')->get() as $child) {
                self::copy($child, $user, $copy->id, $child->title, $depth + 1);
            }
        }

        return $copy;
    }

    /**
     * The values worth copying: no files, and tasks start open again.
     *
     * @return array<int|string, mixed>
     */
    private static function values(Item $entry): array
    {
        $values = $entry->properties ?? [];

        foreach (CollectionProperty::where('collection_id', $entry->collection_id)->get() as $property) {
            if ($property->isFiles() || $property->isComputed() || $property->system_key === 'status') {
                unset($values[$property->id]);
            }
        }

        return $values;
    }

    private static function unticked(string $body): string
    {
        return (string) preg_replace('/^(\s*[-*+]\s+)\[[xX]\]/m', '$1[ ]', $body);
    }

    /**
     * @return list<array{id: string, name: string, title: string, values: array<int|string, mixed>, tags: list<string>, body: string, standard: bool, repeat: string, next: string, anchor: int, by: int}>
     */
    public static function templates(Collection $collection): array
    {
        $templates = [];

        foreach ($collection->entry_templates ?? [] as $template) {
            if (is_array($template) && isset($template['id'], $template['name'])) {
                $templates[] = [
                    'id' => (string) $template['id'], 'name' => (string) $template['name'], 'title' => (string) ($template['title'] ?? ''),
                    'values' => (array) ($template['values'] ?? []), 'tags' => array_values((array) ($template['tags'] ?? [])), 'body' => (string) ($template['body'] ?? ''),
                    // New entries begin with it, and it can add its entry by itself (EntryRepeats).
                    'standard' => ($template['standard'] ?? false) === true, 'repeat' => (string) ($template['repeat'] ?? ''), 'next' => (string) ($template['next'] ?? ''), 'anchor' => (int) ($template['anchor'] ?? 0), 'by' => (int) ($template['by'] ?? 0),
                ];
            }
        }

        return $templates;
    }

    /**
     * Keeps an entry as a template. The same name replaces the older one.
     */
    public static function saveTemplate(Collection $collection, Item $entry, string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);
        $all = self::templates($collection);
        $kept = array_values(array_filter($all, fn (array $template): bool => mb_strtolower($template['name']) !== mb_strtolower($name)));
        $older = array_values(array_udiff($all, $kept, fn (array $a, array $b): int => $a['id'] <=> $b['id']))[0] ?? [];
        // The new one keeps being the usual one and coming again.
        $kept[] = array_intersect_key($older, array_flip(['id', 'standard', 'repeat', 'next', 'anchor', 'by'])) + ['id' => Str::lower(Str::random(8)), 'name' => $name, 'title' => $entry->title, 'values' => self::values($entry), 'tags' => $entry->tags->pluck('name')->all(), 'body' => self::unticked($entry->body())];

        $collection->update(['entry_templates' => array_slice($kept, -self::MAX_TEMPLATES)]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public static function changeTemplate(Collection $collection, string $id, array $changes): bool
    {
        $templates = self::templates($collection);

        if (! in_array($id, array_column($templates, 'id'), true)) {
            return false;
        }

        $collection->update(['entry_templates' => array_map(fn (array $template): array => $template['id'] === $id ? [...$template, ...$changes] : $template, $templates)]);

        return true;
    }

    /**
     * New entries begin with this template; none when it was the one before.
     */
    public static function toggleStandard(Collection $collection, string $id): void
    {
        $collection->update(['entry_templates' => array_map(fn (array $template): array => ['standard' => $template['id'] === $id && ! $template['standard']] + $template, self::templates($collection)) ?: null]);
    }

    public static function deleteTemplate(Collection $collection, string $id): void
    {
        $collection->update(['entry_templates' => array_values(array_filter(self::templates($collection), fn (array $template): bool => $template['id'] !== $id)) ?: null]);
    }
}
