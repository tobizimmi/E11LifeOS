<?php

namespace App\Models;

use App\Support\RealEstate\EstateTasks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A task of a property a member has put off ({@see EstateTasks}); an urgent one comes back only then,
 * the others also as soon as they become urgent.
 *
 * @property string $key
 * @property bool $urgent
 * @property Carbon $until
 */
#[Fillable(['real_estate_id', 'user_id', 'key', 'urgent', 'until'])]
class RealEstateSnooze extends Model
{
    protected function casts(): array
    {
        return ['urgent' => 'boolean', 'until' => 'date'];
    }
}
