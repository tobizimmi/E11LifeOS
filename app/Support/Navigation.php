<?php

namespace App\Support;

use App\Models\User;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The modules of the main navigation in their groups. Each member can pin modules (shown at the
 * top), hide the ones they never use and gets the most visited modules suggested.
 */
class Navigation
{
    /** Modules that can't be hidden – the way back to everything else. */
    private const FIXED = ['dashboard'];

    /** The two free places of the phone's tab bar (next to start, create and "more"). */
    private const DEFAULT_TABS = ['tasks', 'shopping'];

    /**
     * @return array<string, string>
     */
    public static function groups(): array
    {
        return [
            'start' => __('Start'),
            'everyday' => __('Everyday'),
            'notes' => __('Notes & knowledge'),
            'money' => __('Money'),
            'money_plan' => __('Plan & save'),
            'home' => __('Home & technology'),
            'family' => __('Family & me'),
            'focus_future' => __('Focus & future'),
            'travel' => __('Travel & leisure'),
            'provisions' => __('Provisions & documents'),
            'household' => __('Household'),
        ];
    }

    /**
     * All modules the member may use, in menu order.
     *
     * @return array<string, array{group: string, label: string, icon: string, route: string, active: list<string>}>
     */
    public static function modules(User $user): array
    {
        $finance = $user->canUseAddon(Addons::FINANCE);
        $portfolio = $user->canUseAddon(Addons::PORTFOLIO);
        $realEstate = $user->canUseAddon(Addons::REAL_ESTATE);

        $modules = [
            'dashboard' => ['start', __('Dashboard'), 'home', 'dashboard', ['dashboard']],
            'inbox' => ['start', __('Inbox'), 'inbox', 'inbox.index', ['inbox.index']],
            'tasks' => ['everyday', __('To-Do'), 'check-circle', 'tasks.index', ['tasks.index', 'tasks.day', 'tasks.family', 'tasks.week']],
            'calendar' => ['everyday', __('Calendar'), 'calendar-days', 'calendar.index', ['calendar.*']],
            'mail' => ['everyday', __('Mail'), 'envelope', 'mail.index', ['mail.*']],
            'shopping' => ['everyday', __('Shopping List'), 'shopping-cart', 'shopping-list.index', ['shopping-list.*']],
            'meal_plan' => $user->canUseAddon(Addons::RECIPES) ? ['everyday', __('Meal plan'), 'calendar-days', 'recipes.plan', ['recipes.plan', 'recipes.planner']] : null,
            'recipes' => $user->canUseAddon(Addons::RECIPES) ? ['everyday', __('Recipes'), 'book-open', 'recipes.index', ['recipes.*']] : null,
            'pantry' => ['everyday', __('Pantry'), 'archive-box', 'pantry.index', ['pantry.*']],
            'cards' => ['everyday', __('Loyalty cards'), 'credit-card', 'loyalty-cards.index', ['loyalty-cards.*']],
            'kiosk' => ['everyday', __('Family screen'), 'squares-2x2', 'kiosk.index', ['kiosk.*']],
            'notes' => ['notes', __('Notes'), 'pencil', 'notes.index', ['notes.*']],
            'bookmarks' => ['notes', __('Bookmarks & read later'), 'bookmark', 'bookmarks.index', ['bookmarks.*']],
            'learnings' => ['notes', __('Lessons learned'), 'academic-cap', 'learnings.index', ['learnings.*']],
            'brain' => ['notes', __('Ask your Second Brain'), 'sparkles', 'brain.ask', ['brain.ask']],
            'finance_overview' => ['money', __('Total finances'), 'calculator', 'finance-overview.index', ['finance-overview.*', 'finance-reports.*']],
            'finance' => $finance ? ['money', __('Finances'), 'banknotes', 'finance.index', ['finance.*']] : null,
            'portfolio' => $portfolio ? ['money', __('Portfolio'), 'arrow-trending-up', 'portfolio.index', ['portfolio.*']] : null,
            'net_worth' => $finance || $portfolio || $realEstate ? ['money', __('Net worth'), 'chart-pie', 'net-worth.index', ['net-worth.*']] : null,
            'contracts' => ['money', __('Contract costs'), 'document-text', 'contracts.index', ['contracts.*', 'letters.*']],
            'insurance' => ['money', __('Insurances'), 'shield-check', 'insurance.index', ['insurance.*']],
            'financing' => ['money', __('Loans & leasing'), 'credit-card', 'financing.index', ['financing.*']],
            'tax_return' => ['money', __('Tax return'), 'clipboard-document-check', 'tax-return.index', ['tax-return.*']],
            'business' => $user->canUseAddon(Addons::BUSINESS) ? ['money', __('Small business'), 'briefcase', 'business.index', ['business.*']] : null,
            'retirement' => ['money_plan', __('Retirement & wealth'), 'sun', 'retirement.index', ['retirement.*']],
            'cashflow' => $finance || $portfolio || $realEstate ? ['money_plan', __('Cashflow analysis'), 'arrows-right-left', 'cashflow.index', ['cashflow.*']] : null,
            'wealth_plan' => $finance || $portfolio || $realEstate ? ['money_plan', __('Wealth plan'), 'chart-bar', 'wealth-plan.index', ['wealth-plan.*']] : null,
            'quotes' => ['money_plan', __('Quote comparisons'), 'scale', 'quotes.index', ['quotes.*']],
            'wishlist' => ['money_plan', __('Wishlist'), 'gift', 'wishlist.index', ['wishlist.*']],
            'knowledge' => ['money_plan', __('Money knowledge'), 'light-bulb', 'knowledge.index', ['knowledge.*']],
            'house' => ['home', __('At home'), 'wrench-screwdriver', 'house.index', ['house.*']],
            'smart_home' => $user->canUseAddon(Addons::SMART_HOME) ? ['home', __('Smart home'), 'bolt', 'smart-home.index', ['smart-home.*']] : null,
            'automations' => ['home', __('Automations'), 'arrow-path', 'automations.index', ['automations.*']],
            'real_estate' => $realEstate ? ['home', __('Real estate'), 'building-office-2', 'real-estate.index', ['real-estate.*']] : null,
            'vehicles' => ['home', __('Vehicles'), 'truck', 'vehicles.index', ['vehicles.*']],
            'people' => ['family', __('People & occasions'), 'cake', 'people.index', ['people.*']],
            'health' => ['family', __('Health'), 'heart', 'health.index', ['health.*']],
            'kids' => ['family', __('Kids & pocket money'), 'star', 'kids.index', ['kids.*']],
            'work' => ['family', __('Working time & leave'), 'clock', 'work.index', ['work.*']],
            'career' => ['family', __('Career'), 'briefcase', 'career.index', ['career.*']],
            'focus_hub' => ['focus_future', __('Focus overview'), 'squares-2x2', 'focus-hub.index', ['focus-hub.*']],
            'routine' => ['focus_future', __('Daily routine'), 'sparkles', 'routine.index', ['routine.*']],
            'focus' => ['focus_future', __('Focus & time boxing'), 'viewfinder-circle', 'focus.index', ['focus.*']],
            'journal' => ['focus_future', __('Routines & journal'), 'face-smile', 'journal.index', ['journal.*']],
            'reflect' => ['focus_future', __('Reflection'), 'pencil', 'reflect.index', ['reflect.*']],
            'odyssey' => ['focus_future', __('Odyssey plan'), 'map', 'odyssey.index', ['odyssey.*']],
            'mandala' => ['focus_future', __('Goal plan (Mandala)'), 'star', 'mandala.index', ['mandala.*']],
            'impulses' => ['focus_future', __('Impulses (Birkenbihl)'), 'light-bulb', 'impulses.index', ['impulses.*']],
            'trips' => ['travel', __('Trips'), 'paper-airplane', 'trips.index', ['trips.*']],
            'places' => ['travel', __('Places'), 'map-pin', 'places.index', ['places.*']],
            'splits' => ['travel', __('Split costs'), 'calculator', 'splits.index', ['splits.*']],
            'review' => ['travel', __('Year in review'), 'sparkles', 'review.index', ['review.*']],
            'documents' => $user->hasPaperless() ? ['provisions', __('Documents'), 'document-duplicate', 'documents.index', ['documents.*']] : null,
            'drives' => ['provisions', __('Network drives'), 'server-stack', 'drives.index', ['drives.*']],
            'emergency' => ['provisions', __('Emergency folder'), 'shield-check', 'emergency.index', ['emergency.*']],
            'provision' => ['provisions', __('Provision check'), 'scale', 'provision.index', ['provision.*']],
            'household' => ['household', __('Members'), 'user-group', 'household.show', ['household.show']],
            'groups' => ['household', __('Groups & sharing'), 'share', 'groups.index', ['groups.*']],
            'pdf' => ['household', __('PDF design'), 'document-text', 'pdf.editor', ['pdf.editor']],
        ];

        // Areas the administrator locked for the household or the account (or not licensed).
        $modules = array_filter($modules, fn (?array $module, string $key) => $module !== null && ModuleAccess::allows($user, $key), ARRAY_FILTER_USE_BOTH);

        return array_map(
            fn (array $module) => ['group' => $module[0], 'label' => $module[1], 'icon' => $module[2], 'route' => $module[3], 'active' => $module[4]],
            $modules,
        );
    }

    /**
     * @return array{pinned: list<string>, hidden: list<string>}
     */
    public static function preferences(User $user): array
    {
        $stored = $user->nav_preferences ?? [];

        return [
            'pinned' => $stored['pinned'] ?? [],
            'hidden' => array_values(array_diff($stored['hidden'] ?? [], self::FIXED)),
        ];
    }

    public static function isHideable(string $key): bool
    {
        return ! in_array($key, self::FIXED, true);
    }

    /**
     * @param  array{pinned?: list<string>, hidden?: list<string>}  $changes
     */
    public static function save(User $user, array $changes): void
    {
        $known = array_keys(self::modules($user));
        $preferences = array_merge(self::preferences($user), $changes);

        // Other keys (e.g. the dashboard shown on the overview) stay as they are.
        $user->forceFill(['nav_preferences' => array_merge($user->nav_preferences ?? [], [
            'pinned' => array_values(array_unique(array_intersect($preferences['pinned'], $known))),
            'hidden' => array_values(array_unique(array_diff(array_intersect($preferences['hidden'], $known), self::FIXED))),
        ])])->save();
    }

    /**
     * The modules on the two free places of the phone's tab bar; unavailable ones fall back to the defaults.
     *
     * @return list<string>
     */
    public static function tabs(User $user): array
    {
        $available = array_diff(array_keys(self::modules($user)), self::FIXED);
        $chosen = array_values(array_intersect(($user->nav_preferences ?? [])['tabs'] ?? [], $available));

        return array_slice(array_values(array_unique([...$chosen, ...array_intersect([...self::DEFAULT_TABS, 'calendar', 'inbox'], $available)])), 0, 2);
    }

    /**
     * Puts a module on one of the two places; if it is on the other one, both swap.
     */
    public static function setTab(User $user, int $place, string $key): void
    {
        $tabs = self::tabs($user);
        $other = 1 - $place;

        if (($tabs[$other] ?? null) === $key) {
            $tabs[$other] = $tabs[$place] ?? $key;
        }

        $tabs[$place] = $key;
        ksort($tabs);
        $user->forceFill(['nav_preferences' => array_merge($user->nav_preferences ?? [], ['tabs' => array_values($tabs)])])->save();
    }

    /**
     * Moves a pinned module to another position among the pinned ones.
     */
    public static function movePinned(User $user, string $key, int $position): void
    {
        $pinned = self::preferences($user)['pinned'];

        if (! in_array($key, $pinned, true)) {
            return;
        }

        $others = array_values(array_diff($pinned, [$key]));
        array_splice($others, max(0, $position), 0, [$key]);
        self::save($user, ['pinned' => $others]);
    }

    public static function togglePinned(User $user, string $key): void
    {
        $pinned = self::preferences($user)['pinned'];
        self::save($user, ['pinned' => in_array($key, $pinned, true) ? array_values(array_diff($pinned, [$key])) : [...$pinned, $key]]);
    }

    public static function toggleHidden(User $user, string $key): void
    {
        $preferences = self::preferences($user);
        $hidden = in_array($key, $preferences['hidden'], true) ? array_values(array_diff($preferences['hidden'], [$key])) : [...$preferences['hidden'], $key];
        // A hidden module is not pinned either.
        self::save($user, ['hidden' => $hidden, 'pinned' => array_values(array_diff($preferences['pinned'], $hidden))]);
    }

    /**
     * Counts a visit of the module whose route is open (for "often used").
     */
    public static function recordVisit(User $user, ?string $routeName): void
    {
        if (! $routeName) {
            return;
        }

        foreach (self::modules($user) as $key => $module) {
            if ($key !== 'dashboard' && collect($module['active'])->contains(fn (string $pattern) => Str::is($pattern, $routeName))) {
                $visits = Cache::get('nav:visits:'.$user->id, []);
                $visits[$key] = ($visits[$key] ?? 0) + 1;
                Cache::put('nav:visits:'.$user->id, $visits, now()->addDays(60));

                return;
            }
        }
    }

    /**
     * The most visited modules that are neither pinned nor hidden (at least five visits).
     *
     * @return list<string>
     */
    public static function frequent(User $user, int $limit = 3): array
    {
        $preferences = self::preferences($user);
        $available = array_keys(self::modules($user));

        return collect(Cache::get('nav:visits:'.$user->id, []))
            ->filter(fn (int $count, string $key) => $count >= 5 && in_array($key, $available, true) && ! in_array($key, [...$preferences['pinned'], ...$preferences['hidden']], true))
            ->sortDesc()->keys()->take($limit)->values()->all();
    }

    /**
     * Ready-made selections for the setup assistant: which modules stay visible.
     *
     * @return array<string, array{label: string, description: string, modules: list<string>|null}>
     */
    public static function presets(): array
    {
        return [
            'everything' => ['label' => __('Everything'), 'description' => __('All modules in the menu.'), 'modules' => null],
            'family' => ['label' => __('Family & household'), 'description' => __('Tasks, calendar, shopping, recipes, home, health, people, trips.'), 'modules' => ['dashboard', 'inbox', 'notes', 'tasks', 'calendar', 'journal', 'shopping', 'pantry', 'recipes', 'house', 'smart_home', 'automations', 'vehicles', 'health', 'people', 'kids', 'trips', 'places', 'splits', 'household']],
            'money' => ['label' => __('Money focus'), 'description' => __('Finances, portfolio, contracts, net worth plus the everyday basics.'), 'modules' => ['dashboard', 'inbox', 'notes', 'tasks', 'calendar', 'shopping', 'finance_overview', 'finance', 'portfolio', 'business', 'net_worth', 'cashflow', 'wealth_plan', 'retirement', 'tax_return', 'financing', 'insurance', 'contracts', 'quotes', 'wishlist', 'knowledge', 'real_estate', 'emergency', 'provision']],
            'minimal' => ['label' => __('Minimal'), 'description' => __('Just tasks, calendar, shopping list and notes.'), 'modules' => ['dashboard', 'inbox', 'notes', 'tasks', 'calendar', 'shopping']],
        ];
    }

    public static function applyPreset(User $user, string $preset): void
    {
        $definition = self::presets()[$preset] ?? null;

        if (! $definition) {
            return;
        }

        $all = array_keys(self::modules($user));
        self::save($user, ['hidden' => $definition['modules'] === null ? [] : array_values(array_diff($all, $definition['modules']))]);
    }
}
