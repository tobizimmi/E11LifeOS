<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A co-owner of a property with the share in percent.
 */
#[Fillable(['real_estate_id', 'name', 'address', 'share', 'position'])]
class RealEstateOwner extends Model
{
    protected function casts(): array
    {
        return ['share' => 'float', 'position' => 'integer'];
    }
}
