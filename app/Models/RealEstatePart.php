<?php

namespace App\Models;

use App\Support\RealEstate\BuildingParts;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A part of the building with the year it was put in and how long it usually lasts ({@see BuildingParts}).
 *
 * @property int $built_year
 * @property int $lifetime
 * @property ?float $cost
 */
#[Fillable(['real_estate_id', 'name', 'built_year', 'lifetime', 'cost', 'notes'])]
class RealEstatePart extends Model
{
    protected function casts(): array
    {
        return ['built_year' => 'integer', 'lifetime' => 'integer', 'cost' => 'float'];
    }

    public function dueYear(): int
    {
        return $this->built_year + $this->lifetime;
    }
}
