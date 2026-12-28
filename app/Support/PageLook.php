<?php

namespace App\Support;

use App\Models\Item;

/**
 * How a page looks: a colour above it ("cover") and the full width ("wide"), kept in content.look.
 */
class PageLook
{
    /** Name => classes of the band above the page. */
    public const COVERS = [
        'violet' => 'bg-linear-to-r from-indigo-500 via-violet-500 to-fuchsia-400', 'ocean' => 'bg-linear-to-r from-sky-500 via-cyan-500 to-teal-400', 'forest' => 'bg-linear-to-r from-emerald-600 via-green-500 to-lime-400',
        'sunset' => 'bg-linear-to-r from-rose-500 via-orange-400 to-amber-300', 'sand' => 'bg-linear-to-r from-stone-400 via-amber-200 to-stone-300', 'graphite' => 'bg-linear-to-r from-gray-800 via-gray-600 to-gray-500',
    ];

    /**
     * @return array{cover?: string, wide?: string}
     */
    public static function of(Item $page): array
    {
        $look = $page->content['look'] ?? [];

        return is_array($look) ? array_filter(array_intersect_key($look, ['cover' => 0, 'wide' => 0]), fn (mixed $value, string $key): bool => is_string($value) && self::isValid($key, $value), ARRAY_FILTER_USE_BOTH) : [];
    }

    public static function isValid(string $key, string $value): bool
    {
        return match ($key) {
            'cover' => $value === '' || isset(self::COVERS[$value]),
            'wide' => in_array($value, ['', '1'], true),
            default => false,
        };
    }

    public static function set(Item $page, string $key, string $value): void
    {
        abort_unless(self::isValid($key, $value), 422);
        $page->update(['content' => ['look' => array_filter([...self::of($page), $key => $value])] + ($page->content ?? [])]);
    }

    public static function isWide(Item $page): bool
    {
        return (self::of($page)['wide'] ?? '') === '1';
    }

    public static function cover(Item $page): ?string
    {
        return self::COVERS[self::of($page)['cover'] ?? ''] ?? null;
    }
}
