<?php

namespace App\Support\Collections;

use App\Models\Attachment;
use App\Models\CollectionProperty;
use App\Models\Item;
use Illuminate\Support\Collection as SupportCollection;

/**
 * The picture that stands for an entry in the gallery: the first one of its picture columns, otherwise
 * the first picture attached to it.
 */
class EntryCovers
{
    /**
     * @param  SupportCollection<int, Item>  $entries  that the viewer may see
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return array<int, Attachment> by entry
     */
    public static function of(SupportCollection $entries, SupportCollection $properties): array
    {
        $columns = $properties->filter(fn (CollectionProperty $property): bool => $property->type === CollectionProperty::TYPE_IMAGE);
        $pictures = Attachment::query()->whereIn('item_id', $entries->pluck('id'))->where('mime_type', 'like', 'image/%')->orderBy('id')->get()->groupBy('item_id');
        $covers = [];

        foreach ($entries as $entry) {
            $own = $pictures->get($entry->id);

            if ($own === null) {
                continue;
            }

            $chosen = $columns->flatMap(fn (CollectionProperty $property): array => array_map(intval(...), (array) $entry->propertyValue($property)));
            $cover = $chosen->map(fn (int $id): ?Attachment => $own->firstWhere('id', $id))->filter()->first() ?? $own->first();

            if ($cover instanceof Attachment) {
                $covers[$entry->id] = $cover;
            }
        }

        return $covers;
    }
}
