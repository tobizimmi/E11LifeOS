<?php

namespace App\Models;

use Database\Factories\PlaceCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A category for places the household made itself ("Eisdiele", "Spielplatz"), beside the fixed ones.
 * Places keep it as "c{id}" in their category column.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property ?string $icon
 */
#[Fillable(['household_id', 'name', 'icon'])]
class PlaceCategory extends Model
{
    /** @use HasFactory<PlaceCategoryFactory> */
    use HasFactory;

    /** More would no longer fit a choice. */
    public const MAX = 40;

    public function key(): string
    {
        return 'c'.$this->id;
    }
}
