<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Contact;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\Place;
use App\Models\RealEstate;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Life\VehicleStats;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The areas of the app whose records can be linked besides items and recipes (Links): people, places,
 * trips, vehicles and properties. Each has a stable address (/link/{type}/{id}), a node for lists and
 * facts that other places can show: lookup columns and cards in pages.
 */
class LinkTargets
{
    public const CONTACT = 'contact';

    public const PLACE = 'place';

    public const TRIP = 'trip';

    public const VEHICLE = 'vehicle';

    public const REAL_ESTATE = 'real_estate';

    public const TYPES = [self::CONTACT, self::PLACE, self::TRIP, self::VEHICLE, self::REAL_ESTATE];

    /** Direct addresses of a record in texts, by the first part of their path. */
    public const PATHS = ['trips' => self::TRIP, 'vehicles' => self::VEHICLE, 'real-estate' => self::REAL_ESTATE];

    /**
     * @return array<string, array{icon: string, kind: string}>
     */
    public static function kinds(): array
    {
        return [
            self::CONTACT => ['icon' => '👤', 'kind' => __('Contact')],
            self::PLACE => ['icon' => '📍', 'kind' => __('Place')],
            self::TRIP => ['icon' => '🧳', 'kind' => __('Journey')],
            self::VEHICLE => ['icon' => '🚗', 'kind' => __('Vehicle')],
            self::REAL_ESTATE => ['icon' => '🏠', 'kind' => __('Real estate')],
        ];
    }

    /**
     * Records of a kind the member can see; null when the area is not open to them.
     *
     * @return Builder<covariant Model>|null
     */
    public static function query(string $type, User $viewer, int $householdId): ?Builder
    {
        if (! self::isAvailable($type, $viewer)) {
            return null;
        }

        return match ($type) {
            self::CONTACT => Contact::query()->visibleTo($viewer, $householdId),
            self::PLACE => Place::query()->visibleTo($viewer, $householdId),
            self::TRIP => Trip::query()->visibleTo($viewer, $householdId),
            self::VEHICLE => Vehicle::query()->visibleTo($viewer, $householdId),
            self::REAL_ESTATE => RealEstate::query()->visibleTo($viewer, $householdId),
            default => null,
        };
    }

    /**
     * What a relation column can be limited to: value => name ("" = everything).
     *
     * @return array<string, string>
     */
    public static function relationTargets(User $viewer, int $householdId): array
    {
        $targets = ['' => __('Everything'), 'page' => __('Pages'), 'task' => __('Tasks'), 'recipe' => __('Recipes')];

        foreach (self::kinds() as $type => $kind) {
            if (self::isAvailable($type, $viewer)) {
                $targets[$type] = $kind['kind'];
            }
        }

        foreach (Collection::query()->visibleTo($viewer, $householdId)->whereNull('system_key')->orderBy('name')->get() as $collection) {
            $targets['collection:'.$collection->id] = __('Collection “:name”', ['name' => $collection->name]);
        }

        return $targets;
    }

    public static function isAvailable(string $type, User $viewer): bool
    {
        return match ($type) {
            self::CONTACT => ModuleAccess::allowsUrl($viewer, route('people.index')),
            self::PLACE => ModuleAccess::allowsUrl($viewer, route('places.index')),
            self::TRIP => ModuleAccess::allowsUrl($viewer, route('trips.index')),
            self::VEHICLE => ModuleAccess::allowsUrl($viewer, route('vehicles.index')),
            self::REAL_ESTATE => $viewer->canUseAddon(Addons::REAL_ESTATE),
            default => false,
        };
    }

    public static function existsInHousehold(string $type, int $id, int $householdId): bool
    {
        $class = [self::CONTACT => Contact::class, self::PLACE => Place::class, self::TRIP => Trip::class, self::VEHICLE => Vehicle::class, self::REAL_ESTATE => RealEstate::class][$type] ?? null;

        return $class !== null && $class::query()->where('household_id', $householdId)->whereKey($id)->exists();
    }

    public static function typeOf(Model $record): ?string
    {
        return match (true) {
            $record instanceof Contact => self::CONTACT,
            $record instanceof Place => self::PLACE,
            $record instanceof Trip => self::TRIP,
            $record instanceof Vehicle => self::VEHICLE,
            $record instanceof RealEstate => self::REAL_ESTATE,
            default => null,
        };
    }

    public static function titleColumn(string $type): string
    {
        return $type === self::TRIP ? 'title' : 'name';
    }

    /**
     * Where the record is shown.
     */
    public static function page(string $type, Model $record): string
    {
        return match ($type) {
            self::CONTACT => route('people.index', ['person' => $record->getKey()]),
            self::TRIP => route('trips.show', $record->getKey()),
            self::VEHICLE => route('vehicles.show', $record->getKey()),
            self::REAL_ESTATE => route('real-estate.show', $record->getKey()),
            default => route('places.index', ['q' => (string) $record->getAttribute('name')]),
        };
    }

    /**
     * @return array{type: string, id: int, title: string, icon: string, kind: string, url: string, private: bool, page: bool}
     */
    public static function node(string $type, Model $record): array
    {
        return ['type' => $type, 'id' => (int) $record->getKey(), 'title' => (string) $record->getAttribute(self::titleColumn($type))] + self::kinds()[$type]
            + ['url' => route('links.open', [$type, $record->getKey()]), 'private' => $record->getAttribute('visibility') === Item::VISIBILITY_PRIVATE, 'page' => false];
    }

    // ── Facts for lookup columns and cards ──────────────────────────────

    /**
     * What can be shown of a kind: key => name.
     *
     * @return array<string, string>
     */
    public static function facts(string $type): array
    {
        return match ($type) {
            self::CONTACT => ['phone' => __('Phone'), 'email' => __('E-mail'), 'address' => __('Address'), 'birthday' => __('Birthday'), 'relation' => __('Relationship'), 'last_contact' => __('Last contact')],
            self::PLACE => ['address' => __('Address'), 'phone' => __('Phone'), 'url' => __('Website'), 'rating' => __('Rating')],
            self::TRIP => ['dates' => __('Travel dates'), 'destination' => __('Destination'), 'countdown' => __('Days until the trip')],
            self::VEHICLE => ['plate' => __('Number plate'), 'make_model' => __('Model'), 'next' => __('Next date'), 'inspection' => __('Inspection (TÜV)'), 'odometer' => __('Mileage')],
            self::REAL_ESTATE => ['address' => __('Address'), 'status' => __('Status'), 'area' => __('Living area')],
            'task' => ['due' => __('Due'), 'state' => __('Status'), 'assignee' => __('Assigned to')],
            default => [],
        };
    }

    /**
     * One fact as text, null when there is none.
     */
    public static function fact(string $type, Model $record, string $key): ?string
    {
        $text = match (true) {
            $record instanceof Contact => match ($key) {
                'birthday' => $record->birthday?->translatedFormat($record->birth_year_known ? 'j. F Y' : 'j. F'),
                'last_contact' => $record->last_contact_on?->translatedFormat('j. M Y'),
                'phone' => $record->phone,
                'email' => $record->email,
                'address' => $record->address,
                'relation' => $record->relation,
                default => null,
            },
            $record instanceof Place => match ($key) {
                'address' => implode(', ', array_filter([$record->getAttribute('address'), str_contains((string) $record->getAttribute('address'), (string) $record->getAttribute('city')) ? null : $record->getAttribute('city')])),
                'rating' => $record->getAttribute('rating') ? str_repeat('★', (int) $record->getAttribute('rating')) : null,
                'phone', 'url' => $record->getAttribute($key),
                default => null,
            },
            $record instanceof Trip => match ($key) {
                'dates' => trim(self::date($record->getAttribute('starts_on')).' – '.self::date($record->getAttribute('ends_on')), ' –'),
                'destination' => $record->getAttribute('destination'),
                'countdown' => self::countdown($record->getAttribute('starts_on')),
                default => null,
            },
            $record instanceof Vehicle => match ($key) {
                'plate', 'make_model' => $record->getAttribute($key),
                'next' => ($next = VehicleStats::nextDates($record)[0] ?? null) ? $next['label'].': '.self::date($next['date']) : null,
                'inspection' => self::date($record->getAttribute('inspection_due')),
                'odometer' => ($km = $record->currentOdometer()) !== null ? number_format($km, 0, ',', '.').' km' : null,
                default => null,
            },
            $record instanceof RealEstate => match ($key) {
                'address' => implode(', ', array_filter([$record->getAttribute('street'), trim($record->getAttribute('postal_code').' '.$record->getAttribute('city'))])),
                'status' => RealEstate::statusLabels()[$record->getAttribute('status')] ?? null,
                'area' => $record->getAttribute('living_area') ? PropertyDisplay::number((float) $record->getAttribute('living_area')).' m²' : null,
                default => null,
            },
            $record instanceof Item && $type === 'task' => self::taskFact($record, $key),
            default => null,
        };

        return trim((string) $text) ?: null;
    }

    private static function taskFact(Item $task, string $key): ?string
    {
        $collection = $task->collection;

        if (! $collection instanceof Collection) {
            return null;
        }

        $value = fn (string $system): mixed => ($property = $collection->systemProperty($system)) instanceof CollectionProperty ? $task->propertyValue($property) : null;

        return match ($key) {
            'due' => self::date($value('due')),
            'state' => $task->done ? __('Done') : __('Open'),
            'assignee' => ($id = (int) $value('assignee')) > 0 && HouseholdMember::where('household_id', $task->household_id)->where('user_id', $id)->exists() ? User::whereKey($id)->value('name') : null,
            default => null,
        };
    }

    private static function date(mixed $date): ?string
    {
        return blank($date) ? null : Carbon::parse($date)->translatedFormat('j. M Y');
    }

    private static function countdown(mixed $date): ?string
    {
        $days = blank($date) ? -1 : (int) today()->diffInDays(Carbon::parse($date), false);

        return $days < 0 ? null : ($days === 0 ? __('Today') : trans_choice('in :count day|in :count days', $days));
    }

    /**
     * Everything known about a record, for a card in a page.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function card(string $type, Model $record): array
    {
        $rows = [];

        foreach (self::facts($type) as $key => $label) {
            $value = self::fact($type, $record, $key);
            $value !== null && $rows[] = ['label' => $label, 'value' => $value];
        }

        return $rows;
    }
}
