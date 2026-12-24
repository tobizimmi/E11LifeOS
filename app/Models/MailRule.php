<?php

namespace App\Models;

use App\Enums\MailCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's own rule for new mail: what it looks for, the group it sorts into and what else happens.
 * Own rules win over the automatic sorting.
 *
 * @property int $id
 * @property int $user_id
 * @property ?int $mail_account_id
 * @property string $field
 * @property string $value
 * @property ?MailCategory $category
 * @property ?list<string> $actions
 * @property ?string $forward_to
 * @property int $hits
 */
#[Fillable(['user_id', 'mail_account_id', 'field', 'value', 'category', 'actions', 'forward_to', 'hits'])]
class MailRule extends Model
{
    public const FIELDS = ['sender', 'domain', 'subject', 'attachment'];

    public const ACTIONS = ['todo', 'later', 'unimportant', 'archive', 'task', 'paperless', 'forward'];

    protected function casts(): array
    {
        return ['value' => 'encrypted', 'forward_to' => 'encrypted', 'category' => MailCategory::class, 'actions' => 'array', 'hits' => 'integer'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function matches(MailMessage $message): bool
    {
        $value = mb_strtolower(trim($this->value));
        $address = mb_strtolower(trim((string) $message->from_address));

        if ($value === '' || ($this->mail_account_id !== null && $this->mail_account_id !== $message->mail_account_id)) {
            return false;
        }

        return match ($this->field) {
            'sender' => $address === $value,
            'domain' => str_ends_with($address, '@'.ltrim($value, '@')) || str_ends_with($address, '.'.ltrim($value, '@')),
            'subject' => str_contains(mb_strtolower((string) $message->subject), $value),
            'attachment' => collect($message->attachments_meta ?? [])->contains(fn (array $file): bool => str_contains(mb_strtolower($file['name']), $value)),
            default => false,
        };
    }

    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'sender' => __('Sender is'),
            'domain' => __('Sender is from'),
            'subject' => __('Subject contains'),
            'attachment' => __('Attachment name contains'),
            default => $field,
        };
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'todo' => __('Save as a to-do'),
            'later' => __('Save for later'),
            'unimportant' => __('Sort as unimportant'),
            'archive' => __('Archive at once'),
            'task' => __('Create a task'),
            'paperless' => __('Attachments to Paperless'),
            'forward' => __('Forward'),
            default => $action,
        };
    }
}
