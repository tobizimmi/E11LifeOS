<?php

namespace App\Support\Life;

use App\Models\HabitBreak;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Learning;
use App\Models\User;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The success journal: every day five good things and one thing learned. It is part of the day in the
 * journal (JournalEntry), belongs to the member alone and is done when all six lines are filled.
 *
 * @phpstan-type Status array{filled: int, total: int, learned: bool, done: bool, streak: int, line: string}
 */
class SuccessJournal
{
    public const LINES = 5;

    public const MAX_LENGTH = 500;

    public const REMIND_AT = '20:30';

    private const STREAK_DAYS = 400;

    /**
     * The five lines as they are kept: trimmed, empty ones only between filled ones.
     *
     * @param  array<int|string, mixed>  $lines
     * @return list<string>|null
     */
    public static function clean(array $lines): ?array
    {
        $lines = array_map(fn (mixed $line): string => mb_substr(trim(is_scalar($line) ? (string) $line : ''), 0, self::MAX_LENGTH), array_slice(array_values($lines), 0, self::LINES));

        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines === [] ? null : $lines;
    }

    public static function filled(?JournalEntry $entry): int
    {
        return count(array_filter($entry->successes ?? [], fn (string $line): bool => $line !== ''));
    }

    public static function isComplete(JournalEntry $entry): bool
    {
        return self::filled($entry) >= self::LINES && trim((string) $entry->learned) !== '';
    }

    /**
     * Days in a row up to today, or up to yesterday while today is still open. Breaks (ill, on
     * holiday) do not end a row.
     */
    public static function streak(User $user): int
    {
        $done = JournalEntry::where('user_id', $user->id)->where('success_done', true)->where('date', '>=', today()->subDays(self::STREAK_DAYS)->toDateString())
            ->pluck('date')->mapWithKeys(fn (Carbon $date): array => [$date->toDateString() => true]);
        $day = isset($done[today()->toDateString()]) ? today() : today()->subDay();
        $streak = 0;

        for ($i = 0; $i < self::STREAK_DAYS; $i++, $day = $day->copy()->subDay()) {
            if (isset($done[$day->toDateString()])) {
                $streak++;
            } elseif (HabitBreak::covering($user->id, $day) === null) {
                break;
            }
        }

        return $streak;
    }

    /**
     * Where today stands.
     *
     * @return Status
     */
    public static function status(User $user): array
    {
        $entry = JournalEntry::where('user_id', $user->id)->whereDate('date', today()->toDateString())->first();
        $filled = self::filled($entry);
        $learned = trim((string) $entry?->learned) !== '';
        $done = (bool) $entry?->success_done;

        return ['filled' => $filled, 'total' => self::LINES, 'learned' => $learned, 'done' => $done, 'streak' => self::streak($user), 'line' => match (true) {
            $done => __('Done for today'),
            $filled === 0 && ! $learned => __('Five good things and what you learned'),
            $filled < self::LINES => __(':count of :total good things', ['count' => $filled, 'total' => self::LINES]),
            default => __('Only what you learned is missing'),
        }];
    }

    /**
     * When to remind. Who has never written anything is not reminded unasked.
     *
     * @return array{on: bool, at: string}
     */
    public static function reminder(User $user): array
    {
        $kept = ($user->focus_data ?? [])['success_reminder'] ?? null;

        if (is_array($kept)) {
            return ['on' => (bool) ($kept['on'] ?? false), 'at' => (string) ($kept['at'] ?? self::REMIND_AT)];
        }

        return ['on' => JournalEntry::where('user_id', $user->id)->whereNotNull('successes')->exists(), 'at' => self::REMIND_AT];
    }

    public static function saveReminder(User $user, bool $on, string $at): void
    {
        // Read anew: other parts of the focus area keep their things in the same place.
        $user->refresh()->forceFill(['focus_data' => ['success_reminder' => ['on' => $on, 'at' => $at]] + ($user->focus_data ?? [])])->save();
    }

    /**
     * Whether the member gets a reminder in this minute: only while something is missing.
     */
    public static function isDue(User $user, string $time): bool
    {
        $kept = ($user->focus_data ?? [])['success_reminder']['at'] ?? self::REMIND_AT;

        return $kept === $time && self::reminder($user)['on'] && ModuleAccess::allowsUrl($user, route('journal.index'))
            && HabitBreak::covering($user->id, today()) === null
            && ! JournalEntry::where('user_id', $user->id)->whereDate('date', today()->toDateString())->where('success_done', true)->exists();
    }

    /**
     * Puts what was learned that day into the learning box, once; false when it is there already.
     */
    public static function toLearnings(JournalEntry $entry, User $user, int $householdId): bool
    {
        $text = trim((string) $entry->learned);

        if ($text === '') {
            return false;
        }

        $title = mb_substr($text, 0, 300);

        // The titles are encrypted, so they are compared after reading.
        if (Learning::where('created_by', $user->id)->get(['id', 'title'])->contains(fn (Learning $learning): bool => $learning->title === $title)) {
            return false;
        }

        Learning::create(['household_id' => $householdId, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'title' => $title, 'body' => mb_strlen($text) > 300 ? $text : null,
            'kind' => 'experience', 'area' => 'self', 'interval_days' => 1, 'due_on' => today()->addDay()]);

        return true;
    }

    /**
     * A whole week or month, counted back from the current one.
     *
     * @return array{Carbon, Carbon}
     */
    public static function range(string $period, int $back): array
    {
        $from = $period === 'month' ? today()->startOfMonth()->subMonthsNoOverflow($back) : today()->startOfWeek()->subWeeks($back);

        return [$from, $period === 'month' ? $from->copy()->endOfMonth() : $from->copy()->addDays(6)];
    }

    /**
     * Everything written between two days, the newest first.
     *
     * @return Collection<int, JournalEntry>
     */
    public static function between(User $user, Carbon $from, Carbon $until): Collection
    {
        return JournalEntry::where('user_id', $user->id)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $until->toDateString())
            ->where(fn ($query) => $query->whereNotNull('successes')->orWhereNotNull('learned'))->orderByDesc('date')->get()->toBase();
    }
}
