<?php

namespace App\Models;

use App\Enums\MailCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A mail that was moved out of its folder (by hand or by the automatic archive), kept for a while so
 * the move can be looked up and undone.
 *
 * @property int $id
 * @property int $mail_account_id
 * @property ?string $message_id
 * @property string $from_folder
 * @property string $to_folder
 * @property ?MailCategory $category
 * @property ?string $sender
 * @property ?string $subject
 * @property ?Carbon $mail_date
 * @property bool $automatic
 * @property ?Carbon $undone_at
 * @property ?Carbon $created_at
 * @property-read MailAccount $account
 */
#[Fillable(['mail_account_id', 'message_id', 'from_folder', 'to_folder', 'category', 'sender', 'subject', 'mail_date', 'automatic', 'undone_at'])]
class MailMove extends Model
{
    /** Days a move stays listed. */
    public const KEEP_DAYS = 90;

    protected function casts(): array
    {
        return ['category' => MailCategory::class, 'sender' => 'encrypted', 'subject' => 'encrypted', 'mail_date' => 'datetime', 'automatic' => 'boolean', 'undone_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<MailAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /**
     * @param  Builder<MailMove>  $query
     */
    public function scopeForUser(Builder $query, User $user, int $householdId): void
    {
        $query->whereHas('account', fn (Builder $account) => $account->where('user_id', $user->id)->where('household_id', $householdId));
    }
}
