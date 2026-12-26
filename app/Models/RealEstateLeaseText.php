<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An own clause of the lease or an annex to it (App\Support\RealEstate\LeaseTexts).
 */
#[Fillable(['real_estate_id', 'kind', 'title', 'body', 'position'])]
class RealEstateLeaseText extends Model
{
    public const CLAUSE = 'clause';

    public const ANNEX = 'annex';

    public const KINDS = [self::CLAUSE, self::ANNEX];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
