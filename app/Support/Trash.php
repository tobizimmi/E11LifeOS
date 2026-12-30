<?php

namespace App\Support;

use App\Models;
use App\Models\Collection;
use App\Models\Item;
use App\Models\RecordVersion;
use App\Models\TrashEntry;
use App\Models\User;
use App\Support\Security\Vault;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Whatever a member deletes stays here for 30 days, wherever it was deleted (browser, app): the record
 * with everything that goes with it, and its files. It is noticed at the model itself, so new pages
 * need nothing for it; a new kind of record belongs into {@see KINDS}.
 */
class Trash
{
    public const DAYS = 30;

    /** Never kept: only of use while the record exists. */
    public const LEFT_OUT = ['collection_changes', 'record_versions', 'shares', 'trash_entries'];

    private const DISKS = ['secure', 'local'];

    /** Kind of record => [name, symbol, protected area]. */
    private const KINDS = [
        Item::class => ['Entry', '📄', null],
        Collection::class => ['Table', '🗃️', null],
        Models\Space::class => ['Space', '🗂️', null],
        Models\Attachment::class => ['File', '📎', null],
        Models\ExternalLink::class => ['Document link', '🔗', Vault::DOCUMENTS],
        Models\Comment::class => ['Comment', '💬', null],
        Models\ChecklistTemplate::class => ['Checklist template', '📋', null],
        Models\Bookmark::class => ['Bookmark', '🔖', null],
        Models\Learning::class => ['Lesson learned', '🎓', null],
        Models\Recipe::class => ['Recipe', '🍳', null],
        Models\RecipeDraft::class => ['Recipe draft', '📝', null],
        Models\RecipeNote::class => ['Recipe note', '📝', null],
        Models\Cookbook::class => ['Cookbook', '📚', null],
        Models\MealPlan::class => ['Meal', '🍽️', null],
        Models\ShoppingList::class => ['Shopping list', '🛒', null],
        Models\ShoppingStore::class => ['Store', '🏪', null],
        Models\LoyaltyCard::class => ['Loyalty card', '💳', null],
        Models\Trip::class => ['Travel plan', '✈️', null],
        Models\TripStop::class => ['Stop of a trip', '📍', null],
        Models\TripBooking::class => ['Booking', '🎫', null],
        Models\TripPackingItem::class => ['Packing item', '🧳', null],
        Models\TripParticipant::class => ['Fellow traveller', '👤', null],
        Models\Place::class => ['Place', '📍', null],
        Models\Contact::class => ['Person', '👤', null],
        Models\GiftIdea::class => ['Gift idea', '🎁', null],
        Models\ContactNote::class => ['Note about a person', '👤', null],
        Models\WishlistItem::class => ['Wish', '🌟', null],
        Models\Kid::class => ['Child', '🧒', null],
        Models\KidChore::class => ['Chore for a child', '🧹', null],
        Models\Habit::class => ['Habit', '✅', null],
        Models\JournalEntry::class => ['Journal entry', '📔', null],
        Models\ReflectionEntry::class => ['Reflection', '💭', null],
        Models\CareerEntry::class => ['Career entry', '💼', null],
        Models\HomeTask::class => ['Maintenance', '🔧', null],
        Models\Meter::class => ['Meter', '🔢', null],
        Models\Vehicle::class => ['Vehicle', '🚗', null],
        Models\VehicleLog::class => ['Vehicle entry', '🚗', null],
        Models\ExpenseGroup::class => ['Expense group', '👥', null],
        Models\Expense::class => ['Expense', '💶', null],
        Models\QuoteComparison::class => ['Quote comparison', '⚖️', null],
        Models\Quote::class => ['Offer of a company', '📄', null],
        Models\Dashboard::class => ['Dashboard', '📊', null],
        Models\Customer::class => ['Customer', '🏢', null],
        Models\Product::class => ['Product', '🏷️', null],
        Models\Invoice::class => ['Invoice', '🧾', null],
        Models\RecurringInvoice::class => ['Recurring invoice', '🧾', null],
        Models\BookkeepingEntry::class => ['Booking', '📒', null],
        Models\TimeEntry::class => ['Time entry', '⏱️', null],
        Models\RealEstate::class => ['House or flat', '🏠', null],
        Models\RealEstateAnalysis::class => ['Analysis', '🏠', null],
        Models\RealEstateBudgetItem::class => ['Trade', '🔨', null],
        Models\RealEstateCost::class => ['Running cost', '🏠', null],
        Models\RealEstateDraw::class => ['Draw', '🏦', null],
        Models\RealEstateHandover::class => ['Handover protocol', '🔑', null],
        Models\RealEstateInvoice::class => ['Invoice', '🧾', null],
        Models\RealEstateLoan::class => ['Loan', '🏦', null],
        Models\RealEstateMaintenance::class => ['Maintenance', '🔧', null],
        Models\RealEstateMeter::class => ['Meter', '🔢', null],
        Models\RealEstatePart::class => ['Building part', '🧱', null],
        Models\RealEstatePhoto::class => ['Photo', '🖼️', null],
        Models\RealEstateRepair::class => ['Repair', '🔧', null],
        Models\RealEstateSubsidy::class => ['Subsidy', '💶', null],
        Models\RealEstateTenant::class => ['Tenant', '👤', null],
        Models\RealEstateTimeEntry::class => ['Time entry', '⏱️', null],
        Models\RealEstateUnit::class => ['Flat', '🚪', null],
        Models\Transaction::class => ['Booking', '💶', Vault::FINANCE],
        Models\BankAccount::class => ['Account', '🏦', Vault::FINANCE],
        Models\FinanceCategory::class => ['Category', '🏷️', Vault::FINANCE],
        Models\FinanceDashboard::class => ['Dashboard', '📊', Vault::FINANCE],
        Models\FinancialReport::class => ['Report', '📈', Vault::FINANCE],
        Models\CashflowEntry::class => ['Cashflow entry', '💶', Vault::FINANCE],
        Models\Financing::class => ['Loan', '🏦', Vault::FINANCE],
        Models\NetWorthItem::class => ['Asset or debt', '💰', Vault::FINANCE],
        Models\SavingsGoal::class => ['Savings goal', '🎯', Vault::FINANCE],
        Models\SavingsPlan::class => ['Savings plan', '📈', Vault::FINANCE],
        Models\Portfolio::class => ['Portfolio', '📈', Vault::FINANCE],
        Models\PortfolioPosition::class => ['Position', '📈', Vault::FINANCE],
        Models\PortfolioTransaction::class => ['Transaction', '📈', Vault::FINANCE],
        Models\WatchlistItem::class => ['Watched security', '👁️', Vault::FINANCE],
        Models\HealthProfile::class => ['Health profile', '❤️', Vault::HEALTH],
        Models\HealthEntry::class => ['Health entry', '❤️', Vault::HEALTH],
        Models\HealthDocument::class => ['Health document', '📄', Vault::HEALTH],
        Models\HealthDocumentFile::class => ['File of a health document', '📎', Vault::HEALTH],
        Models\EmergencyEntry::class => ['Emergency folder entry', '🆘', Vault::HEALTH],
        Models\Automation::class => ['Automation', '⚙️', Vault::SMART_HOME],
        Models\SmartHomeDashboard::class => ['Dashboard', '🏡', Vault::SMART_HOME],
    ];

    /** The record whose deletion is under way. */
    private static ?string $root = null;

    /** @var array<string, true> rows that go with it ("table:id"); their own deletion is part of it */
    private static array $going = [];

    private static bool $off = false;

    private static ?User $by = null;

    private static ?TrashEntry $last = null;

    /**
     * Listens before the models do: their own handlers already remove files.
     */
    public static function watch(): void
    {
        foreach (array_keys(self::KINDS) as $class) {
            Event::listen('eloquent.deleting: '.$class, function (Model $record): void {
                self::keep($record);
            });
            Event::listen('eloquent.deleted: '.$class, function (Model $record): void {
                if (self::$root === $record->getTable().':'.$record->getKey()) {
                    [self::$root, self::$going] = [null, []];
                }
            });
        }

        // Whoever closes an account or a household wants the data gone.
        foreach ([User::class, Models\Household::class] as $class) {
            Event::listen('eloquent.deleting: '.$class, function (): void {
                self::$off = true;
            });
            Event::listen('eloquent.deleted: '.$class, function (): void {
                self::$off = false;
            });
        }
    }

    public static function covers(Model|string $record): bool
    {
        return isset(self::KINDS[is_string($record) ? $record : $record::class]);
    }

    /**
     * Deletes for a member and says where it went.
     */
    public static function delete(User $user, Model $record): ?TrashEntry
    {
        [self::$by, self::$last] = [$user, null];

        try {
            $record->delete();

            return self::$last;
        } finally {
            [self::$by, self::$last] = [null, null];
        }
    }

    /**
     * For clearing up that is nobody's loss.
     */
    public static function without(Closure $work): mixed
    {
        $before = self::$off;
        self::$off = true;

        try {
            return $work();
        } finally {
            self::$off = $before;
        }
    }

    private static function keep(Model $record): void
    {
        $user = self::$by ?? Auth::user();
        $id = $record->getTable().':'.$record->getKey();

        if (self::$off || ! $user instanceof User || isset(self::$going[$id]) || self::isEmpty($record)) {
            return;
        }

        $kept = UndoDelete::snapshot($record, self::LEFT_OUT);
        self::$going = array_fill_keys(array_map(fn (array $row): string => $row[0].':'.($row[1]['id'] ?? ''), $kept['rows']), true);
        self::$root = $id;
        $folder = (string) Str::uuid();
        self::$last = self::store($user, $record, $kept, $folder, self::putAside($kept['rows'], $folder));
    }

    /**
     * @param  array{rows: list<array{0: string, 1: array<string, mixed>}>, references: list<array{0: string, 1: string, 2: list<mixed>, 3: mixed}>}  $kept
     * @param  list<array{0: string, 1: string, 2: string}>  $files
     */
    public static function store(User $user, Model $record, array $kept, string $folder, array $files): TrashEntry
    {
        Storage::disk('secure')->put('trash/'.$folder.'/data', serialize($kept + ['files' => $files]));

        return TrashEntry::create([
            'user_id' => $user->id, ...self::audience($record),
            'kind' => class_basename($record), 'area' => self::areaOf($record), 'title' => self::titleOf($record),
            'parts' => count(array_filter($kept['rows'], fn (array $row): bool => $row[0] === 'items')) - ($record instanceof Item ? 1 : 0), 'files' => count($files), 'folder' => $folder,
        ]);
    }

    /**
     * A second name for the files in our own folder: costs no space, and the original may go.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @return list<array{0: string, 1: string, 2: string}> disk, path, path in the trash
     */
    private static function putAside(array $rows, string $folder): array
    {
        $files = [];

        foreach (self::pathsIn($rows) as $path) {
            foreach (self::DISKS as $disk) {
                if (is_file(Storage::disk($disk)->path($path))) {
                    $aside = 'trash/'.$folder.'/'.count($files);

                    if (self::copy($disk, $path, $aside)) {
                        $files[] = [$disk, $path, $aside];
                    }

                    break;
                }
            }
        }

        return $files;
    }

    /**
     * The files the rows name.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @return list<string>
     */
    public static function pathsIn(array $rows): array
    {
        $found = [];

        foreach ($rows as [$table, $row]) {
            foreach ($row as $column => $value) {
                if (! is_string($value) || $value === '' || ! self::namesFiles($table, (string) $column)) {
                    continue;
                }

                $paths = str_starts_with($value, '[') ? (array) json_decode($value, true) : [$value];
                array_push($found, ...array_values(array_filter($paths, fn (mixed $path): bool => is_string($path) && $path !== '' && ! str_contains($path, '..'))));
            }
        }

        return $found;
    }

    /** Whether a column holds the paths of our own files. */
    public static function namesFiles(string $table, string $column): bool
    {
        return $table !== 'drive_files' && preg_match('/(^|_)(path|photos|images)$/', $column) === 1;
    }

    private static function copy(string $disk, string $from, string $to): bool
    {
        [$source, $target] = [Storage::disk($disk)->path($from), Storage::disk($disk)->path($to)];
        File::ensureDirectoryExists(dirname($target));

        return is_file($target) || @link($source, $target) || @copy($source, $target);
    }

    /**
     * @return Builder<TrashEntry>
     */
    public static function of(User $user): Builder
    {
        return TrashEntry::query()->visibleTo($user, $user->currentHousehold()?->id)->tap(fn (Builder $query) => self::openAreas($query, $user));
    }

    /**
     * Leaves out what belongs to a protected area that is closed right now.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function openAreas(Builder $query, User $user): void
    {
        $areas = array_filter([Vault::FINANCE, Vault::HEALTH, Vault::DOCUMENTS, Vault::SMART_HOME], fn (string $area): bool => ! Vault::hidesArea($user, $area));
        $query->where(fn (Builder $query) => $query->whereNull('area')->orWhereIn('area', $areas));
    }

    /**
     * Whose it was: a stop belongs to those who see the trip, a tenant to those who see the house.
     *
     * @return array{household_id: ?int, shared: bool}
     */
    public static function audience(Model $record): array
    {
        $whole = match (true) {
            isset($record->getAttributes()['trip_id']) && ! isset($record->getAttributes()['household_id']) => Models\Trip::find($record->getAttribute('trip_id')),
            isset($record->getAttributes()['real_estate_id']) => Models\RealEstate::find($record->getAttribute('real_estate_id')),
            default => null,
        } ?? $record;
        $attributes = $whole->getAttributes();

        return [
            'household_id' => $attributes['household_id'] ?? null,
            'shared' => array_key_exists('visibility', $attributes) ? $attributes['visibility'] === Item::VISIBILITY_SHARED : isset($attributes['household_id']) && ! isset($attributes['user_id']),
        ];
    }

    /**
     * @return list<class-string<Model>>
     */
    public static function kinds(): array
    {
        return array_keys(self::KINDS);
    }

    /**
     * @param  class-string<Model>  $class
     */
    public static function label(string $class): string
    {
        return __(self::KINDS[$class][0]);
    }

    /** "move_in_on" as somebody would say it. */
    public static function fieldLabel(string $name): string
    {
        return __(ucfirst(str_replace('_', ' ', (string) preg_replace('/_(on|at|id)$/', '', $name))));
    }

    /**
     * Brings it back; false when it exists again already or what it belonged to is gone.
     */
    public static function restore(TrashEntry $entry): bool
    {
        $stored = Storage::disk('secure')->get('trash/'.$entry->folder.'/data');
        $kept = is_string($stored) ? unserialize($stored, ['allowed_classes' => false]) : null;

        if (! is_array($kept)) {
            return false;
        }

        try {
            $back = UndoDelete::putBack($kept['rows'], $kept['references']);
        } catch (QueryException) {
            $back = false;
        }

        if (! $back) {
            return false;
        }

        foreach ($kept['files'] as [$disk, $path, $aside]) {
            if (is_file(Storage::disk($disk)->path($aside))) {
                self::copy($disk, $aside, $path);
            }
        }

        self::forget($entry);

        return true;
    }

    public static function forget(TrashEntry $entry): void
    {
        foreach (self::DISKS as $disk) {
            Storage::disk($disk)->deleteDirectory('trash/'.$entry->folder);
        }

        $entry->delete();
    }

    /**
     * Removes what is older than 30 days, and folders whose household or member is gone.
     */
    public static function prune(): int
    {
        $old = TrashEntry::where('created_at', '<=', now()->subDays(self::DAYS))->get();
        $old->each(self::forget(...));

        foreach (self::DISKS as $disk) {
            $folders = collect(Storage::disk($disk)->directories('trash'))->keyBy(fn (string $path): string => basename($path));

            foreach ($folders->except(TrashEntry::whereIn('folder', $folders->keys())->pluck('folder')) as $path) {
                // One that is being filled right now has no entry yet.
                if (@filemtime(Storage::disk($disk)->path($path)) < now()->subHour()->timestamp) {
                    Storage::disk($disk)->deleteDirectory($path);
                }
            }
        }

        return $old->count();
    }

    /**
     * @return array{label: string, icon: string}
     */
    public static function kind(TrashEntry|RecordVersion $entry): array
    {
        [$label, $icon] = self::KINDS['App\\Models\\'.$entry->kind] ?? ['Entry', '📄'];

        return ['label' => __($label), 'icon' => $icon];
    }

    public static function areaOf(Model $record): ?string
    {
        if ($record instanceof Models\ContactNote && $record->confidential) {
            return Models\ContactNote::AREA;
        }

        $collection = $record instanceof Item ? $record->collection : $record;

        return $collection instanceof Collection && $collection->protected ? Vault::FINANCE : self::KINDS[$record::class][2];
    }

    public static function titleOf(Model $record): string
    {
        foreach (['title', 'name', 'label', 'original_name', 'vendor', 'description', 'counterparty', 'number', 'body', 'symbol', 'provider', 'url'] as $field) {
            $value = array_key_exists($field, $record->getAttributes()) ? rescue(fn (): mixed => $record->getAttribute($field), null, false) : null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return Str::limit(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value))), 120);
            }
        }

        $date = $record->getAttributes()['date'] ?? $record->getAttributes()['created_at'] ?? null;

        return is_string($date) ? substr($date, 0, 10) : '–';
    }

    /** A page nobody has written on, or a mere link to a document that stays where it is, is no loss. */
    private static function isEmpty(Model $record): bool
    {
        if ($record instanceof Models\ExternalLink) {
            return blank($record->path);
        }

        return $record instanceof Item && trim((string) $record->title) === '' && trim($record->body()) === '' && ! $record->attachments()->exists();
    }
}
