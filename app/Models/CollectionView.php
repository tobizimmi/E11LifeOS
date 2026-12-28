<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved view of a collection, shared with everyone who can see the collection.
 *
 * @property array<string, mixed> $settings
 */
#[Fillable(['collection_id', 'created_by', 'name', 'settings', 'position'])]
class CollectionView extends Model
{
    /**
     * Component properties a view stores and restores.
     */
    public const SETTINGS = ['viewMode', 'search', 'tag', 'sort', 'direction', 'moreSorts', 'groupBy', 'hideDone', 'calendarRange', 'dateBy', 'endDateBy', 'dependsBy', 'filters', 'filterMatch', 'filterGroups', 'hiddenProperties', 'chart'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    /**
     * The views of a collection as the app reads them.
     *
     * @return list<array{id: int, name: string, settings: object}>
     */
    public static function listOf(int $collectionId): array
    {
        return array_values(self::query()->where('collection_id', $collectionId)->orderBy('position')->orderBy('id')->get()
            ->map(fn (CollectionView $view): array => ['id' => $view->id, 'name' => $view->name, 'settings' => (object) $view->settings])->all());
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }
}
