<?php

namespace App\Models;

use App\Support\RealEstate\TaxEntries;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Figures of a let property for one tax year the app cannot know ({@see TaxEntries}).
 *
 * @property int $year
 * @property ?array<string, float> $entries
 */
#[Fillable(['real_estate_id', 'year', 'entries'])]
class RealEstateTaxYear extends Model
{
    protected function casts(): array
    {
        return ['year' => 'integer', 'entries' => 'array'];
    }
}
