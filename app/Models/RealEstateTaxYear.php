<?php

namespace App\Models;

use App\Support\RealEstate\FiledYear;
use App\Support\RealEstate\TaxEntries;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Figures of a let property for one tax year the app cannot know ({@see TaxEntries}).
 *
 * @property int $year
 * @property ?array<string, float> $entries
 * @property ?array{values: array<string, float>, result: float} $filed see {@see FiledYear}
 * @property ?Carbon $filed_on
 * @property ?array<string, float> $compared figures of another tax program by line
 */
#[Fillable(['real_estate_id', 'year', 'entries', 'filed', 'filed_on', 'compared'])]
class RealEstateTaxYear extends Model
{
    protected function casts(): array
    {
        return ['year' => 'integer', 'entries' => 'array', 'filed' => 'array', 'compared' => 'array', 'filed_on' => 'date'];
    }
}
