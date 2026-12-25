<?php

namespace App\Support\Notes;

use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\Link;
use App\Models\Space;
use App\Models\User;
use App\Support\Links;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Help with tidying up pages: empty ones, several with the same title, and quick notes nobody has
 * filed for weeks. Nothing is changed here without a tap.
 */
class NoteTidy
{
    private const FILE_AFTER_DAYS = 30;

    public function __construct(private readonly User $user, private readonly int $householdId) {}

    /**
     * Pages with a title only: no text, subpages, files, documents, links or public address.
     *
     * @return Collection<int, Item>
     */
    public function empty(): Collection
    {
        return $this->pages()->whereNull('public_token')->where('updated_at', '<', now()->subDay())->whereDoesntHave('attachments')->latest('updated_at')->get()->toBase()
            ->filter(fn (Item $page): bool => trim($page->body()) === '')
            ->reject(fn (Item $page): bool => Item::where('parent_id', $page->id)->exists()
                || ExternalLink::where('linkable_type', Links::ITEM)->where('linkable_id', $page->id)->exists()
                || Link::where(fn (Builder $query) => $query->where('from_type', Links::ITEM)->where('from_id', $page->id))->orWhere(fn (Builder $query) => $query->where('to_type', Links::ITEM)->where('to_id', $page->id))->exists())
            ->values();
    }

    /**
     * Pages with the same title, the oldest first. Private pages only pair up with the member's
     * other private ones, so merging never shows anything to somebody else.
     *
     * @return Collection<int, Collection<int, Item>>
     */
    public function duplicates(): Collection
    {
        return $this->pages()->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_PRIVATE)->where('created_by', $this->user->id)))
            ->oldest()->orderBy('id')->get()->toBase()
            ->groupBy(fn (Item $page): string => $page->visibility.'|'.self::normalize($page->title))
            ->filter(fn (Collection $pages): bool => $pages->count() > 1)->values();
    }

    /**
     * @return Collection<int, Item>
     */
    public function unfiled(): Collection
    {
        return $this->pages()->where('space_id', Space::notesInboxFor($this->householdId)->id)->where('updated_at', '<', now()->subDays(self::FILE_AFTER_DAYS))->oldest('updated_at')->get()->toBase();
    }

    public function count(): int
    {
        return $this->empty()->count() + $this->duplicates()->count() + $this->unfiled()->count();
    }

    public function delete(int $id): bool
    {
        $page = $this->empty()->concat($this->unfiled())->firstWhere('id', $id);

        return (bool) $page?->delete();
    }

    /**
     * Puts pages with the same title into the oldest one: texts that differ one below the other,
     * with tags, files, documents, subpages and links.
     */
    public function merge(int $id): ?Item
    {
        $pages = $this->duplicates()->first(fn (Collection $pages): bool => $pages->contains('id', $id));

        if ($pages === null) {
            return null;
        }

        return DB::transaction(function () use ($pages): Item {
            /** @var Item $keep */
            $keep = $pages->first();
            $texts = $pages->map(fn (Item $page): string => trim($page->body()))->filter()->unique();

            foreach ($pages->slice(1) as $page) {
                $keep->tags()->syncWithoutDetaching($page->tags()->pluck('tags.id'));
                $page->attachments()->update(['item_id' => $keep->id]);
                Item::where('parent_id', $page->id)->whereKeyNot($keep->id)->update(['parent_id' => $keep->id]);
                ExternalLink::where('linkable_type', Links::ITEM)->where('linkable_id', $page->id)->update(['linkable_id' => $keep->id]);

                foreach (Link::where('source', '!=', Link::SOURCE_BODY)->where(fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('from_type', Links::ITEM)->where('from_id', $page->id))->orWhere(fn (Builder $query) => $query->where('to_type', Links::ITEM)->where('to_id', $page->id)))->get() as $link) {
                    $other = $link->from_type === Links::ITEM && (int) $link->from_id === $page->id ? [$link->to_type, (int) $link->to_id] : [$link->from_type, (int) $link->from_id];
                    Links::addManual(Links::ITEM, $keep->id, $other[0], $other[1], $this->householdId, $this->user->id);
                }

                if ($keep->parent_id === $page->id) {
                    $keep->forceFill(['parent_id' => $page->parent_id])->save();
                }
            }

            $this->redirectLinks($pages->slice(1)->pluck('id')->all(), $keep->id);
            $keep->refresh()->update(['content' => ['body' => $texts->implode("\n\n---\n\n")]]);
            $pages->slice(1)->each(fn (Item $page) => $page->fresh()?->delete());

            return $keep;
        });
    }

    /**
     * Links in texts to the pages that go now lead to the one that stays.
     *
     * @param  list<int>  $from
     */
    private function redirectLinks(array $from, int $to): void
    {
        foreach ($from as $id) {
            Item::query()->forHousehold($this->householdId)->where('content', 'like', '%items%'.$id.'%')->get()->each(function (Item $item) use ($id, $to): void {
                $body = (string) preg_replace('#/items/'.$id.'(?![\d/])#', '/items/'.$to, $item->body());

                if ($body !== $item->body()) {
                    $item->update(['content' => ['body' => $body] + ($item->content ?? [])]);
                }
            });
        }
    }

    private static function normalize(string $title): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($title)));
    }

    /**
     * @return Builder<Item>
     */
    private function pages(): Builder
    {
        return Item::query()->ofType(Item::TYPE_NOTE)->forHousehold($this->householdId)->visibleTo($this->user);
    }
}
