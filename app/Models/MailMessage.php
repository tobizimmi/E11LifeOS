<?php

namespace App\Models;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use Database\Factories\MailMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A mail synced from a {@see MailAccount}'s IMAP folder. Headers and bodies are kept encrypted so
 * they can be read and reused inside the tool; attachments stay on the server and are fetched on
 * demand by their UID when the member takes one over.
 *
 * @property int $id
 * @property int $mail_account_id
 * @property string $folder
 * @property ?MailCategory $category
 * @property ?string $category_reason
 * @property ?MailMark $mark
 * @property ?Carbon $marked_at
 * @property ?int $task_id
 * @property-read ?Item $task
 * @property ?string $sender_hash
 * @property ?Carbon $snoozed_until
 * @property ?Carbon $woken_at
 * @property int $uid
 * @property ?string $message_id
 * @property ?string $in_reply_to
 * @property ?string $references_ids
 * @property ?string $thread_key
 * @property ?string $from_address
 * @property ?string $from_name
 * @property ?string $to_addresses
 * @property ?string $subject
 * @property ?string $body_text
 * @property ?string $body_html
 * @property ?Carbon $date
 * @property int $size
 * @property bool $is_read
 * @property bool $is_flagged
 * @property bool $has_attachments
 * @property ?array<int, array{name: string, mime: string, size: int}> $attachments_meta
 * @property ?string $unsubscribe
 * @property ?string $processed_as
 */
#[Fillable(['mail_account_id', 'folder', 'category', 'category_reason', 'mark', 'marked_at', 'task_id', 'sender_hash', 'snoozed_until', 'woken_at', 'uid', 'message_id', 'in_reply_to', 'references_ids', 'thread_key', 'from_address', 'from_name', 'to_addresses', 'subject', 'body_text', 'body_html', 'date', 'size', 'is_read', 'is_flagged', 'has_attachments', 'attachments_meta', 'unsubscribe', 'processed_as'])]
class MailMessage extends Model
{
    /** @use HasFactory<MailMessageFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'uid' => 'integer',
            'category' => MailCategory::class,
            'mark' => MailMark::class,
            'marked_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'woken_at' => 'datetime',
            'from_address' => 'encrypted',
            'from_name' => 'encrypted',
            'to_addresses' => 'encrypted',
            'subject' => 'encrypted',
            'body_text' => 'encrypted',
            'body_html' => 'encrypted',
            'date' => 'datetime',
            'size' => 'integer',
            'is_read' => 'boolean',
            'is_flagged' => 'boolean',
            'has_attachments' => 'boolean',
            'attachments_meta' => 'encrypted:array',
            'unsubscribe' => 'encrypted',
        ];
    }

    /**
     * The unsubscribe target for a mailing-list mail (RFC 2369 List-Unsubscribe): a https URL if one
     * is offered, otherwise a mailto link. Null when the mail is not from a list.
     */
    public function unsubscribeUrl(): ?string
    {
        $header = trim((string) $this->unsubscribe);

        if ($header === '') {
            return null;
        }

        if (preg_match('/<\s*(https?:\/\/[^>\s]+)\s*>/i', $header, $matches)) {
            return trim($matches[1]);
        }

        if (preg_match('/<\s*(mailto:[^>\s]+)\s*>/i', $header, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Mails of a group without those the member marked; mails that are not sorted yet count as personal.
     *
     * @param  Builder<MailMessage>  $query
     */
    public function scopeInCategory(Builder $query, MailCategory $category): void
    {
        $query->whereNull('mark')->where(fn (Builder $group) => $group->where('category', $category->value)
            ->when($category === MailCategory::Personal, fn (Builder $personal) => $personal->orWhereNull('category')));
    }

    /**
     * Without mails that are put aside for later.
     *
     * @param  Builder<MailMessage>  $query
     */
    public function scopeAwake(Builder $query): void
    {
        $query->where(fn (Builder $awake) => $awake->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    /**
     * @return BelongsTo<MailAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /**
     * The task made from it with "To do".
     *
     * @return BelongsTo<Item, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'task_id');
    }

    public function fromLabel(): string
    {
        return $this->from_name ?: ($this->from_address ?: __('Unknown sender'));
    }

    /**
     * One or two letters for the sender avatar.
     */
    public function senderInitials(): string
    {
        $label = trim($this->fromLabel());
        $parts = preg_split('/[\s@._-]+/u', $label) ?: [];
        $parts = array_values(array_filter($parts, fn (string $part) => $part !== ''));

        if ($parts === []) {
            return '?';
        }

        $first = mb_strtoupper(mb_substr($parts[0], 0, 1));
        $second = count($parts) > 1 ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)) : '';

        return $first.$second;
    }

    /**
     * A short one-line preview of the mail body for the list.
     */
    public function preview(int $limit = 120): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $this->body_text));

        return Str::limit($text, $limit);
    }

    /**
     * An emoji that fits an attachment's content type.
     */
    public function attachmentIcon(string $mime): string
    {
        return match (true) {
            str_starts_with($mime, 'image/') => '🖼️',
            str_starts_with($mime, 'audio/') => '🎵',
            str_starts_with($mime, 'video/') => '🎞️',
            str_contains($mime, 'pdf') => '📕',
            (bool) preg_match('/zip|compressed|rar|7z|tar/', $mime) => '🗜️',
            (bool) preg_match('/word|document/', $mime) => '📄',
            (bool) preg_match('/sheet|excel|csv/', $mime) => '📊',
            default => '📎',
        };
    }

    /**
     * A human-readable file size, e.g. "1.2 MB".
     */
    public function humanSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => number_format($bytes / 1048576, 1).' MB',
            $bytes >= 1024 => number_format($bytes / 1024, 0).' KB',
            default => $bytes.' B',
        };
    }

    /**
     * Leaves the (large, encrypted) mail texts in the database. For everything that handles many mails
     * at once: a few hundred texts exceed the memory of the scheduled commands.
     *
     * @param  Builder<MailMessage>  $query
     */
    public function scopeWithoutBody(Builder $query): void
    {
        $query->select($this->qualifyColumns(['id', ...array_values(array_diff($this->getFillable(), ['body_text', 'body_html'])), 'created_at', 'updated_at']));
    }

    /**
     * The member's own messages (through the account they belong to).
     *
     * @param  Builder<MailMessage>  $query
     */
    public function scopeForUser(Builder $query, User $user, int $householdId): void
    {
        $query->whereHas('account', fn (Builder $account) => $account->where('user_id', $user->id)->where('household_id', $householdId));
    }
}
