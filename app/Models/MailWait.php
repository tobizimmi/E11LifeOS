<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sent mail whose answer the member is waiting for. It disappears by itself once an answer arrives.
 *
 * @property int $id
 * @property int $mail_account_id
 * @property string $message_id
 * @property list<string> $recipients
 * @property ?string $subject
 * @property Carbon $sent_at
 * @property Carbon $remind_at
 * @property ?Carbon $reminded_at
 * @property-read MailAccount $account
 */
#[Fillable(['mail_account_id', 'message_id', 'recipients', 'subject', 'sent_at', 'remind_at', 'reminded_at'])]
class MailWait extends Model
{
    protected function casts(): array
    {
        return ['recipients' => 'encrypted:array', 'subject' => 'encrypted', 'sent_at' => 'datetime', 'remind_at' => 'datetime', 'reminded_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<MailAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /**
     * @param  Builder<MailWait>  $query
     */
    public function scopeForUser(Builder $query, User $user, int $householdId): void
    {
        $query->whereHas('account', fn (Builder $account) => $account->where('user_id', $user->id)->where('household_id', $householdId));
    }

    public function isOverdue(): bool
    {
        return $this->remind_at->isPast();
    }

    public function toLabel(): string
    {
        return implode(', ', $this->recipients);
    }
}
