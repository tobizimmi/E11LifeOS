<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
use App\Models\Concerns\SharedWithGroups;
use App\Observers\ItemObserver;
use App\Support\Collections\PropertyFormat;
use App\Support\Collections\TitleColumn;
use App\Support\Editing\OverwriteGuard;
use App\Support\Recurrence;
use App\Support\Security\ProtectedCollections;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property ?array<string, mixed> $content
 * @property ?array<int|string, mixed> $properties values by column id, the time of a date under "<id>:time"
 */
#[Fillable(['household_id', 'parent_id', 'collection_id', 'space_id', 'type', 'visibility', 'title', 'icon', 'content', 'properties', 'created_by', 'done', 'completed_at', 'due_time', 'estimate_minutes', 'shopping_list_id', 'start_time', 'end_time', 'reminded_at', 'position'])]
#[ObservedBy(ItemObserver::class)]
class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory, HasShareTokens, SharedWithGroups;

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['public_token'];
    }

    public const TYPE_NOTE = 'note';

    public const TYPE_TODO = 'todo';

    /**
     * Quick-capture entries that have not been sorted into a module yet.
     */
    public const TYPE_INBOX = 'inbox';

    /**
     * Entry of a user-defined collection (tasks keep TYPE_TODO).
     */
    public const TYPE_ENTRY = 'entry';

    /**
     * Shown in front of pages without their own icon.
     */
    public const DEFAULT_PAGE_ICON = '📄';

    public const VISIBILITY_SHARED = 'shared';

    public const VISIBILITY_PRIVATE = 'private';

    /**
     * Matches [[Title]] and [[Title|Label]].
     */
    public const WIKI_LINK_PATTERN = '/\[\[([^\[\]|]+)(?:\|([^\[\]]+))?\]\]/u';

    protected $attributes = [
        'visibility' => self::VISIBILITY_SHARED,
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'properties' => 'array',
            'done' => 'boolean',
            'estimate_minutes' => 'integer',
            'reminded_at' => 'datetime',
            'completed_at' => 'datetime',
            'public_expires_at' => 'datetime',
        ];
    }

    /**
     * Tasks always live in the household's tasks collection, whose "status"
     * property mirrors the done flag (whichever of the two changed wins).
     */
    /** Minutes a task of this name took the last time (see Today\Durations); not stored. */
    public ?int $learnedMinutes = null;

    protected static function booted(): void
    {
        static::saving(function (Item $item) {
            // Numbers and dates in the first column are written the same way, wherever they come from.
            if ($item->type === self::TYPE_ENTRY && $item->collection_id && $item->isDirty('title')) {
                $item->title = TitleColumn::normalize(TitleColumn::typeOf($item->collection_id), (string) $item->title) ?? $item->title;
            }

            if ($item->type !== self::TYPE_TODO) {
                return;
            }

            if (! $item->collection_id) {
                $item->collection_id = Collection::tasksFor($item->household_id)->id;
                $item->unsetRelation('collection');
            }

            $item->syncTaskStatusWithDone();

            if ($item->isDirty('done')) {
                $item->completed_at = $item->done ? now() : null;
            }

            // A new date or time means the reminder is due again.
            if ($item->isDirty('due_time') || $item->dueDate() !== $item->originalDueDate()) {
                $item->reminded_at = null;
            }
        });

        // Embedded files go with the page (one by one, so the stored files are removed too).
        // (No return value: a non-null result would stop the other "deleting" listeners.)
        static::deleting(function (Item $item): void {
            $item->attachments()->get()->each->delete();
            ExternalLink::where('linkable_type', 'item')->where('linkable_id', $item->id)->get()->each->delete();
        });
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ItemActivity::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    private function syncTaskStatusWithDone(): void
    {
        $statusProperty = $this->collection?->systemProperty('status');

        if (! $statusProperty) {
            return;
        }

        $values = $this->properties ?? [];
        $status = $values[$statusProperty->id] ?? null;
        $originalStatus = ($this->exists ? ($this->getOriginal('properties') ?? []) : [])[$statusProperty->id] ?? null;

        if ($status !== null && $status !== $originalStatus) {
            $this->done = $status === Collection::TASK_STATUS_DONE;
        } else {
            if ($this->done) {
                $values[$statusProperty->id] = Collection::TASK_STATUS_DONE;
            } elseif ($status === null || $status === Collection::TASK_STATUS_DONE) {
                $values[$statusProperty->id] = Collection::TASK_STATUS_TODO;
            }

            $this->properties = $values;
        }

        $this->rescheduleIfRepeating($statusProperty);
        $this->syncRepeatAnchorWithManualDueChange();
        $this->countPostponement();
    }

    /**
     * Counts how often a task that was due got a later day, so the app can ask what to do with it.
     * Starts anew once the task is done.
     */
    private function countPostponement(): void
    {
        if ($this->done || $this->rescheduledTo !== null) {
            $this->setPostponed(0);

            return;
        }

        $before = $this->originalDueDate();
        $due = $this->dueDate();

        if ($before !== null && $due !== null && $due > $before && $before <= today()->toDateString() && $due > today()->toDateString()) {
            $this->setPostponed($this->postponed() + 1);
        }
    }

    public function postponed(): int
    {
        return (int) ($this->content['postponed'] ?? 0);
    }

    public function setPostponed(int $times): void
    {
        if ($times === $this->postponed()) {
            return;
        }

        $content = $this->content ?? [];
        unset($content['postponed']);
        $this->content = $times > 0 ? [...$content, 'postponed' => $times] : $content;
    }

    /**
     * A manual due-date edit (drag & drop in the calendar, typing a new date) must move the
     * stored repeat anchor too — otherwise the next automatic reschedule (rescheduleIfRepeating())
     * silently reverts to the day the series was anchored on before, ignoring where the member
     * just moved it to. Skipped when this save IS the automatic reschedule itself
     * ($rescheduledTo set): that path already decided the anchor it wants to keep.
     */
    private function syncRepeatAnchorWithManualDueChange(): void
    {
        if ($this->rescheduledTo !== null) {
            return;
        }

        $dueProperty = $this->collection?->systemProperty('due');
        $repeatProperty = $this->collection?->systemProperty('repeat');

        if (! $dueProperty || ! $repeatProperty || ! $this->propertyValue($repeatProperty)) {
            return;
        }

        $due = $this->propertyValue($dueProperty);
        $originalDue = ($this->exists ? ($this->getOriginal('properties') ?? []) : [])[$dueProperty->id] ?? null;

        if ($due && $due !== $originalDue) {
            $this->setRepeatAnchorDay((int) Carbon::createFromFormat('!Y-m-d', $due)->day);
        }
    }

    /**
     * Set when completing a repeating task moved it to its next due date
     * (the UI tells the user); holds the new date.
     */
    public ?string $rescheduledTo = null;

    /**
     * A repeating task that gets completed is not closed: it moves to its
     * next due date and opens again (one task, not a growing list of copies).
     */
    private function rescheduleIfRepeating(CollectionProperty $statusProperty): void
    {
        $wasDone = $this->exists && (bool) $this->getOriginal('done');

        if (! $this->done || $wasDone) {
            return;
        }

        $repeatProperty = $this->collection->systemProperty('repeat');
        $dueProperty = $this->collection->systemProperty('due');
        $rule = $repeatProperty ? $this->propertyValue($repeatProperty) : null;
        $due = $dueProperty ? $this->propertyValue($dueProperty) : null;

        if (! $rule || ! $due) {
            return;
        }

        $anchorDay = $this->repeatAnchorDay();

        if (! ($next = Recurrence::next($due, $rule, null, $anchorDay))) {
            return;
        }

        // First time this task reschedules: fix the anchor day so a short month in
        // between never permanently shrinks it again (31 Jan → 28 Feb → 31 Mar, not 28 Mar).
        if ($anchorDay === null) {
            $this->setRepeatAnchorDay((int) Carbon::createFromFormat('!Y-m-d', $due)->day);
        }

        $values = $this->properties ?? [];
        $values[$dueProperty->id] = $next;
        $values[$statusProperty->id] = Collection::TASK_STATUS_TODO;

        // Rotation (e.g. cleaning plan): the next member of the list takes over.
        $assigneeProperty = $this->collection->systemProperty('assignee');
        $rotation = $this->rotation();

        if ($assigneeProperty && count($rotation) > 1) {
            $current = array_search((int) ($values[$assigneeProperty->id] ?? 0), $rotation, true);
            $values[$assigneeProperty->id] = $rotation[$current === false ? 0 : ($current + 1) % count($rotation)];
        }

        $this->properties = $values;
        $this->done = false;
        $this->rescheduledTo = $next;
    }

    /**
     * Day of month a monthly/yearly repeat rule anchors to (content.repeat_anchor_day),
     * fixed the first time a repeating task reschedules so it does not drift down to a
     * shorter month's last day over time. Null for items without one yet (older tasks
     * fall back to the current due date's day, as before).
     */
    public function repeatAnchorDay(): ?int
    {
        $day = $this->content['repeat_anchor_day'] ?? null;

        return is_numeric($day) ? (int) $day : null;
    }

    public function setRepeatAnchorDay(int $day): void
    {
        $content = $this->content ?? [];
        $content['repeat_anchor_day'] = $day;
        $this->content = $content;
    }

    /**
     * Members (user ids) a repeating task rotates between, in order (content.rotation).
     *
     * @return list<int>
     */
    public function rotation(): array
    {
        return array_values(array_map('intval', array_filter((array) ($this->content['rotation'] ?? []), 'is_numeric')));
    }

    /**
     * @param  list<int>  $userIds
     */
    public function setRotation(array $userIds): void
    {
        $content = $this->content ?? [];
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        // Stored from the first person on; it only takes effect with two or more.
        if ($userIds !== []) {
            $content['rotation'] = $userIds;
        } else {
            unset($content['rotation']);
        }

        $this->content = $content;
    }

    /**
     * Due date of a task (Y-m-d) from the tasks collection's "due" property.
     */
    public function dueDate(): ?string
    {
        $property = $this->collection?->systemProperty('due');

        return $property ? ($this->propertyValue($property) ?: null) : null;
    }

    private function originalDueDate(): ?string
    {
        $property = $this->collection?->systemProperty('due');

        return $property && $this->exists ? ((($this->getOriginal('properties') ?? [])[$property->id] ?? null) ?: null) : null;
    }

    /**
     * Due date and time together, null without a date or without a time.
     */
    public function dueAt(): ?Carbon
    {
        $date = $this->dueDate();

        return $date && $this->due_time ? Carbon::parse($date.' '.$this->due_time) : null;
    }

    /**
     * Exactly planned: a due date with a start time (and usually an end time) – shown in the calendar.
     */
    public function isScheduled(): bool
    {
        return $this->dueDate() !== null && $this->start_time !== null;
    }

    /**
     * A task the member should still flesh out: neither a rough duration nor a date yet. Used to
     * nudge them into planning it.
     */
    public function needsSchedulingInfo(): bool
    {
        return $this->type === self::TYPE_TODO && ! $this->done && $this->estimate_minutes === null && $this->dueDate() === null;
    }

    /**
     * Human-readable duration estimate, e.g. "1 h 30 min", or null when there is none.
     */
    public function estimateLabel(): ?string
    {
        if ($this->estimate_minutes === null) {
            return null;
        }

        $hours = intdiv($this->estimate_minutes, 60);
        $minutes = $this->estimate_minutes % 60;

        return trim(($hours > 0 ? $hours.' h ' : '').($minutes > 0 ? $minutes.' min' : ($hours > 0 ? '' : '0 min')));
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * @return BelongsTo<Space, $this>
     */
    public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * @param  Builder<Item>  $query
     */
    public function scopeOfType(Builder $query, string $type): void
    {
        $query->where('type', $type);
    }

    /**
     * @param  Builder<Item>  $query
     */
    public function scopeForHousehold(Builder $query, int $householdId): void
    {
        $query->where('items.household_id', $householdId);
    }

    /**
     * Limits tasks to the active beruflich/privat lens: work tasks live in work spaces, everything
     * else (incl. tasks without a space) is personal. Keeps work tasks out of the private view.
     *
     * @param  Builder<Item>  $query
     */
    public function scopeInTaskLens(Builder $query, string $lens, int $householdId): void
    {
        $workSpaceIds = Space::where('household_id', $householdId)->where('context', Space::CONTEXT_WORK)->pluck('id');

        if ($lens === Space::CONTEXT_WORK) {
            $query->whereIn('items.space_id', $workSpaceIds);
        } else {
            $query->where(fn (Builder $inner) => $inner->whereNull('items.space_id')->orWhereNotIn('items.space_id', $workSpaceIds));
        }
    }

    /**
     * Shared items plus the user's own private ones.
     *
     * @param  Builder<Item>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->where('items.visibility', self::VISIBILITY_SHARED)
                ->orWhere('items.created_by', $user->id);
        });

        // Entries of protected collections only while the areas are open.
        if (ProtectedCollections::areClosed($user)) {
            $query->where(fn (Builder $query) => $query->whereNull('items.collection_id')->orWhereNotIn('items.collection_id', Collection::where('protected', true)->select('id')));
        }
    }

    /**
     * Case-insensitive match on title, note body or tag name; with several words
     * every word has to occur somewhere (in any order).
     *
     * @param  Builder<Item>  $query
     */
    public function scopeMatching(Builder $query, string $term): void
    {
        $words = array_slice(preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY), 0, 6) ?: [''];

        foreach ($words as $word) {
            $like = '%'.$word.'%';

            $query->where(function (Builder $query) use ($like) {
                $query->whereRaw('LOWER(items.title) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(JSON_EXTRACT(items.content, '$.body')) LIKE ?", [$like])
                    ->orWhereHas('tags', fn (Builder $tags) => $tags->where('name', 'like', $like));
            });
        }
    }

    public function propertyValue(CollectionProperty|int $property): mixed
    {
        if ($property instanceof CollectionProperty && TitleColumn::is($property)) {
            return TitleColumn::value($this);
        }

        if ($property instanceof CollectionProperty && in_array($property->type, [CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT, CollectionProperty::TYPE_CREATED_BY], true)) {
            return match ($property->type) {
                CollectionProperty::TYPE_CREATED_AT => $this->created_at?->toDateString(),
                CollectionProperty::TYPE_UPDATED_AT => $this->updated_at?->toDateString(),
                default => $this->created_by !== null ? (int) $this->created_by : null,
            };
        }

        $id = $property instanceof CollectionProperty ? $property->id : $property;

        return ($this->properties ?? [])[$id] ?? null;
    }

    /**
     * The time of day (H:i) next to a date value, for columns that ask for one. It has its own key
     * ("12:time"), so everything that reads the date keeps finding a plain date.
     */
    public function propertyTime(CollectionProperty $property): ?string
    {
        if (in_array($property->type, [CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true)) {
            $moment = $property->type === CollectionProperty::TYPE_CREATED_AT ? $this->created_at : $this->updated_at;

            return PropertyFormat::hasTime($property) ? $moment?->format('H:i') : null;
        }

        $time = PropertyFormat::hasTime($property) ? ($this->properties ?? [])[$property->id.':time'] ?? null : null;

        return is_string($time) && $time !== '' ? $time : null;
    }

    /**
     * Where a period ends ("2027-01-02", with a time "2027-01-02T18:00"), next to the date under
     * its own key ("12:end"). Null for a single day.
     */
    public function propertyEnd(CollectionProperty $property): ?string
    {
        $end = PropertyFormat::hasEnd($property) ? ($this->properties ?? [])[$property->id.':end'] ?? null : null;

        return is_string($end) && $end !== '' ? $end : null;
    }

    /**
     * Everything about a date in the way the form fields and normalizeValue() write it:
     * "2026-12-28", "2026-12-28T14:30" or, for periods, "2026-12-28/2027-01-02".
     */
    public function propertySpan(CollectionProperty $property): ?string
    {
        $from = $this->propertyMoment($property);

        return $from !== null && PropertyFormat::hasEnd($property) ? $from.'/'.$this->propertyEnd($property) : $from;
    }

    /**
     * Date and time as one value, the way the form fields want it ("2026-12-28T14:30").
     */
    public function propertyMoment(CollectionProperty $property): ?string
    {
        $time = $this->propertyTime($property);
        $date = $this->propertyValue($property);

        return $time !== null && is_string($date) ? $date.'T'.$time : (is_string($date) ? $date : null);
    }

    /**
     * Sets (or with null removes) one property value; call save() afterwards. A date without a
     * time ("2026-12-28") leaves the time as it is, "2026-12-28T" removes it. A new date without
     * "/" moves the whole period.
     */
    public function setPropertyValue(CollectionProperty $property, mixed $value): void
    {
        $values = $this->properties ?? [];

        if ($property->type === CollectionProperty::TYPE_DATE && is_string($value)) {
            $endKey = $property->id.':end';

            if (str_contains($value, '/')) {
                [$value, $end] = explode('/', $value, 2);
                $values[$endKey] = $end;

                if ($end === '') {
                    unset($values[$endKey]);
                }
            } elseif (isset($values[$endKey], $values[$property->id]) && is_string($values[$endKey]) && is_string($values[$property->id])) {
                $days = (int) Carbon::parse($values[$property->id])->diffInDays(Carbon::parse(substr($value, 0, 10)), false);
                $values[$endKey] = Carbon::parse(substr($values[$endKey], 0, 10))->addDays($days)->toDateString().substr($values[$endKey], 10);
            }
        }

        if ($property->type === CollectionProperty::TYPE_DATE && is_string($value) && str_contains($value, 'T')) {
            [$value, $time] = explode('T', $value, 2);
            $values[$property->id.':time'] = $time;

            if ($time === '') {
                unset($values[$property->id.':time']);
            }
        }

        if ($value === null) {
            unset($values[$property->id], $values[$property->id.':time'], $values[$property->id.':end']);
        } else {
            $values[$property->id] = $value;
        }

        $this->properties = $values;
    }

    public function displayIcon(): string
    {
        return $this->icon ?: self::DEFAULT_PAGE_ICON;
    }

    public function isPrivate(): bool
    {
        return $this->visibility === self::VISIBILITY_PRIVATE;
    }

    /**
     * Only the creator may switch an item between private and shared: anyone else
     * making it "private" would hide it from themselves and hand it to the creator.
     */
    public function visibilityCanBeChangedBy(User $user): bool
    {
        return $this->created_by !== null && $this->created_by === $user->id;
    }

    public function body(): string
    {
        return (string) ($this->content['body'] ?? '');
    }

    /**
     * Checklist of a task (content.subtasks). Plain items keep {id, text, done}; items with a
     * quantity also carry qty and packed and count as done once packed reaches qty.
     *
     * @return array<int, array{id: string, text: string, done: bool, qty?: int, packed?: int}>
     */
    public function subtasks(): array
    {
        return array_values(array_map(
            fn (array $subtask) => self::normalizeSubtask($subtask),
            array_filter(
                (array) ($this->content['subtasks'] ?? []),
                fn ($subtask) => is_array($subtask) && isset($subtask['id'], $subtask['text']),
            ),
        ));
    }

    /**
     * Splits a trailing quantity marker ("Shirt × 4") off a label.
     *
     * @return array{0: string, 1: int}
     */
    public static function splitQuantity(string $text): array
    {
        if (preg_match('/^(.*\S)\s*×\s*(\d{1,4})\s*$/u', $text, $matches)) {
            return [trim($matches[1]), max(1, (int) $matches[2])];
        }

        return [trim($text), 1];
    }

    /**
     * Builds a fresh subtask from a label, turning a trailing "× N" into a real quantity counter.
     *
     * @return array{id: string, text: string, done: bool, qty?: int, packed?: int}
     */
    public static function makeSubtask(string $text): array
    {
        [$label, $qty] = self::splitQuantity(trim($text));
        $subtask = ['id' => Str::random(8), 'text' => mb_substr($label, 0, 255), 'done' => false];

        return $qty > 1 ? [...$subtask, 'qty' => $qty, 'packed' => 0] : $subtask;
    }

    /**
     * Normalises a stored subtask: enforces the quantity bounds and keeps done in sync with packed.
     *
     * @param  array<string, mixed>  $subtask
     * @return array{id: string, text: string, done: bool, qty?: int, packed?: int}
     */
    public static function normalizeSubtask(array $subtask): array
    {
        $qty = max(1, (int) ($subtask['qty'] ?? 1));
        $done = (bool) ($subtask['done'] ?? false);

        if ($qty <= 1) {
            return ['id' => (string) $subtask['id'], 'text' => (string) $subtask['text'], 'done' => $done];
        }

        $packed = max(0, min($qty, (int) ($subtask['packed'] ?? ($done ? $qty : 0))));

        return [
            'id' => (string) $subtask['id'],
            'text' => (string) $subtask['text'],
            'done' => $packed >= $qty,
            'qty' => $qty,
            'packed' => $packed,
        ];
    }

    /**
     * The subtasks with one item toggled: a quantity item flips between empty and full, a plain
     * item flips its done flag. Ready for setSubtasks().
     *
     * @return array<int, array{id: string, text: string, done: bool, qty?: int, packed?: int}>
     */
    public function subtasksWithToggled(string $subtaskId): array
    {
        return array_map(function (array $subtask) use ($subtaskId) {
            if ($subtask['id'] !== $subtaskId) {
                return $subtask;
            }

            if (($subtask['qty'] ?? 1) > 1) {
                $packed = $subtask['done'] ? 0 : (int) $subtask['qty'];

                return [...$subtask, 'packed' => $packed, 'done' => $packed >= (int) $subtask['qty']];
            }

            return [...$subtask, 'done' => ! $subtask['done']];
        }, $this->subtasks());
    }

    /**
     * The subtasks with one quantity item's packed count moved by $delta (clamped to 0..qty).
     * Ready for setSubtasks().
     *
     * @return array<int, array{id: string, text: string, done: bool, qty?: int, packed?: int}>
     */
    public function subtasksWithAdjusted(string $subtaskId, int $delta): array
    {
        return array_map(function (array $subtask) use ($subtaskId, $delta) {
            if ($subtask['id'] !== $subtaskId || ($subtask['qty'] ?? 1) <= 1) {
                return $subtask;
            }

            $qty = (int) $subtask['qty'];
            $packed = max(0, min($qty, (int) ($subtask['packed'] ?? 0) + $delta));

            return [...$subtask, 'packed' => $packed, 'done' => $packed >= $qty];
        }, $this->subtasks());
    }

    /**
     * @param  array<int, array{id: string, text: string, done: bool}>  $subtasks
     */
    public function setSubtasks(array $subtasks): void
    {
        $content = $this->content ?? [];
        $content['subtasks'] = array_values($subtasks);

        if ($content['subtasks'] === []) {
            unset($content['subtasks']);
        }

        $this->content = $content ?: null;
    }

    /**
     * "Milch kaufen #einkauf #dringend" → ["Milch kaufen", ["einkauf", "dringend"]].
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public static function splitHashtags(string $text): array
    {
        preg_match_all('/(?<=^|\s)#([\p{L}\p{N}_-]+)/u', $text, $matches);
        $title = trim(preg_replace('/\s+/u', ' ', preg_replace('/(?<=^|\s)#[\p{L}\p{N}_-]+/u', '', $text)));

        return [$title !== '' ? $title : trim($text), array_values(array_unique(array_map('mb_strtolower', $matches[1])))];
    }

    /**
     * Replaces the item's tags with the given names, creating missing household tags.
     *
     * @param  array<int, string>  $names
     * @param  array<int, string>|null  $known  the tags shown before the change, if the caller knows them
     */
    public function syncTagNames(array $names, ?array $known = null): void
    {
        $clean = fn (array $names): array => array_values(collect($names)->map(fn (string $name) => Tag::normalizeName($name))->filter()->unique()->all());

        // Tags someone else added or removed in the meantime stay as they are now.
        $tagIds = collect(OverwriteGuard::members($this, 'tags', $clean($names), $this->tags()->pluck('name')->all(), $known === null ? null : $clean($known)))
            ->map(fn (string $name) => Tag::firstOrCreate(['household_id' => $this->household_id, 'name' => $name])->id)
            ->all();

        $this->tags()->sync($tagIds);
    }
}
