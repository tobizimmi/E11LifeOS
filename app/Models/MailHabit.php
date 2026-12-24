<?php

namespace App\Models;

use App\Enums\MailMark;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * How often in a row a member marked the mails of a sender the same way.
 *
 * @property int $id
 * @property int $user_id
 * @property string $sender_hash
 * @property MailMark $mark
 * @property int $times
 */
#[Fillable(['user_id', 'sender_hash', 'mark', 'times'])]
class MailHabit extends Model
{
    protected function casts(): array
    {
        return ['mark' => MailMark::class, 'times' => 'integer'];
    }
}
