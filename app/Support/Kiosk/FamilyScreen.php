<?php

namespace App\Support\Kiosk;

use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\Kid;
use App\Models\KioskImage;
use App\Models\MealPlan;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\SmartHomeDashboard;
use App\Models\Trip;
use App\Models\User;
use App\Support\Addons;
use App\Support\CalendarEvents;
use App\Support\IngredientUnits;
use App\Support\Modules\ModuleAccess;
use App\Support\QuickCapture;
use App\Support\Security\Vault;
use App\Support\Shopping\MyLists;
use App\Support\ShoppingAisles;
use App\Support\ShoppingLists;
use App\Support\TaskInput;
use App\Support\Weather;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The family screen on the wall, for the web and the app: today's agenda and the shopping list, what the
 * household wants to see beside them, and what is said to it.
 *
 * Birthdays, meals and trips come only from what is shared: guests stand in front of the screen, too.
 *
 * @phpstan-type Settings array{panels: list<string>, note: string, photos: bool, seconds: int, dim: int, nav: bool, party: bool, rotate: int, rotation: list<string>, stays: array<string, int>, effect: string, pause: int, from: ?int, until: ?int, sky: bool, night: string, nights: array<int, array{from: string, until: string}>, guard: bool, relock: int, wake_groups: list<list<array{id: int, on: bool}>>, hold: int, wake_at_night: bool, awake: int}
 * @phpstan-type Heard array{title: string, date: ?string, time: ?string, label: string}
 */
class FamilyScreen
{
    public const PANELS = ['weather', 'upcoming', 'meals', 'birthdays', 'trip', 'note'];

    /** Seconds each photo stays. */
    public const SECONDS = [15, 30, 60, 300, 900];

    /** How dark the photos are behind the text, in percent. */
    public const DIMS = [30, 50, 70];

    public const MAX_IMAGES = 60;

    /** Seconds until the next view comes by itself (each view may have its own, see "stays"); 0: it stays. */
    public const ROTATES = [0, 15, 30, 60, 120, 300, 600];

    /** How one view goes over into the next. */
    public const EFFECTS = ['fade', 'slide', 'none'];

    /** When the screen goes dark: never, the same every day, weekdays and weekend apart, or each day on its own. */
    public const NIGHTS = ['off', 'same', 'weekend', 'daily'];

    /** Minutes a dark screen comes back for after a tap. */
    public const AWAKES = [1, 5, 10, 20, 30, 60];

    /** Seconds without a touch before the change goes on. */
    public const PAUSES = [30, 60, 120, 300];

    /** "home", "week", "shopping", "calm" (only clock, photo and weather) or a smart home dashboard, "board-12". */
    public const VIEW = '/^(home|week|shopping|calm|board-\d{1,10})$/';

    private const DEFAULTS = ['panels' => ['weather', 'upcoming'], 'note' => '', 'photos' => true, 'seconds' => 60, 'dim' => 50, 'nav' => false, 'party' => true, 'rotate' => 60, 'rotation' => ['home', 'week', 'shopping', 'calm'], 'stays' => [], 'effect' => 'fade', 'pause' => 60, 'from' => null, 'until' => null, 'sky' => true, 'night' => 'off', 'nights' => [], 'guard' => true, 'relock' => 300, 'wake_groups' => [], 'hold' => 5, 'wake_at_night' => false, 'awake' => 20];

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public static function panels(): array
    {
        return [
            'weather' => ['label' => __('Weather'), 'icon' => '🌤️'],
            'upcoming' => ['label' => __('Next days'), 'icon' => '🗓️'],
            'meals' => ['label' => __('Meals this week'), 'icon' => '🍽️'],
            'birthdays' => ['label' => __('Birthdays'), 'icon' => '🎂'],
            'trip' => ['label' => __('Countdown to the next trip'), 'icon' => '✈️'],
            'note' => ['label' => __('Note for everybody'), 'icon' => '📌'],
        ];
    }

    /**
     * @return Settings
     */
    public static function settings(Household $household): array
    {
        $stored = is_array($household->kiosk) ? $household->kiosk : [];
        $settings = array_intersect_key($stored, self::DEFAULTS) + self::DEFAULTS;
        $settings['note'] = (string) $settings['note'];
        $settings['panels'] = array_values(array_intersect(self::PANELS, (array) $settings['panels']));

        $settings['rotation'] = array_values(array_unique(array_filter((array) $settings['rotation'], is_string(...))));
        $settings['nights'] = self::nights((array) $settings['nights']);
        // Up to 1.333 it was a plain list, of which one was enough.
        $groups = $stored['wake_groups'] ?? array_map(fn (mixed $id): array => [['id' => $id, 'on' => true]], (array) ($stored['wake'] ?? []));
        $settings['wake_groups'] = array_values(array_filter(array_map(fn (mixed $group): array => array_map(fn (array $rule): array => ['id' => (int) ($rule['id'] ?? 0), 'on' => (bool) ($rule['on'] ?? true)], array_values(array_filter((array) $group, is_array(...)))), (array) $groups)));
        $settings['stays'] = array_map(intval(...), (array) $settings['stays']);

        /** @var Settings $settings */
        return $settings;
    }

    /**
     * The rules for what may be stored, for the page and the app.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [
            'panels' => ['array'],
            'panels.*' => [Rule::in(self::PANELS)],
            'note' => ['nullable', 'string', 'max:300'],
            'photos' => ['boolean'],
            'seconds' => [Rule::in(self::SECONDS)],
            'dim' => [Rule::in(self::DIMS)],
            'nav' => ['boolean'],
            'party' => ['boolean'],
            'sky' => ['boolean'],
            'guard' => ['boolean'],
            'wake_groups' => ['array', 'max:'.Presence::MAX_GROUPS],
            'wake_groups.*' => ['array', 'min:1', 'max:'.Presence::MAX_RULES],
            'wake_groups.*.*.id' => ['required', 'integer'],
            'wake_groups.*.*.on' => ['required', 'boolean'],
            'hold' => [Rule::in(Presence::HOLDS)],
            'wake_at_night' => ['boolean'],
            'awake' => [Rule::in(self::AWAKES)],
            'relock' => [Rule::in(KioskLock::RELOCKS)],
            'night' => [Rule::in(self::NIGHTS)],
            'nights' => ['array', 'max:7', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $day => $times) {
                    if (! in_array((int) $day, range(1, 7), true) || ! is_array($times) || ! self::isTime($times['from'] ?? null) || ! self::isTime($times['until'] ?? null)) {
                        $fail(__('Please enter both times.'));
                    }
                }
            }],
            'rotate' => [Rule::in(self::ROTATES)],
            'rotation' => ['array', 'max:30'],
            'rotation.*' => ['string', 'regex:'.self::VIEW],
            'stays' => ['array', 'max:30', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $view => $seconds) {
                    if (! preg_match(self::VIEW, (string) $view) || ! in_array((int) $seconds, array_slice(self::ROTATES, 1), true)) {
                        $fail(__('validation.in', ['attribute' => $attribute]));
                    }
                }
            }],
            'effect' => [Rule::in(self::EFFECTS)],
            'pause' => [Rule::in(self::PAUSES)],
            'from' => ['nullable', 'integer', 'between:0,23'],
            'until' => ['nullable', 'integer', 'between:0,23'],
        ];

        return array_combine(array_map(fn (string $key): string => $prefix.$key, array_keys($rules)), $rules);
    }

    private static function isTime(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    /**
     * The dark hours of all seven days (1 is Monday), each beginning in the evening of its day.
     *
     * @param  array<mixed>  $stored
     * @return array<int, array{from: string, until: string}>
     */
    private static function nights(array $stored): array
    {
        $nights = [];

        foreach (range(1, 7) as $day) {
            $times = $stored[$day] ?? null;
            $isWeekend = $day === 5 || $day === 6;
            $nights[$day] = is_array($times) && self::isTime($times['from'] ?? null) && self::isTime($times['until'] ?? null)
                ? ['from' => $times['from'], 'until' => $times['until']]
                : ['from' => $isWeekend ? '23:00' : '22:00', 'until' => $isWeekend ? '08:00' : '06:00'];
        }

        return $nights;
    }

    /**
     * Every view there is, for the bar and the settings.
     *
     * @param  Collection<int, SmartHomeDashboard>  $boards
     * @return array<string, string>
     */
    public static function views(Collection $boards): array
    {
        $views = ['home' => '👪 '.__('Family'), 'week' => '🗓️ '.__('Week'), 'shopping' => '🛒 '.__('Shopping run'), 'calm' => '🌤️ '.__('Clock and weather')];

        foreach ($boards as $board) {
            $views['board-'.$board->id] = ($board->icon ?: '💡').' '.$board->name;
        }

        return $views;
    }

    /**
     * The views that take turns, in their order and each with its seconds; a dashboard that is not there now is left out.
     *
     * @param  Settings  $settings
     * @param  array<string, string>  $views
     * @return list<array{key: string, seconds: int}>
     */
    public static function turns(array $settings, array $views): array
    {
        if ($settings['rotate'] === 0) {
            return [];
        }

        return array_values(array_map(fn (string $key): array => ['key' => $key, 'seconds' => $settings['stays'][$key] ?? $settings['rotate']], array_filter($settings['rotation'], fn (string $key): bool => isset($views[$key]))));
    }

    /**
     * @param  array<string, mixed>  $changes  validated; what is missing stays
     */
    public static function save(Household $household, array $changes): void
    {
        $household->update(['kiosk' => array_intersect_key($changes, self::DEFAULTS) + self::settings($household->refresh()) + (array) $household->kiosk]);
    }

    /**
     * @return Collection<int, KioskImage>
     */
    public static function images(int $householdId): Collection
    {
        return KioskImage::where('household_id', $householdId)->orderBy('id')->get()->toBase();
    }

    /**
     * Smart home dashboards to change to; none while that area is closed or not booked.
     *
     * @return Collection<int, SmartHomeDashboard>
     */
    public static function boards(User $user, int $householdId): Collection
    {
        if (! $user->canUseAddon(Addons::SMART_HOME) || ! ModuleAccess::allowsUrl($user, route('smart-home.index')) || Vault::hidesArea($user, Vault::SMART_HOME)) {
            return collect();
        }

        return SmartHomeDashboard::query()->visibleTo($user, $householdId)->orderBy('position')->orderBy('id')->get(['id', 'name', 'icon', 'personal'])->toBase();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function agenda(User $user, int $householdId, Carbon $from, Carbon $until): array
    {
        return CalendarEvents::between($user, $householdId, $from->copy()->startOfDay(), $until->copy()->endOfDay(),
            [CalendarEvents::TASKS, CalendarEvents::DATES, CalendarEvents::MEALS, CalendarEvents::LIFE, CalendarEvents::EXTERNAL]);
    }

    /**
     * @return Collection<int, ShoppingListEntry>
     */
    public static function shopping(int $householdId): Collection
    {
        return ShoppingListEntry::where('household_id', $householdId)->where('checked', false)
            ->whereIn('shopping_list_id', ShoppingList::where('household_id', $householdId)->select('id'))
            ->orderBy('aisle')->orderBy('position')->orderBy('id')->limit(60)->get()->toBase();
    }

    /**
     * The additional information the household chose; a panel without anything to say is left out.
     *
     * @return array{weather?: list<array{day: string, icon: string, label: string, min: int, max: int, rain: int}>, upcoming?: list<array{day: string, time: ?string, title: string}>, meals?: list<array{day: string, title: string}>, birthdays?: list<array{day: string, name: string, turns: ?int, days: int}>, trip?: array{title: string, days: int}, note?: string}
     */
    public static function extras(User $user, Household $household): array
    {
        $settings = self::settings($household);
        $extras = [];

        foreach ($settings['panels'] as $panel) {
            $extras[$panel] = match ($panel) {
                'weather' => self::weather($user),
                'upcoming' => self::upcoming($user, $household->id),
                'meals' => self::meals($user, $household->id),
                'birthdays' => self::birthdays($user, $household->id),
                'trip' => self::trip($user, $household->id),
                default => trim($settings['note']),
            };
        }

        return array_filter($extras, fn (array|string|null $content): bool => $content !== null && $content !== '' && $content !== []);
    }

    /**
     * The weather outside at the member's place, as long as somebody wants to see it move.
     *
     * @return array{kind: string, level: float, temperature: int, icon: string, label: string}|null
     */
    public static function sky(User $user): ?array
    {
        return $user->weather_latitude !== null && $user->weather_longitude !== null ? Weather::storedNow($user->weather_latitude, $user->weather_longitude) : null;
    }

    /**
     * What is celebrated today: fireworks at the turn of the year, balloons on the birthday of a person or a
     * child of the household. The screen shows it for a few seconds every minute.
     *
     * @return ?array{kind: 'fireworks'|'birthday', text: string}
     */
    public static function celebration(User $user, Household $household): ?array
    {
        if (! self::settings($household)['party']) {
            return null;
        }

        $day = today()->format('m-d');

        if ($day === '12-31' || $day === '01-01') {
            return ['kind' => 'fireworks', 'text' => $day === '12-31' ? __('Have a good start into the new year!') : __('Happy New Year :year!', ['year' => today()->year])];
        }

        $isToday = fn (?Carbon $birthday): bool => $birthday !== null && Contact::nextOccurrence($birthday)->isToday();
        $names = Contact::query()->visibleTo($user, $household->id)->where('visibility', Item::VISIBILITY_SHARED)->whereNotNull('birthday')->orderBy('name')->get()
            ->filter(fn (Contact $contact): bool => $isToday($contact->birthday))->map(fn (Contact $contact): string => $contact->name)
            ->concat(Kid::where('household_id', $household->id)->whereNotNull('birth_date')->get()->filter(fn (Kid $kid): bool => $isToday($kid->birth_date))->map(fn (Kid $kid): string => $kid->name))
            ->unique(fn (string $name): string => mb_strtolower(explode(' ', $name)[0]))->values();

        return $names->isEmpty() ? null : ['kind' => 'birthday', 'text' => __('Happy birthday, :name!', ['name' => $names->join(', ', ' '.__('and').' ')])];
    }

    /**
     * "Today", "Tomorrow", "Friday", "12. Mar".
     */
    public static function day(Carbon $date): string
    {
        $days = (int) today()->diffInDays($date->copy()->startOfDay());

        return match (true) {
            $days === 0 => __('Today'),
            $days === 1 => __('Tomorrow'),
            $days < 7 => $date->translatedFormat('l'),
            default => $date->translatedFormat('j. M'),
        };
    }

    /**
     * What was understood of a spoken appointment, before anything is saved.
     *
     * @return Heard
     */
    public static function hear(User $user, int $householdId, string $text): array
    {
        $parsed = TaskInput::parse(mb_substr(SpokenText::appointment($text), 0, 500), QuickCapture::members($householdId), $user->id);
        $label = $parsed['due'] !== null ? Carbon::parse($parsed['due'])->translatedFormat('l, j. F') : __('Which day?');

        return ['title' => $parsed['title'], 'date' => $parsed['due'], 'time' => $parsed['time'], 'label' => $label.($parsed['time'] !== null ? ' · '.__(':time o’clock', ['time' => $parsed['time']]) : '')];
    }

    /**
     * Puts an appointment into the calendar (a task with date and time); null without a title or a day.
     *
     * @return ?array{message: string, undo: array{kind: string, ids: list<int>}}
     */
    public static function addEvent(User $user, int $householdId, string $text, ?string $date = null): ?array
    {
        $heard = self::hear($user, $householdId, $text);

        if ($heard['title'] === '' || ($heard['date'] ?? $date) === null) {
            return null;
        }

        $task = QuickCapture::task($user, $householdId, SpokenText::appointment($text), $date);

        return $task ? ['message' => __('“:title” is in the calendar.', ['title' => $task->title]), 'undo' => ['kind' => 'item', 'ids' => [$task->id]]] : null;
    }

    /**
     * Puts everything that was said on the own shopping list, never on one of another household.
     *
     * @return ?array{message: string, undo: array{kind: string, ids: list<int>}}
     */
    public static function addShopping(User $user, int $householdId, string $text): ?array
    {
        $bought = array_flip(array_map(fn (string $label): string => IngredientUnits::nameKey($label), ShoppingLists::suggestions($householdId)));
        $items = SpokenText::items(mb_substr($text, 0, 500), fn (string $word): bool => isset($bought[IngredientUnits::nameKey($word)]) || ShoppingAisles::guess($word) !== ShoppingAisles::OTHER);

        if ($items === []) {
            return null;
        }

        $list = MyLists::ownStandard($user, $householdId);
        $ids = [];

        foreach ($items as $item) {
            $entry = ShoppingLists::add($list, $item['label'], $item['quantity'], $user->id);

            // What was on the list before stays there on "Undo".
            if ($entry->wasRecentlyCreated) {
                $ids[] = $entry->id;
            }
        }

        $names = implode(', ', array_map(fn (array $item): string => trim($item['quantity'].' '.$item['label']), $items));

        return ['message' => __(':item is on the list “:list”.', ['item' => $names, 'list' => $list->name]), 'undo' => ['kind' => 'shopping', 'ids' => $ids]];
    }

    /**
     * @return list<array{day: string, icon: string, label: string, min: int, max: int, rain: int}>
     */
    private static function weather(User $user): array
    {
        if ($user->weather_latitude === null || $user->weather_longitude === null) {
            return [];
        }

        $rows = [];

        foreach (Weather::storedDays($user->weather_latitude, $user->weather_longitude) as $date => $weather) {
            if ($date >= today()->toDateString() && count($rows) < 4) {
                $rows[] = ['day' => self::day(Carbon::parse($date))] + $weather;
            }
        }

        return $rows;
    }

    /**
     * @return list<array{day: string, time: ?string, title: string}>
     */
    private static function upcoming(User $user, int $householdId): array
    {
        return array_map(
            fn (array $event): array => ['day' => self::day(Carbon::parse($event['date'])), 'time' => $event['time'], 'title' => (string) $event['title']],
            array_slice(array_filter(self::agenda($user, $householdId, today()->addDay(), today()->addDays(7)), fn (array $event): bool => $event['source'] !== CalendarEvents::MEALS), 0, 8),
        );
    }

    /**
     * @return list<array{day: string, title: string}>
     */
    private static function meals(User $user, int $householdId): array
    {
        if (! $user->canUseAddon(Addons::RECIPES)) {
            return [];
        }

        return array_values(MealPlan::query()->visibleTo($user, $householdId)->where('visibility', Item::VISIBILITY_SHARED)
            ->whereDate('date', '>=', today()->toDateString())->whereDate('date', '<', today()->addDays(7)->toDateString())->orderBy('date')->orderBy('id')->limit(10)->get()
            ->map(fn (MealPlan $meal): array => ['day' => self::day($meal->date), 'title' => $meal->title])->all());
    }

    /**
     * @return list<array{day: string, name: string, turns: ?int, days: int}>
     */
    private static function birthdays(User $user, int $householdId): array
    {
        return array_values(Contact::query()->visibleTo($user, $householdId)->where('visibility', Item::VISIBILITY_SHARED)->whereNotNull('birthday')->get()
            ->map(fn (Contact $contact): array => ['day' => self::day($contact->nextBirthday()), 'name' => $contact->name, 'turns' => $contact->turns(), 'days' => (int) today()->diffInDays($contact->nextBirthday())])
            ->filter(fn (array $row): bool => $row['days'] <= 45)->sortBy('days')->take(5)->all());
    }

    /**
     * @return ?array{title: string, days: int}
     */
    private static function trip(User $user, int $householdId): ?array
    {
        $trip = Trip::query()->visibleTo($user, $householdId)->where('visibility', Item::VISIBILITY_SHARED)->whereDate('ends_on', '>=', today()->toDateString())->orderBy('starts_on')->first();

        return $trip ? ['title' => $trip->title, 'days' => max(0, (int) today()->diffInDays($trip->starts_on, false))] : null;
    }
}
