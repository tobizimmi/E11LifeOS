<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Remembers that a record is an example for practising.
 *
 * @property int $id
 * @property int $user_id
 * @property string $kind
 * @property int $record_id
 */
#[Fillable(['user_id', 'kind', 'record_id'])]
class PracticeRecord extends Model {}
