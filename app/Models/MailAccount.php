<?php

namespace App\Models;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Support\Mail\MailSync;
use Database\Factories\MailAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A personal IMAP/SMTP mail account of a single member (private, never shared in the household).
 * Proton Mail is reached through a Proton Bridge running on a reachable host; every other provider
 * is a plain IMAP server. Credentials are stored encrypted.
 *
 * @property int $id
 * @property int $user_id
 * @property int $household_id
 * @property string $label
 * @property ?string $color
 * @property string $provider
 * @property string $imap_host
 * @property int $imap_port
 * @property string $imap_encryption
 * @property ?string $smtp_host
 * @property ?int $smtp_port
 * @property ?string $smtp_encryption
 * @property bool $validate_cert
 * @property string $username
 * @property string $password
 * @property bool $active
 * @property bool $notify_new_mail
 * @property ?int $uid_validity
 * @property ?array<string, int> $folder_uidvalidity
 * @property ?Carbon $last_synced_at
 * @property ?string $last_error
 * @property ?string $signature
 * @property ?string $archive_folder
 * @property string $tidy_mode
 * @property ?array<string, ?int> $tidy_days
 * @property ?list<string> $notify_groups
 */
#[Fillable(['user_id', 'household_id', 'label', 'color', 'provider', 'imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption', 'validate_cert', 'username', 'password', 'active', 'notify_new_mail', 'uid_validity', 'folder_uidvalidity', 'last_synced_at', 'last_error', 'signature', 'archive_folder', 'tidy_mode', 'tidy_days', 'notify_groups'])]
class MailAccount extends Model
{
    /** @use HasFactory<MailAccountFactory> */
    use HasFactory;

    public const PROVIDER_PROTON_BRIDGE = 'proton_bridge';

    public const PROVIDER_GENERIC = 'generic_imap';

    public const PROVIDERS = [self::PROVIDER_GENERIC, self::PROVIDER_PROTON_BRIDGE];

    /** IMAP/SMTP transport security the raw socket client understands. */
    public const ENCRYPTIONS = ['ssl', 'tls', 'none'];

    /** Colours offered for an account; it marks the account's mails in the shared inbox. */
    public const COLORS = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#a855f7', '#ec4899', '#64748b'];

    /** Any colour may be picked, always as #rrggbb (it ends up in a style attribute). */
    public const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/D';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['tidy_mode' => 'suggest'];

    protected static function booted(): void
    {
        // A new account gets a colour the member's other accounts do not use yet.
        static::creating(function (MailAccount $account): void {
            $account->color ??= self::nextColor((int) $account->user_id);
        });
    }

    public static function nextColor(int $userId): string
    {
        $used = self::query()->where('user_id', $userId)->pluck('color')->all();

        return array_values(array_diff(self::COLORS, $used))[0] ?? self::COLORS[count($used) % count(self::COLORS)];
    }

    public function displayColor(): string
    {
        return $this->color !== null && preg_match(self::COLOR_PATTERN, $this->color) ? $this->color : self::COLORS[0];
    }

    protected function casts(): array
    {
        return [
            'imap_port' => 'integer',
            'smtp_port' => 'integer',
            'validate_cert' => 'boolean',
            'username' => 'encrypted',
            'password' => 'encrypted',
            'active' => 'boolean',
            'notify_new_mail' => 'boolean',
            'uid_validity' => 'integer',
            'folder_uidvalidity' => 'array',
            'tidy_days' => 'array',
            'notify_groups' => 'array',
            'last_synced_at' => 'datetime',
            'last_error' => 'encrypted',
            'signature' => 'encrypted',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return HasMany<MailMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class);
    }

    /**
     * Days mails of a group stay in the inbox; null = they are not archived.
     */
    public function tidyDays(MailCategory $category): ?int
    {
        $days = $this->tidy_days ?? [];

        return array_key_exists($category->value, $days) ? $days[$category->value] : $category->defaultDays();
    }

    /**
     * Days until mails marked as unimportant are archived; null = they are not.
     */
    public function unimportantDays(): ?int
    {
        $days = $this->tidy_days ?? [];

        return array_key_exists(MailMark::Unimportant->value, $days) ? $days[MailMark::Unimportant->value] : MailMark::UNIMPORTANT_DAYS;
    }

    /**
     * Groups that send a notification; only personal mail unless chosen otherwise.
     *
     * @return list<string>
     */
    public function notifyGroups(): array
    {
        return $this->notify_groups ?? [MailCategory::Personal->value];
    }

    /**
     * The archive folder on this account's server.
     */
    public function archiveFolder(): string
    {
        return $this->archive_folder ?: MailSync::ARCHIVE;
    }

    public function isProton(): bool
    {
        return $this->provider === self::PROVIDER_PROTON_BRIDGE;
    }

    /**
     * The IMAP connection settings in the shape the Mailbox client expects.
     *
     * @return array{host: string, port: int, encryption: string, validate_cert: bool, username: string, password: string, household_id: int}
     */
    public function imapConfig(): array
    {
        return [
            'host' => $this->imap_host,
            'port' => $this->imap_port,
            'encryption' => $this->imap_encryption,
            'validate_cert' => $this->validate_cert,
            'username' => $this->username,
            'password' => $this->password,
            'household_id' => $this->household_id,
        ];
    }

    /**
     * The member's own accounts.
     *
     * @param  Builder<MailAccount>  $query
     */
    public function scopeForUser(Builder $query, User $user, int $householdId): void
    {
        $query->where('user_id', $user->id)->where('household_id', $householdId);
    }
}
