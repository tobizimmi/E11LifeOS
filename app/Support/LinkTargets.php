<?php

namespace App\Support;

use App\Http\Middleware\RequireVault;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Contact;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\Place;
use App\Models\PortfolioPosition;
use App\Models\RealEstate;
use App\Models\Transaction;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Finance\FinanceCategories;
use App\Support\Life\VehicleStats;
use App\Support\Modules\ModuleAccess;
use App\Support\Portfolio\PortfolioLink;
use App\Support\Security\Vault;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The areas of the app whose records can be linked besides items and recipes (Links): people, places,
 * trips, vehicles and properties. Each has a stable address (/link/{type}/{id}), a node for lists and
 * facts that other places can show: lookup columns and cards in pages.
 *
 * PROTECTED ones (bookings, holdings) belong to one member alone: only their owner sees them, only in
 * the browser and only while the protected areas are open. They are offered nowhere unasked and never
 * written into a text, because others read it (see Links::search()).
 */
class LinkTargets
{
    public const CONTACT = 'contact';

    public const PLACE = 'place';

    public const TRIP = 'trip';

    public const VEHICLE = 'vehicle';

    public const REAL_ESTATE = 'real_estate';

    public const TYPES = [self::CONTACT, self::PLACE, self::TRIP, self::VEHICLE, self::REAL_ESTATE];

    public const TRANSACTION = 'transaction';

    public const POSITION = 'position';

    public const PROTECTED = [self::TRANSACTION, self::POSITION];

    public const ALL = [...self::TYPES, ...self::PROTECTED];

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
            self::TRANSACTION => ['icon' => '💶', 'kind' => __('Booking')],
            self::POSITION => ['icon' => '📈', 'kind' => __('Holding')],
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
            self::TRANSACTION => Transaction::query()->where('user_id', $viewer->id)->where('household_id', $householdId),
            self::POSITION => PortfolioPosition::query()->whereHas('portfolio', fn (Builder $query) => $query->where('user_id', $viewer->id)),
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
            // The kind itself is no secret: it can be chosen while the areas are closed.
            if (in_array($type, self::PROTECTED, true) ? self::isOffered($type, $viewer) : self::isAvailable($type, $viewer)) {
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
            self::TRANSACTION, self::POSITION => self::isOffered($type, $viewer) && Vault::allows($viewer, Vault::FINANCE),
            default => false,
        };
    }

    /**
     * Whether the member uses the area of a protected kind, open or not. The iPhone app keeps what it
     * loads on the device and therefore gets none of it.
     */
    private static function isOffered(string $type, User $viewer): bool
    {
        return ! request()->is('api/*') && ($type === self::TRANSACTION ? $viewer->canUseAddon(Addons::FINANCE) : PortfolioLink::enabledFor($viewer));
    }

    /**
     * This answer shows something of a protected area: it is not to be kept (RequireVault).
     */
    public static function noteShown(User $viewer): void
    {
        if (Vault::on($viewer)) {
            request()->attributes->set(RequireVault::SHOWN, true);
        }
    }

    public static function existsInHousehold(string $type, int $id, int $householdId): bool
    {
        if ($type === self::POSITION) {
            return PortfolioPosition::query()->whereKey($id)->whereHas('portfolio', fn (Builder $query) => $query->whereIn('user_id', HouseholdMember::where('household_id', $householdId)->select('user_id')))->exists();
        }

        $class = [self::CONTACT => Contact::class, self::PLACE => Place::class, self::TRIP => Trip::class, self::VEHICLE => Vehicle::class, self::REAL_ESTATE => RealEstate::class, self::TRANSACTION => Transaction::class][$type] ?? null;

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
            $record instanceof Transaction => self::TRANSACTION,
            $record instanceof PortfolioPosition => self::POSITION,
            default => null,
        };
    }

    public static function titleColumn(string $type): string
    {
        return match ($type) {
            self::TRIP => 'title',
            self::TRANSACTION => 'counterparty',
            default => 'name',
        };
    }

    private static function title(string $type, Model $record): string
    {
        if ($record instanceof Transaction) {
            return implode(' · ', [trim((string) $record->counterparty) ?: (Str::limit(trim((string) $record->purpose), 40) ?: __('Booking')), PropertyDisplay::number($record->amount, true), self::date($record->booked_on)]);
        }

        return (string) ($record->getAttribute(self::titleColumn($type)) ?: $record->getAttribute('symbol'));
    }

    /**
     * Records with the term in their name; bookings also by purpose and amount.
     *
     * @param  Builder<covariant Model>  $query
     * @return Builder<covariant Model>
     */
    public static function matching(Builder $query, string $type, string $term): Builder
    {
        $like = '%'.mb_strtolower($term).'%';
        $columns = match ($type) {
            self::TRANSACTION => ['counterparty', 'purpose'],
            self::POSITION => ['name', 'symbol', 'isin'],
            default => [self::titleColumn($type)],
        };
        $amount = str_replace(',', '.', trim($term, ' €-'));

        return $query->where(function (Builder $query) use ($columns, $like, $type, $amount): void {
            foreach ($columns as $column) {
                $query->orWhereRaw('LOWER('.$column.') LIKE ?', [$like]);
            }

            if ($type === self::TRANSACTION && is_numeric($amount)) {
                $query->orWhereBetween('amount', [(float) $amount - 0.004, (float) $amount + 0.004])->orWhereBetween('amount', [-(float) $amount - 0.004, -(float) $amount + 0.004]);
            }
        });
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
            self::TRANSACTION => route('finance.index', ['tab' => 'transactions', 'tx' => $record->getKey()]),
            self::POSITION => route('portfolio.security', ['symbol' => $record->getAttribute('symbol')]),
            default => route('places.index', ['q' => (string) $record->getAttribute('name')]),
        };
    }

    /**
     * @return array{type: string, id: int, title: string, icon: string, kind: string, url: string, private: bool, page: bool, protected: bool}
     */
    public static function node(string $type, Model $record): array
    {
        return ['type' => $type, 'id' => (int) $record->getKey(), 'title' => self::title($type, $record)] + self::kinds()[$type]
            + ['url' => route('links.open', [$type, $record->getKey()]), 'private' => in_array($type, self::PROTECTED, true) || $record->getAttribute('visibility') === Item::VISIBILITY_PRIVATE, 'page' => false, 'protected' => in_array($type, self::PROTECTED, true)];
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
            self::TRANSACTION => ['amount' => __('Amount'), 'date' => __('Date'), 'category' => __('Category'), 'purpose' => __('Purpose')],
            self::POSITION => ['symbol' => __('Symbol'), 'quantity' => __('Quantity'), 'buy_price' => __('Purchase price')],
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
            $record instanceof Transaction => match ($key) {
                'amount' => PropertyDisplay::number($record->amount, true),
                'date' => self::date($record->booked_on),
                'category' => $record->category ? FinanceCategories::label($record->category) : null,
                'purpose' => $record->purpose,
                default => null,
            },
            $record instanceof PortfolioPosition => match ($key) {
                'symbol' => $record->getAttribute('symbol'),
                'quantity' => rtrim(rtrim(number_format((float) $record->getAttribute('quantity'), 4, ',', '.'), '0'), ','),
                'buy_price' => number_format($record->effectiveBuyPrice(), 2, ',', '.').' '.$record->getAttribute('currency'),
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
