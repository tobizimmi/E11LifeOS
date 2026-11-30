<?php

namespace App\Support;

use App\Models\Space;
use Illuminate\Support\Facades\Session;

/**
 * The active task lens: "privat" or "beruflich". The work lens is hidden behind a password
 * re-prompt and stays unlocked for a short while, so a glance at the phone does not reveal work
 * tasks. State lives in the session (per device/login).
 */
class TaskContext
{
    public const PERSONAL = 'personal';

    public const WORK = 'work';

    /** How long the work lens stays unlocked after entering the password. */
    public const UNLOCK_MINUTES = 15;

    private const CHOSEN_KEY = 'task_context';

    private const UNLOCK_KEY = 'task_work_unlocked_until';

    /**
     * The lens actually in effect: "work" only when it was chosen AND is currently unlocked,
     * otherwise "personal" (so an expired unlock falls back safely).
     */
    public static function active(): string
    {
        return self::chosen() === self::WORK && self::workUnlocked() ? self::WORK : self::PERSONAL;
    }

    public static function chosen(): string
    {
        return Session::get(self::CHOSEN_KEY) === self::WORK ? self::WORK : self::PERSONAL;
    }

    public static function workUnlocked(): bool
    {
        $until = (int) Session::get(self::UNLOCK_KEY, 0);

        return $until > now()->timestamp;
    }

    public static function unlockWork(): void
    {
        Session::put(self::CHOSEN_KEY, self::WORK);
        Session::put(self::UNLOCK_KEY, now()->addMinutes(self::UNLOCK_MINUTES)->timestamp);
    }

    public static function usePersonal(): void
    {
        Session::put(self::CHOSEN_KEY, self::PERSONAL);
    }

    public static function lockWork(): void
    {
        Session::forget(self::UNLOCK_KEY);
        Session::put(self::CHOSEN_KEY, self::PERSONAL);
    }

    /**
     * Space-id keys (as strings) that belong to the given lens; '' means "no space", which always
     * counts as personal. Used to filter tasks by their `space_id`.
     *
     * @return list<string>
     */
    public static function spaceKeys(string $context, int $householdId): array
    {
        $ids = Space::where('household_id', $householdId)
            ->where('context', $context === self::WORK ? self::WORK : self::PERSONAL)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();

        return $context === self::WORK ? $ids : [...$ids, ''];
    }
}
