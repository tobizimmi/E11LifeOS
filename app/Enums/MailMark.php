<?php

namespace App\Enums;

/**
 * What the member decided about a mail with one tap. A marked mail leaves its group and waits in a
 * list of its own.
 */
enum MailMark: string
{
    case Todo = 'todo';
    case Later = 'later';
    case Unimportant = 'unimportant';

    /** Days an unimportant mail stays before the archive, unless the account says otherwise. */
    public const UNIMPORTANT_DAYS = 3;

    public function label(): string
    {
        return match ($this) {
            self::Todo => __('To do'),
            self::Later => __('For later'),
            self::Unimportant => __('Unimportant'),
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Todo => '✅',
            self::Later => '🔖',
            self::Unimportant => '🔽',
        };
    }

    public function done(): string
    {
        return match ($this) {
            self::Todo => __('Saved as a to-do, with a task for you.'),
            self::Later => __('Saved for later.'),
            self::Unimportant => __('Sorted as unimportant.'),
        };
    }
}
