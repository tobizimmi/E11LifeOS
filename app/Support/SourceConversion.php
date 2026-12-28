<?php

namespace App\Support;

use App\Events\HouseholdItemsChanged;
use App\Models\Collection;
use App\Models\Item;
use App\Models\User;
use App\Support\Import\CollectionImporter;
use App\Support\Security\ProtectedCollections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * From a photo, a PDF, a text or a web address to a table or a page: reads the source (SourceAi),
 * and saves what the member has checked. Used by the browser (brain.convert) and the app.
 *
 * @phpstan-type Proposal array{kind: 'table'|'page', title: string, icon: string, columns: list<array{name: string, type: string}>, rows: list<list<string>>, body: string}
 */
class SourceConversion
{
    public const MOST_FILES = 5;

    private const PER_HOUR = 20;

    /**
     * @return list<string>
     */
    public static function fileRules(): array
    {
        return ['file', 'mimetypes:'.implode(',', SourceAi::MEDIA_TYPES), 'max:20480'];
    }

    /**
     * @param  list<UploadedFile>  $files
     * @param  ''|'table'|'page'  $wish
     * @return Proposal
     *
     * @throws AiException
     */
    public static function read(User $user, array $files, string $text, string $link, string $wish): array
    {
        $key = 'source-convert:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw new AiException(__('Too many questions in a short time. Please try again in a few minutes.'));
        }

        if (trim($link) !== '') {
            $page = LinkPreview::fetchText(trim($link), SourceAi::MOST_TEXT);

            if ($page === '') {
                throw new AiException(__('This web page could not be read. Copy its text and paste it instead.'));
            }

            $text = trim($text."\n\n".$page);
        }

        $sources = [];

        foreach (array_slice($files, 0, self::MOST_FILES) as $file) {
            // Photos are turned the right way round and made smaller, their place and camera data stay here.
            $sources[] = $file->getMimeType() === 'application/pdf'
                ? ['data' => (string) file_get_contents($file->getRealPath()), 'mediaType' => 'application/pdf']
                : rescue(fn (): array => RecipeImages::forAi($file), fn () => throw new AiException(__('This picture cannot be read.')), false);
        }

        if ($sources === [] && trim($text) === '') {
            throw new AiException(__('Choose a photo or a PDF, paste a text or enter a web address.'));
        }

        RateLimiter::hit($key, 3600);

        return app(SourceAi::class)->read($sources, $text, $wish);
    }

    /**
     * Saves the checked proposal: as a page, a new table, or as further lines of a table.
     *
     * @param  Proposal  $proposal
     */
    public static function save(User $user, int $householdId, array $proposal, bool $private, ?int $collectionId = null): Item|Collection
    {
        if ($proposal['kind'] === SourceAi::PAGE) {
            return Item::create([
                'household_id' => $householdId, 'type' => Item::TYPE_NOTE, 'title' => $proposal['title'], 'icon' => $proposal['icon'] ?: null, 'content' => ['body' => $proposal['body']],
                'created_by' => $user->id, 'visibility' => $private ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED, 'position' => PageMover::positionForNewChild($householdId, null),
            ]);
        }

        $headers = array_column($proposal['columns'], 'name');
        $target = $collectionId === null ? null : self::targets($user, $householdId)->findOrFail($collectionId)->load('properties');

        $collection = DB::transaction(function () use ($user, $householdId, $proposal, $private, $headers, $target): Collection {
            if ($target !== null) {
                $mapping = [];

                foreach (CollectionImporter::suggestMapping($target, $headers) as $index => $place) {
                    // The first column always names the entry.
                    $mapping[$index] = $index === 0 ? CollectionImporter::TITLE : ($place === CollectionImporter::TITLE ? CollectionImporter::NEW : $place);
                }

                CollectionImporter::import($target, $headers, $proposal['rows'], $mapping, $user, $householdId);

                return $target;
            }

            $collection = Collection::create([
                'household_id' => $householdId, 'name' => $proposal['title'], 'icon' => $proposal['icon'] ?: Collection::DEFAULT_ICON, 'title_name' => $headers[0] ?? null, 'default_view' => 'table',
                'visibility' => $private ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED, 'created_by' => $user->id,
            ]);
            $mapping = [CollectionImporter::TITLE];

            foreach (array_slice($proposal['columns'], 1, null, true) as $index => $column) {
                $property = $collection->properties()->create(['name' => $column['name'], 'type' => $column['type'], 'options' => $column['type'] === 'select' ? [] : null, 'position' => $index]);
                $mapping[$index] = 'property:'.$property->getKey();
            }

            CollectionImporter::import($collection->load('properties'), $headers, $proposal['rows'], $mapping, $user, $householdId);

            return $collection;
        });

        HouseholdItemsChanged::dispatch($householdId, 'collection');

        return $collection;
    }

    /**
     * Tables that lines can be added to; protected ones only while they are open.
     *
     * @return Builder<Collection>
     */
    public static function targets(User $user, int $householdId): Builder
    {
        return Collection::query()->visibleTo($user, $householdId)->whereNull('system_key')
            ->when(ProtectedCollections::areClosed($user), fn ($query) => $query->where('protected', false));
    }
}
