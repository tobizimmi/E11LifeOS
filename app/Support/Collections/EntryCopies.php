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
     * @return list<array{id: string, name: string, title: string, values: array<int|string, mixed>, tags: list<string>, body: string}>
     */
    public static function templates(Collection $collection): array
    {
        $templates = [];

        foreach ($collection->entry_templates ?? [] as $template) {
            if (is_array($template) && isset($template['id'], $template['name'])) {
                $templates[] = [
                    'id' => (string) $template['id'], 'name' => (string) $template['name'], 'title' => (string) ($template['title'] ?? ''),
                    'values' => (array) ($template['values'] ?? []), 'tags' => array_values((array) ($template['tags'] ?? [])), 'body' => (string) ($template['body'] ?? ''),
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
        $kept = array_values(array_filter(self::templates($collection), fn (array $template): bool => mb_strtolower($template['name']) !== mb_strtolower($name)));
        $kept[] = ['id' => Str::lower(Str::random(8)), 'name' => $name, 'title' => $entry->title, 'values' => self::values($entry), 'tags' => $entry->tags->pluck('name')->all(), 'body' => self::unticked($entry->body())];

        $collection->update(['entry_templates' => array_slice($kept, -self::MAX_TEMPLATES)]);
    }

    public static function deleteTemplate(Collection $collection, string $id): void
    {
        $collection->update(['entry_templates' => array_values(array_filter(self::templates($collection), fn (array $template): bool => $template['id'] !== $id)) ?: null]);
    }
}
