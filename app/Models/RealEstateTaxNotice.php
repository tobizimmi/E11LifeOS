<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the tax office wrote to a member about a year: prepayments and the assessment, each with the
 * rental income it is based on.
 *
 * @property ?Carbon $notice_on
 * @property ?Carbon $objection_on
 */
#[Fillable(['user_id', 'household_id', 'year', 'prepayment', 'prepayment_income', 'notice_on', 'notice_income', 'objection_on', 'under_review'])]
class RealEstateTaxNotice extends Model
{
    protected $attributes = ['under_review' => false];

    protected function casts(): array
    {
        return [
            'year' => 'integer', 'prepayment' => 'float', 'prepayment_income' => 'float', 'notice_on' => 'date',
            'notice_income' => 'float', 'objection_on' => 'date', 'under_review' => 'boolean',
        ];
    }
}
