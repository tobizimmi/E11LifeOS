<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A product the household named itself after scanning it (App\Support\ProductLookup).
 */
#[Fillable(['household_id', 'barcode', 'name', 'quantity'])]
class HouseholdProduct extends Model {}
