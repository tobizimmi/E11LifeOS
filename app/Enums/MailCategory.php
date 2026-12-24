<?php

namespace App\Enums;

/**
 * The group a mail belongs to. Only personal mail stays in the inbox for good; the others go to the
 * archive after a while.
 */
enum MailCategory: string
{
    case Personal = 'personal';
    case Newsletter = 'newsletter';
    case Receipt = 'receipt';
    case Notice = 'notice';

    public function label(): string
    {
        return match ($this) {
            self::Personal => __('Personal mail'),
            self::Newsletter => __('Newsletters'),
            self::Receipt => __('Receipts'),
            self::Notice => __('Notices'),
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Personal => 'users',
            self::Newsletter => 'newspaper',
            self::Receipt => 'document-text',
            self::Notice => 'bell',
        };
    }

    /**
     * Days in the inbox before the archive; null = stays.
     */
    public function defaultDays(): ?int
    {
        return match ($this) {
            self::Personal => null,
            self::Newsletter => 14,
            self::Receipt => 30,
            self::Notice => 3,
        };
    }

    /**
     * The groups that go to the archive by themselves.
     *
     * @return list<self>
     */
    public static function tidied(): array
    {
        return [self::Newsletter, self::Receipt, self::Notice];
    }
}
