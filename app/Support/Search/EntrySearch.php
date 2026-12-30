<?php

namespace App\Support\Search;

use App\Models\Bookmark;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Learning;
use App\Models\LoyaltyCard;
use App\Models\Place;
use App\Models\Recipe;
use App\Models\ShoppingListEntry;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Addons;
use App\Support\Guide;
use App\Support\Modules\ModuleAccess;
use App\Support\Portfolio\PortfolioLink;
use App\Support\RealEstate\RealEstateLink;
use App\Support\Security\Vault;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Search in the app's own entries, area by area: for the palette (⌘K), the search page and the app.
 * What lives outside (paperless, drives, mails) is in {@see DocumentSearch}.
 *
 * @phpstan-type Hit array{label: string, detail: string, url: string, private: bool, date: ?string}
 */
class EntrySearch
{
    /** Lessons are stored encrypted, so they are compared after reading. */
    private const NEWEST_LEARNINGS = 1000;

    public function __construct(private User $user, private int $householdId, private SearchTerm $term, private SearchFilter $filter = new SearchFilter) {}

    /**
     * The searchable areas with their headings, in the order they are shown.
     *
     * @return array<string, string>
     */
    public static function areas(): array
    {
        return [
            'pages' => __('Pages'), 'tasks' => __('To-Do'), 'collections' => __('Collections'), 'inbox' => __('Inbox'),
            'recipes' => __('Recipes'), 'portfolio' => __('Portfolio'), 'real-estate' => __('Real estate'), 'shopping' => __('Shopping List'),
            'trips' => __('Trips'), 'people' => __('People'), 'places' => __('Places'), 'learnings' => __('Lessons learned'),
            'bookmarks' => __('Bookmarks'), 'bookings' => __('Bookings'), 'cards' => __('Loyalty cards'), 'vehicles' => __('Vehicles'),
            'tags' => __('Tags'), 'guide' => __('Guide'),
        ];
    }

    /**
     * Areas with hits; $limits raises the number for single areas.
     *
     * @param  array<string, int>  $limits
     * @return array<string, list<Hit>>
     */
    public function all(int $limit, array $limits = []): array
    {
        if ($this->term->tooShort()) {
            return [];
        }

        $found = [];

        foreach (array_keys(self::areas()) as $area) {
            $found[$area] = $this->area($area, $limits[$area] ?? $limit);
        }

        return array_filter($found);
    }

    /**
     * Hits of one area; hits in areas locked for the member (or not licensed) stay hidden.
     *
     * @return list<Hit>
     */
    public function area(string $area, int $limit): array
    {
        $hits = match ($area) {
            'pages' => $this->items(Item::TYPE_NOTE, $limit, fn (Item $item): string => route('pages.index', ['item' => $item->id])),
            'tasks' => $this->items(Item::TYPE_TODO, $limit, $this->entryUrl(...)),
            'collections' => $this->items(Item::TYPE_ENTRY, $limit, $this->entryUrl(...)),
            'inbox' => $this->items(Item::TYPE_INBOX, $limit, fn (): string => route('inbox.index')),
            'recipes' => $this->user->canUseAddon(Addons::RECIPES) ? $this->rows(
                Recipe::query()->visibleTo($this->user, $this->householdId), ['recipes.title', 'recipes.description', 'recipes.ingredients'], 'recipes.updated_at', $limit,
                fn (Recipe $recipe): array => $this->hit('🍳 '.$recipe->title, route('recipes.show', $recipe), $recipe->isPrivate(), $recipe->updated_at, (string) $recipe->description."\n".collect($recipe->scaledIngredients())->pluck('name')->implode(', ')),
            ) : [],
            'portfolio' => $this->user->canUseAddon(Addons::PORTFOLIO) ? $this->undated(fn (): array => PortfolioLink::search($this->user, $this->term->plain(), $limit)) : [],
            'real-estate' => $this->undated(fn (): array => RealEstateLink::search($this->user, $this->householdId, $this->term->plain(), $limit)),
            'shopping' => $this->rows(
                ShoppingListEntry::query()->where('household_id', $this->householdId), ['label', 'note'], 'updated_at', $limit,
                fn (ShoppingListEntry $entry): array => $this->hit($entry->label, route('shopping-list.index'), false, null, (string) $entry->note),
            ),
            'trips' => $this->rows(
                Trip::query()->visibleTo($this->user, $this->householdId), ['title', 'destination', 'notes'], 'starts_on', $limit,
                fn (Trip $trip): array => $this->hit('🧳 '.$trip->title.' · '.$trip->starts_on->format('m/Y'), route('trips.show', $trip), $this->isPrivate($trip), $trip->starts_on, $trip->destination."\n".$trip->notes),
            ),
            'people' => $this->rows(
                Contact::query()->visibleTo($this->user, $this->householdId), ['name', 'relation', 'phone', 'more_phones', 'email', 'more_emails', 'address', 'notes'], 'updated_at', $limit,
                fn (Contact $contact): array => $this->hit('👤 '.$contact->name, route('people.index', ['person' => $contact->id]), $this->isPrivate($contact), $contact->updated_at, implode("\n", array_filter([$contact->relation, $contact->phone, $contact->email, $contact->address, $contact->notes]))),
            ),
            'places' => $this->rows(
                Place::query()->visibleTo($this->user, $this->householdId), ['name', 'city', 'address', 'cuisine', 'hint', 'notes'], 'updated_at', $limit,
                fn (Place $place): array => $this->hit('📍 '.$place->name.($place->city ? ' · '.$place->city : ''), route('places.index'), $this->isPrivate($place), $place->updated_at, implode("\n", array_filter([$place->hint, $place->cuisine, $place->address, $place->notes]))),
            ),
            'learnings' => $this->learnings($limit),
            'bookmarks' => $this->rows(
                Bookmark::query()->visibleTo($this->user, $this->householdId), ['title', 'description', 'comment', 'summary', 'url'], 'created_at', $limit,
                fn (Bookmark $bookmark): array => $this->hit('🔖 '.($bookmark->title ?: $bookmark->url), route('bookmarks.index'), $this->isPrivate($bookmark), $bookmark->created_at, implode("\n", array_filter([$bookmark->comment, $bookmark->description, $bookmark->summary]))),
            ),
            'bookings' => $this->user->canUseAddon(Addons::FINANCE) ? $this->rows(
                Transaction::query()->where('household_id', $this->householdId)->where('user_id', $this->user->id), ['counterparty', 'purpose'], 'booked_on', $limit,
                fn (Transaction $transaction): array => $this->hit('💶 '.($transaction->counterparty ?: $transaction->purpose).' · '.number_format((float) $transaction->amount, 2, ',', '.').' € · '.$transaction->booked_on->format('d.m.Y'), route('finance.index', ['tab' => 'transactions', 'q' => $this->term->plain()]), false, $transaction->booked_on, $transaction->counterparty ? (string) $transaction->purpose : ''),
            ) : [],
            'cards' => $this->rows(
                LoyaltyCard::query()->visibleTo($this->user, $this->householdId), ['name'], 'updated_at', $limit,
                fn (LoyaltyCard $card): array => $this->hit('💳 '.$card->name, route('loyalty-cards.index'), $this->isPrivate($card), $card->updated_at),
            ),
            'vehicles' => $this->rows(
                Vehicle::query()->visibleTo($this->user, $this->householdId), ['name', 'make_model', 'plate'], 'updated_at', $limit,
                fn (Vehicle $vehicle): array => $this->hit('🚗 '.$vehicle->name, route('vehicles.index'), $this->isPrivate($vehicle), $vehicle->updated_at, implode(' · ', array_filter([$vehicle->make_model, $vehicle->plate]))),
            ),
            'tags' => $this->undated(fn (): array => Tag::usedOnItemsVisibleTo($this->user, $this->householdId)
                ->whereRaw("name LIKE ? ESCAPE '|'", [SearchTerm::like(ltrim($this->term->plain(), '#'))])->orderBy('name')->limit($limit)->get()
                ->map(fn (Tag $tag): array => ['label' => '#'.$tag->name, 'url' => route('pages.index', ['tag' => $tag->name]), 'private' => false])->all()),
            'guide' => $this->undated(fn (): array => array_map(
                fn (array $hit): array => ['label' => '❔ '.$hit['title'], 'url' => $hit['url'], 'private' => false, 'detail' => $hit['text']],
                Guide::search($this->user, $this->term->plain(), min($limit, 10)),
            )),
            default => [],
        };

        return array_values(array_filter($hits, fn (array $hit): bool => ModuleAccess::allowsUrl($this->user, $hit['url']) && ! Vault::hides($this->user, $hit['url'])));
    }

    private function entryUrl(Item $item): string
    {
        return route('collections.show', ['collection' => $item->collection_id, 'entry' => $item->id]);
    }

    /**
     * @param  callable(Item): string  $url
     * @return list<Hit>
     */
    private function items(string $type, int $limit, callable $url): array
    {
        $columns = ['items.title', "JSON_EXTRACT(items.content, '$.body')"];

        // Entries also by the texts in their fields; bare digits would match their internal numbers.
        if ($type === Item::TYPE_ENTRY && preg_match('/\p{L}{2}/u', $this->term->plain()) === 1) {
            $columns[] = 'items.properties';
        }

        return $this->rows(
            Item::query()->forHousehold($this->householdId)->visibleTo($this->user)->ofType($type), $columns, 'items.updated_at', $limit,
            fn (Item $item): array => $this->hit($item->title, $url($item), $item->isPrivate(), $item->updated_at, $item->body()),
            fn (Builder $query, string $like) => $query->orWhereHas('tags', fn (Builder $tags) => $tags->where('name', 'like', $like)),
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns  the first one is the title
     * @param  callable(TModel): Hit  $hit
     * @param  (callable(Builder<TModel>, string): mixed)|null  $or
     * @return list<Hit>
     */
    private function rows(Builder $query, array $columns, string $date, int $limit, callable $hit, ?callable $or = null): array
    {
        $this->term->apply($query, $this->filter->titleOnly ? [$columns[0]] : $columns, $this->filter->titleOnly ? null : $or);

        $query->when($this->filter->from, fn (Builder $query, Carbon $from) => $query->where($date, '>=', $from))
            ->when($this->filter->to, fn (Builder $query, Carbon $to) => $query->where($date, '<=', $to))
            // The best hits carry the word in their title, then the newest.
            ->when($this->filter->order === 'best', fn (Builder $query) => $query->orderByRaw('CASE WHEN LOWER(COALESCE('.$columns[0].", '')) LIKE ? ESCAPE '|' THEN 0 ELSE 1 END", [SearchTerm::like($this->term->needles[0] ?? '')]))
            ->orderBy($date, $this->filter->order === 'oldest' ? 'asc' : 'desc');

        return array_values($query->limit($limit)->get()->map($hit)->all());
    }

    /**
     * Hits without a date: they do not belong to any period.
     *
     * @param  callable(): array<int, array{label: string, url: string, private: bool, detail?: string}>  $search
     * @return list<Hit>
     */
    private function undated(callable $search): array
    {
        if ($this->filter->hasPeriod()) {
            return [];
        }

        return array_values(array_map(
            fn (array $row): array => ['label' => $row['label'], 'detail' => $row['detail'] ?? '', 'url' => $row['url'], 'private' => $row['private'], 'date' => null],
            array_filter($search(), fn (array $row): bool => ! $this->term->hitsExcluded($row['label'])),
        ));
    }

    /**
     * @return list<Hit>
     */
    private function learnings(int $limit): array
    {
        return array_values(Learning::query()->visibleTo($this->user, $this->householdId)
            ->when($this->filter->from, fn (Builder $query, Carbon $from) => $query->where('created_at', '>=', $from))
            ->when($this->filter->to, fn (Builder $query, Carbon $to) => $query->where('created_at', '<=', $to))
            ->orderBy('id', $this->filter->order === 'oldest' ? 'asc' : 'desc')->limit(self::NEWEST_LEARNINGS)->get()
            ->filter(fn (Learning $learning): bool => $this->term->matches($learning->title.($this->filter->titleOnly ? '' : ' '.$learning->body)))
            ->take($limit)
            ->map(fn (Learning $learning): array => $this->hit('🎓 '.$learning->title, route('learnings.index', ['tab' => 'library', 'q' => $this->term->plain()]), $learning->isPrivate(), $learning->created_at, (string) $learning->body))
            ->all());
    }

    private function isPrivate(Model $model): bool
    {
        return $model->getAttribute('visibility') === Item::VISIBILITY_PRIVATE;
    }

    /**
     * @return Hit
     */
    private function hit(string $label, string $url, bool $private, ?DateTimeInterface $date, string $text = ''): array
    {
        $text = trim($text);

        return [
            'label' => $label,
            'detail' => DocumentSearch::snippet($text, $this->term->plain()) ?: Str::limit(Str::squish($text), 100),
            'url' => $url,
            'private' => $private,
            'date' => $date?->format('Y-m-d'),
        ];
    }
}
