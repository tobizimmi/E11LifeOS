<?php

namespace App\Support\Search;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * The filters of the search page: period, order and "only in titles".
 */
class SearchFilter
{
    public const PERIODS = ['', 'week', 'month', 'year', 'custom'];

    public const ORDERS = ['best', 'newest', 'oldest'];

    public function __construct(
        public readonly ?Carbon $from = null,
        public readonly ?Carbon $to = null,
        public readonly string $order = 'best',
        public readonly bool $titleOnly = false,
    ) {}

    /**
     * From what came with the address or the form; anything unknown counts as not set.
     */
    public static function make(string $period = '', string $from = '', string $to = '', string $order = 'best', bool $titleOnly = false): self
    {
        $start = match ($period) {
            'week' => today()->subWeek(),
            'month' => today()->subMonth(),
            'year' => today()->subYear(),
            'custom' => self::date($from),
            default => null,
        };

        return new self($start?->startOfDay(), $period === 'custom' ? self::date($to)?->endOfDay() : null, in_array($order, self::ORDERS, true) ? $order : 'best', $titleOnly);
    }

    public function hasPeriod(): bool
    {
        return $this->from !== null || $this->to !== null;
    }

    private static function date(string $value): ?Carbon
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::createFromFormat('!Y-m-d', $value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
