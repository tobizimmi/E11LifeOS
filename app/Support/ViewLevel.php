<?php

namespace App\Support;

use App\Models\User;

/**
 * How much of an area is shown: "simple" the essentials, "normal" what most use, "all" everything.
 * One level for the whole tool, with exceptions per area. It only tidies the page: links to a
 * hidden section keep working, and nothing depends on it for access.
 *
 * Sections of a sub-navigation are listed here; parts of a page carry data-level="normal" or
 * data-level="all" (hidden by app.css below [data-view-level]).
 */
class ViewLevel
{
    public const SIMPLE = 'simple';

    public const NORMAL = 'normal';

    public const ALL = 'all';

    private const ORDER = [self::SIMPLE => 0, self::NORMAL => 1, self::ALL => 2];

    /** Sections that are not part of the essentials, per area (key as in {@see Navigation}). */
    private const SECTIONS = [
        'finance' => ['budgets' => self::NORMAL, 'forecast' => self::NORMAL, 'tax' => self::ALL, 'import' => self::ALL],
        'portfolio' => [
            'portfolio.savings' => self::NORMAL, 'portfolio.analysis' => self::NORMAL, 'portfolio.watchlist' => self::NORMAL, 'portfolio.news' => self::NORMAL, 'portfolio.alerts' => self::NORMAL,
            'portfolio.rebalancing' => self::ALL, 'portfolio.strategy' => self::ALL, 'portfolio.taxes' => self::ALL, 'portfolio.market' => self::ALL, 'portfolio.recommendations' => self::ALL,
            'portfolio.insights' => self::ALL, 'portfolio.discover' => self::ALL, 'portfolio.instagram' => self::ALL,
        ],
        'real_estate' => ['value' => self::NORMAL, 'costs' => self::NORMAL, 'rental' => self::NORMAL, 'invoices' => self::NORMAL, 'time' => self::NORMAL, 'account' => self::NORMAL, 'photos' => self::NORMAL, 'expose' => self::NORMAL, 'controlling' => self::ALL, 'subsidies' => self::ALL, 'tax' => self::ALL, 'utilities' => self::NORMAL, 'handovers' => self::NORMAL, 'applicants' => self::ALL, 'contract' => self::NORMAL],
        'business' => ['business.time' => self::NORMAL, 'business.products' => self::NORMAL, 'business.bookings' => self::NORMAL, 'business.recurring' => self::ALL, 'business.report' => self::ALL],
        'trips' => ['costs' => self::NORMAL, 'map' => self::NORMAL, 'group' => self::NORMAL, 'discover' => self::ALL],
        'mail' => ['rules' => self::NORMAL, 'moves' => self::ALL],
        'smart_home' => ['energy' => self::NORMAL],
        'vehicles' => ['trips' => self::NORMAL],
        'house' => ['warranties' => self::NORMAL],
        'journal' => ['insights' => self::NORMAL],
        'career' => ['cv' => self::NORMAL, 'trainings' => self::NORMAL, 'contracts' => self::NORMAL],
        'work' => ['month' => self::NORMAL],
        'splits' => ['stats' => self::NORMAL],
        'odyssey' => ['history' => self::ALL],
        'retirement' => ['tips' => self::NORMAL, 'depot' => self::NORMAL, 'property' => self::ALL],
        'tax_return' => ['tips' => self::NORMAL],
        'knowledge' => ['favorites' => self::NORMAL, 'theses' => self::ALL],
        'emergency' => ['access' => self::NORMAL],
    ];

    /** Areas whose pages have parts with data-level but no listed section. */
    private const MARKED = ['pages', 'automations', 'tasks', 'calendar', 'recipes', 'meal_plan', 'shopping'];

    /**
     * @return array<string, array{label: string, text: string}>
     */
    public static function levels(): array
    {
        return [
            self::SIMPLE => ['label' => __('Simple'), 'text' => __('Only the essentials')],
            self::NORMAL => ['label' => __('Normal'), 'text' => __('What most people use')],
            self::ALL => ['label' => __('Everything'), 'text' => __('Every section and setting')],
        ];
    }

    /**
     * The level of an area, or of the whole tool.
     */
    public static function of(?User $user, ?string $area = null): string
    {
        $stored = $user->nav_preferences ?? [];
        $level = ($area !== null ? $stored['levels'][$area] ?? null : null) ?? $stored['level'] ?? self::ALL;

        return isset(self::ORDER[$level]) ? $level : self::ALL;
    }

    /**
     * Sets the level of an area; without an area that of the whole tool, which ends all exceptions.
     */
    public static function set(User $user, string $level, ?string $area = null): void
    {
        abort_unless(isset(self::ORDER[$level]), 422);
        $stored = $user->nav_preferences ?? [];

        if ($area === null) {
            $user->forceFill(['nav_preferences' => ['level' => $level, 'levels' => []] + $stored])->save();

            return;
        }

        abort_unless(self::applies($area), 422);
        $user->forceFill(['nav_preferences' => ['levels' => [$area => $level] + ($stored['levels'] ?? [])] + $stored])->save();
    }

    /**
     * Whether the levels make a difference in the area.
     */
    public static function applies(?string $area): bool
    {
        return $area !== null && (isset(self::SECTIONS[$area]) || in_array($area, self::MARKED, true));
    }

    public static function shows(?User $user, string $area, string $section): bool
    {
        return self::ORDER[self::SECTIONS[$area][$section] ?? self::SIMPLE] <= self::ORDER[self::of($user, $area)];
    }

    /**
     * The groups of a section navigation without what the member's level leaves out. The open
     * section always stays.
     *
     * @param  array<string, array<string, mixed>>  $groups
     * @return array{0: array<string, array<string, mixed>>, 1: int} the groups and how many sections are left out
     */
    public static function filter(?User $user, ?string $area, array $groups, string $active): array
    {
        if ($area === null || $user === null) {
            return [$groups, 0];
        }

        $before = array_sum(array_map(count(...), $groups));
        $kept = array_filter(array_map(fn (array $items): array => array_filter(
            $items, fn (string|int $key): bool => (string) $key === $active || self::shows($user, $area, (string) $key), ARRAY_FILTER_USE_KEY,
        ), $groups));

        return [$kept, $before - array_sum(array_map(count(...), $kept))];
    }

    /**
     * The area a page belongs to, by its route.
     */
    public static function areaOf(User $user, ?string $routeName): ?string
    {
        $area = Guide::keyFor($user, $routeName);

        return self::applies($area) ? $area : null;
    }
}
