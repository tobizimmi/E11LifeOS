<?php

namespace App\Models;

use App\Support\Security\Vault;
use Database\Factories\ContactNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a member noted about a person: a call, a meeting, or something not to forget (pinned until it is
 * done). The text is encrypted and only the member's own unless shared; a confidential one also needs
 * the protected areas to be open.
 *
 * @property int $id
 * @property int $household_id
 * @property int $contact_id
 * @property int $created_by
 * @property string $visibility
 * @property string $kind
 * @property ?string $direction
 * @property ?string $body
 * @property Carbon $happened_at
 * @property bool $pinned
 * @property bool $on_call
 * @property bool $confidential
 * @property ?Carbon $remind_on
 * @property ?Carbon $done_at
 */
#[Fillable(['household_id', 'contact_id', 'created_by', 'visibility', 'kind', 'direction', 'body', 'happened_at', 'pinned', 'on_call', 'confidential', 'remind_on', 'done_at'])]
class ContactNote extends Model
{
    /** @use HasFactory<ContactNoteFactory> */
    use HasFactory;

    /** Protected area that has to be open for a confidential note. */
    public const AREA = Vault::HEALTH;

    public const NOTE = 'note';

    public const CALL = 'call';

    /** Kinds that count as contact with the person. */
    public const CONTACT_KINDS = [self::CALL, 'meeting', 'message'];

    public const KINDS = [self::NOTE, ...self::CONTACT_KINDS];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'happened_at' => 'datetime',
            'pinned' => 'boolean',
            'on_call' => 'boolean',
            'confidential' => 'boolean',
            'remind_on' => 'date',
            'done_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, array{icon: string, label: string}>
     */
    public static function kinds(): array
    {
        return [
            self::NOTE => ['icon' => '📝', 'label' => __('Note')],
            self::CALL => ['icon' => '📞', 'label' => __('Phone call')],
            'meeting' => ['icon' => '🤝', 'label' => __('Meeting')],
            'message' => ['icon' => '💬', 'label' => __('Message')],
        ];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The member's own notes and the shared ones, of people the member can see.
     *
     * @param  Builder<ContactNote>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere('created_by', $user->id))
            ->whereHas('contact', fn (Builder $query) => $query->visibleTo($user, $householdId));
    }
}
