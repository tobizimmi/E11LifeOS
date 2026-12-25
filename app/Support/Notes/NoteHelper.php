<?php

namespace App\Support\Notes;

use App\Models\Item;
use App\Models\Link;
use App\Models\Space;
use App\Models\Tag;
use App\Models\User;
use App\Support\BrainSearch;
use App\Support\Links;
use Illuminate\Support\Collection;

/**
 * What goes with a note, found by its words and without AI: where it could be filed, which tags and
 * pages fit, and what else in the household is about the same thing.
 */
class NoteHelper
{
    /** A word that is in this many entries says nothing about what a note is about. */
    private const COMMON = 25;

    /** @var list<string> */
    private readonly array $words;

    /** @var Collection<int, Item>|null */
    private ?Collection $found = null;

    public function __construct(private readonly Item $note, private readonly User $user)
    {
        $this->words = BrainSearch::keywords($note->title.' '.mb_substr(strip_tags($note->body()), 0, 600));
    }

    /**
     * Entries about the same thing, best first; what the note is already linked to is left out.
     *
     * @return Collection<int, Item>
     */
    public function related(int $limit = 6): Collection
    {
        $linked = $this->linkedIds();

        return $this->matches()->reject(fn (Item $item): bool => in_array($item->id, $linked, true) || $item->id === $this->note->parent_id || $item->parent_id === $this->note->id)->take($limit)->values();
    }

    /**
     * Pages under which the note would fit, best first.
     *
     * @return Collection<int, Item>
     */
    public function parents(int $limit = 2): Collection
    {
        $inbox = Space::notesInboxFor($this->note->household_id)->id;
        $pages = $this->pages()->reject(fn (Item $page): bool => $page->space_id === $inbox || $page->id === $this->note->id)->keyBy('id');
        $scores = [];

        foreach ($pages as $page) {
            $words = BrainSearch::keywords($page->title);
            $hits = count(array_filter($words, fn (string $word): bool => $this->mentions($word)));

            if ($hits > 0) {
                $scores[$page->id] = 4 * $hits / count($words);
            }
        }

        // Neighbours of similar pages: they are filed where the note probably belongs.
        foreach ($this->matches()->where('type', Item::TYPE_NOTE)->take(8) as $similar) {
            if ($similar->parent_id && isset($pages[$similar->parent_id])) {
                $scores[$similar->parent_id] = ($scores[$similar->parent_id] ?? 0) + 2;
            }
        }

        arsort($scores);

        return collect(array_keys(array_filter($scores, fn (float|int $score): bool => $score >= 2)))->take($limit)->map(fn (int $id): Item => $pages[$id])->values();
    }

    /**
     * Tags of the household that are named in the note or carried by at least two similar entries.
     *
     * @return list<string>
     */
    public function tags(int $limit = 3): array
    {
        $own = $this->note->tags->pluck('name')->all();
        $similar = $this->matches()->take(8)->flatMap(fn (Item $item) => $item->tags->pluck('name'))->countBy()->filter(fn (int $count): bool => $count >= 2)->sortDesc()->keys();
        $named = Tag::where('household_id', $this->note->household_id)->pluck('name')->filter(fn (string $name): bool => mb_strlen($name) >= 3 && $this->mentions(mb_strtolower($name)));

        return $named->concat($similar)->unique()->diff($own)->take($limit)->values()->all();
    }

    /**
     * Pages whose title is written in the note but not linked yet.
     *
     * @return Collection<int, Item>
     */
    public function links(int $limit = 2): Collection
    {
        $linked = $this->linkedIds();

        return $this->pages()->filter(fn (Item $page): bool => $page->id !== $this->note->id && mb_strlen($page->title) >= 4
            && ! in_array($page->id, $linked, true) && $this->mentions(mb_strtolower($page->title)))->take($limit)->values();
    }

    /**
     * The words to look for in archives and mails: the two that say most.
     */
    public function query(): string
    {
        return implode(' ', array_slice($this->words, 0, 2));
    }

    private function mentions(string $text): bool
    {
        return (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($text, '/').'/iu', $this->note->title.' '.$this->note->body());
    }

    /**
     * @return list<int>
     */
    private function linkedIds(): array
    {
        $id = $this->note->id;

        return Link::where(fn ($query) => $query->where('from_type', Links::ITEM)->where('from_id', $id)->where('to_type', Links::ITEM))
            ->orWhere(fn ($query) => $query->where('to_type', Links::ITEM)->where('to_id', $id)->where('from_type', Links::ITEM))
            ->get(['from_id', 'to_id'])->map(fn (Link $link): int => (int) ($link->from_id === $id ? $link->to_id : $link->from_id))->all();
    }

    /**
     * @return Collection<int, Item>
     */
    private function pages(): Collection
    {
        return Item::query()->ofType(Item::TYPE_NOTE)->forHousehold($this->note->household_id)->visibleTo($this->user)->orderBy('title')->get(['id', 'title', 'icon', 'parent_id', 'space_id', 'type'])->toBase();
    }

    /**
     * Entries that share words with the note: a word in the title counts more, a word that is
     * everywhere counts nothing. One shared word is not enough unless it is in the title.
     *
     * @return Collection<int, Item>
     */
    private function matches(): Collection
    {
        if ($this->found !== null) {
            return $this->found;
        }

        $scores = [];
        $items = [];

        foreach ($this->words as $word) {
            $hits = Item::query()->forHousehold($this->note->household_id)->visibleTo($this->user)->whereKeyNot($this->note->id)->where('type', '!=', Item::TYPE_INBOX)
                ->matching($word)->with(['tags', 'collection'])->latest('updated_at')->limit(self::COMMON)->get();

            if ($hits->count() >= self::COMMON) {
                continue;
            }

            foreach ($hits as $item) {
                $items[$item->id] = $item;
                $scores[$item->id] = ($scores[$item->id] ?? 0) + (str_contains(mb_strtolower($item->title), $word) ? 3 : 1);
            }
        }

        arsort($scores);

        return $this->found = collect(array_keys(array_filter($scores, fn (int $score): bool => $score >= 2)))->map(fn (int $id): Item => $items[$id]);
    }
}
