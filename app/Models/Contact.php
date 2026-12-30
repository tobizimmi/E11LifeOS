<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLinks;
use App\Models\Concerns\IsLinkTarget;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A person that matters to the household: birthday and anniversary with reminder, contact details,
 * notes and gift ideas.
 *
 * @property int $id
 * @property int $household_id
 * @property ?int $created_by
 * @property string $visibility
 * @property string $name
 * @property ?string $relation
 * @property ?string $circle
 * @property ?Carbon $birthday
 * @property bool $birth_year_known
 * @property ?Carbon $anniversary
 * @property ?string $anniversary_label
 * @property ?string $phone
 * @property ?list<array{label: string, value: string}> $more_phones
 * @property ?string $email
 * @property ?list<array{label: string, value: string}> $more_emails
 * @property ?string $address
 * @property ?string $notes
 * @property int $remind_days
 * @property ?int $keep_in_touch_days
 * @property bool $call_hint
 * @property ?Carbon $last_contact_on
 * @property ?array<string, mixed> $phone_copy what last came from the contacts of the iPhone (ContactSync)
 */
#[Fillable([
    'household_id', 'created_by', 'visibility', 'name', 'relation', 'birthday', 'birth_year_known', 'anniversary', 'anniversary_label',
    'phone', 'more_phones', 'email', 'more_emails', 'circle', 'address', 'notes', 'remind_days', 'keep_in_touch_days', 'call_hint', 'last_contact_on', 'phone_copy',
])]
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use HasDocumentLinks, HasFactory, IsLinkTarget;

    protected function casts(): array
    {
        return [
            'birthday' => 'date',
            'birth_year_known' => 'boolean',
            'anniversary' => 'date',
            'remind_days' => 'integer',
            'last_contact_on' => 'date',
            'more_phones' => 'array',
            'phone_copy' => 'array',
            'more_emails' => 'array',
            'keep_in_touch_days' => 'integer',
            'call_hint' => 'boolean',
        ];
    }

    /**
     * @return HasMany<GiftIdea, $this>
     */
    public function giftIdeas(): HasMany
    {
        return $this->hasMany(GiftIdea::class)->orderByRaw("case status when 'idea' then 0 when 'bought' then 1 else 2 end")->orderByDesc('id');
    }

    /**
     * @return HasMany<ContactNote, $this>
     */
    public function contactNotes(): HasMany
    {
        return $this->hasMany(ContactNote::class);
    }

    /**
     * @return array<string, string>
     */
    public static function circles(): array
    {
        return ['family' => __('Family'), 'friends' => __('Friends'), 'work' => __('Work'), 'services' => __('Trades & services'), 'other' => __('Other')];
    }

    /**
     * All numbers, the main one first.
     *
     * @return list<array{label: string, value: string}>
     */
    public function phones(): array
    {
        return [...($this->phone ? [['label' => '', 'value' => $this->phone]] : []), ...($this->more_phones ?? [])];
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    public function emails(): array
    {
        return [...($this->email ? [['label' => '', 'value' => $this->email]] : []), ...($this->more_emails ?? [])];
    }

    /**
     * The day by which the member wanted to be in touch again; may be in the past.
     */
    public function touchDueOn(): ?Carbon
    {
        return $this->keep_in_touch_days ? Carbon::parse($this->last_contact_on ?? $this->created_at ?? today())->startOfDay()->addDays($this->keep_in_touch_days) : null;
    }

    /**
     * Shared people of the household and the member's private ones.
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere('created_by', $user->id));
    }

    /**
     * The next time a yearly date comes round (today counts); 29 February falls on 28 February in other years.
     */
    public static function nextOccurrence(Carbon $date, ?Carbon $from = null): Carbon
    {
        $from = ($from ?? today())->copy()->startOfDay();
        $next = self::inYear($date, $from->year);

        return $next->lt($from) ? self::inYear($date, $from->year + 1) : $next;
    }

    private static function inYear(Carbon $date, int $year): Carbon
    {
        return Carbon::create($year, $date->month, min($date->day, Carbon::create($year, $date->month, 1)->daysInMonth));
    }

    public function nextBirthday(): ?Carbon
    {
        return $this->birthday ? self::nextOccurrence($this->birthday) : null;
    }

    /**
     * The age the person turns on their next birthday (null without a known year).
     */
    public function turns(): ?int
    {
        return $this->birthday && $this->birth_year_known ? $this->nextBirthday()->year - $this->birthday->year : null;
    }

    /**
     * How old the person is today (null without a known year).
     */
    public function age(): ?int
    {
        return $this->birthday && $this->birth_year_known ? $this->birthday->age : null;
    }
}
