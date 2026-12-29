<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\Item;
use App\Models\LibraryMark;
use App\Models\Space;
use App\Models\User;
use App\Support\Security\ProtectedCollections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pages and collections in one tree, as in the side menu: a collection can stand below a page, both
 * can be put in any order. Each member chooses which parts of the menu to see and in which order
 * (users.nav_preferences.tree). Headings and lines (LibraryMark) divide the list and open nothing. What sits below something the member may not see moves to the top.
 *
 * @phpstan-type Node array{key: string, type: 'page'|'collection'|'heading'|'divider', id: int, title: string, icon: string, private: bool, protected: bool, parent: ?int, position: int, url: string}
 */
class LibraryTree
{
    public const SECTIONS = ['favorites', 'pages', 'private', 'spaces'];

    /** @var array<string, Node> */
    private array $nodes = [];

    /** @var array<string, list<Node>> */
    private array $children = [];

    public function __construct(private readonly User $user, private readonly int $householdId)
    {
        foreach (self::pages($user, $householdId)->get(['id', 'parent_id', 'title', 'icon', 'visibility', 'position']) as $page) {
            $this->nodes['page:'.$page->id] = [
                'key' => 'page:'.$page->id, 'type' => 'page', 'id' => $page->id, 'title' => (string) $page->title, 'icon' => $page->displayIcon(), 'private' => $page->isPrivate(), 'protected' => false,
                'parent' => $page->parent_id, 'position' => (int) $page->position, 'url' => route('pages.index', ['item' => $page->id]),
            ];
        }

        foreach (self::collections($user, $householdId)->get(['id', 'parent_id', 'name', 'icon', 'visibility', 'position', 'protected']) as $collection) {
            $this->nodes['collection:'.$collection->id] = [
                'key' => 'collection:'.$collection->id, 'type' => 'collection', 'id' => $collection->id, 'title' => (string) $collection->name, 'icon' => $collection->displayIcon(), 'private' => $collection->isPrivate(), 'protected' => (bool) $collection->protected,
                'parent' => $collection->parent_id, 'position' => $collection->position, 'url' => route('collections.show', $collection->id),
            ];
        }

        foreach (LibraryMark::query()->visibleTo($user, $householdId)->get() as $mark) {
            // Its words belong to the page it stands below: who cannot see that one gets nothing of it.
            if ($mark->parent_id !== null && ! isset($this->nodes['page:'.$mark->parent_id])) {
                continue;
            }

            $this->nodes['mark:'.$mark->id] = [
                'key' => 'mark:'.$mark->id, 'type' => $mark->kind === LibraryMark::DIVIDER ? 'divider' : 'heading', 'id' => $mark->id, 'title' => $mark->title, 'icon' => '', 'private' => $mark->visibility === Item::VISIBILITY_PRIVATE, 'protected' => false,
                'parent' => $mark->parent_id, 'position' => $mark->position, 'url' => '',
            ];
        }

        foreach ($this->nodes as $node) {
            $this->children[$this->placeOf($node)][] = $node;
        }

        foreach ($this->children as $place => $nodes) {
            // Arranged by hand first, alphabetical otherwise; collections nobody has placed yet come last.
            usort($nodes, fn (array $a, array $b): int => [self::rank($a), $a['position'], mb_strtolower($a['title'])] <=> [self::rank($b), $b['position'], mb_strtolower($b['title'])]);
            $this->children[$place] = $nodes;
        }
    }

    /**
     * @param  Node  $node
     */
    private static function rank(array $node): int
    {
        return $node['type'] === 'collection' && $node['position'] === 0 ? 1 : 0;
    }

    /**
     * Below a page, or at the top of the shared or the private part.
     *
     * @param  Node  $node
     */
    public function placeOf(array $node): string
    {
        return $node['parent'] !== null && isset($this->nodes['page:'.$node['parent']]) ? 'page:'.$node['parent'] : ($node['private'] ? 'private' : 'shared');
    }

    /**
     * @return Builder<Item>
     */
    private static function pages(User $user, int $householdId): Builder
    {
        return Item::query()->forHousehold($householdId)->visibleTo($user)->ofType(Item::TYPE_NOTE)
            ->where(fn (Builder $query) => $query->whereNull('space_id')
                ->orWhereNotIn('space_id', Space::query()->where('household_id', $householdId)->where('system', true)->select('id')));
    }

    /**
     * @return Builder<Collection>
     */
    private static function collections(User $user, int $householdId): Builder
    {
        return Collection::query()->visibleTo($user, $householdId)->whereNull('system_key');
    }

    /**
     * @return Node|null
     */
    public function node(string $key): ?array
    {
        return $this->nodes[$key] ?? null;
    }

    /**
     * @param  string  $place  "shared", "private" or the key of a page
     * @return list<Node>
     */
    public function children(string $place): array
    {
        return $this->children[$place] ?? [];
    }

    /**
     * The pages above a node, outermost first.
     *
     * @return list<Node>
     */
    public function path(string $key): array
    {
        $path = [];
        $node = $this->nodes[$key] ?? null;

        while ($node !== null && $node['parent'] !== null && ($node = $this->nodes['page:'.$node['parent']] ?? null) !== null && ! isset($path[$node['key']])) {
            $path = [$node['key'] => $node] + $path;
        }

        return array_values($path);
    }

    /**
     * Everything whose name contains the words, wherever it stands.
     *
     * @return list<Node>
     */
    public function search(string $term): array
    {
        $term = mb_strtolower(trim($term));

        return $term === '' ? [] : array_slice(array_values(array_filter($this->nodes, fn (array $node): bool => ! self::isMark($node) && str_contains(mb_strtolower($node['title']), $term))), 0, 50);
    }

    /**
     * Favourites in the order they were added.
     *
     * @return list<Node>
     */
    public function favorites(): array
    {
        $keys = [...array_map(fn (int $id): string => 'page:'.$id, PageBookmarks::favoriteIds($this->user)), ...array_map(fn (int $id): string => 'collection:'.$id, self::preferences($this->user)['favorites'])];

        return array_values(array_intersect_key($this->nodes, array_flip($keys)));
    }

    /**
     * Pages a node can be put below, with their depth: everything but itself and what is below it.
     *
     * @return list<array{id: int, title: string, icon: string, depth: int}>
     */
    public function targets(string $key): array
    {
        $rows = [];
        $walk = function (string $place, int $depth) use (&$walk, &$rows, $key): void {
            foreach ($this->children($place) as $node) {
                if ($node['type'] === 'page' && $node['key'] !== $key) {
                    $rows[] = ['id' => $node['id'], 'title' => $node['title'], 'icon' => $node['icon'], 'depth' => $depth];
                    $walk($node['key'], $depth + 1);
                }
            }
        };
        $walk('shared', 0);
        $walk('private', 0);

        return $rows;
    }

    /**
     * Puts a node below a page (null: to the top of its part) at a place among what is there.
     */
    public function move(string $key, ?int $parentId, int $index): bool
    {
        $node = $this->nodes[$key] ?? null;

        // Also a protected table while the areas are closed: its place says nothing about what is in it.
        if ($node === null) {
            return false;
        }

        if ($parentId !== null && ! isset($this->nodes['page:'.$parentId])) {
            return false;
        }

        // Counted over all pages of the household, so no circle is built through somebody else's private page.
        if ($node['type'] === 'page' && ! PageMover::parentIsAllowed(Item::find($node['id']), $parentId, $this->user, $this->householdId)) {
            return false;
        }

        $place = $parentId !== null ? 'page:'.$parentId : ($node['private'] ? 'private' : 'shared');
        $siblings = array_values(array_filter($this->children($place), fn (array $sibling): bool => $sibling['key'] !== $key));
        array_splice($siblings, max(0, min($index, count($siblings))), 0, [$node]);

        DB::transaction(function () use ($siblings, $node, $parentId): void {
            foreach ($siblings as $position => $sibling) {
                $changes = ['position' => $position + 1] + ($sibling['key'] === $node['key'] ? ['parent_id' => $parentId] : []);
                match ($sibling['type']) {
                    'page' => Item::whereKey($sibling['id'])->update($changes),
                    'collection' => Collection::whereKey($sibling['id'])->update($changes),
                    default => LibraryMark::whereKey($sibling['id'])->update($changes),
                };
            }
        });

        return true;
    }

    /**
     * A heading or a line right above a node, or first in the shared or private part. Answers its key.
     */
    public function addMark(string $kind, string $title, string $place): ?string
    {
        $before = $this->nodes[$place] ?? null;

        if ($before === null && ! in_array($place, ['shared', 'private'], true)) {
            return null;
        }

        $where = $before === null ? $place : $this->placeOf($before);
        $parentId = str_starts_with($where, 'page:') ? $this->nodes[$where]['id'] : null;
        $isPrivate = $parentId !== null ? $this->nodes[$where]['private'] : $where === 'private';
        $mark = LibraryMark::create([
            'household_id' => $this->householdId, 'created_by' => $this->user->id, 'parent_id' => $parentId, 'kind' => $kind, 'title' => $kind === LibraryMark::HEADING ? mb_substr(trim($title), 0, 100) : '',
            'visibility' => $isPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
        ]);
        $index = $before === null ? 0 : (int) array_search($place, array_column($this->children($where), 'key'), true);
        (new self($this->user, $this->householdId))->move('mark:'.$mark->id, $parentId, $index);

        return 'mark:'.$mark->id;
    }

    /**
     * @param  Node  $node
     */
    public static function isMark(array $node): bool
    {
        return in_array($node['type'], LibraryMark::KINDS, true);
    }

    /** One place up or down among its neighbours. */
    public function shift(string $key, int $by): bool
    {
        $node = $this->nodes[$key] ?? null;

        if ($node === null) {
            return false;
        }

        $at = array_search($key, array_column($this->children($this->placeOf($node)), 'key'), true);

        return $this->move($key, isset($this->nodes['page:'.$node['parent']]) ? $node['parent'] : null, max(0, (int) $at + $by));
    }

    /**
     * A protected collection is only renamed, copied or deleted while the protected areas are open.
     *
     * @param  Node  $node
     */
    public function mayChange(array $node): bool
    {
        return ! $node['protected'] || ! ProtectedCollections::areClosed($this->user);
    }

    public function toggleFavorite(string $key): bool
    {
        $node = $this->nodes[$key] ?? abort(404);
        abort_if(self::isMark($node), 422);

        if ($node['type'] === 'page') {
            return PageBookmarks::toggleFavorite(Item::findOrFail($node['id']), $this->user);
        }

        $favorites = self::preferences($this->user)['favorites'];
        $isFavorite = ! in_array($node['id'], $favorites, true);
        self::save($this->user, ['favorites' => $isFavorite ? [...$favorites, $node['id']] : array_values(array_diff($favorites, [$node['id']]))]);

        return $isFavorite;
    }

    /**
     * @return array{order: list<string>, hidden: list<string>, favorites: list<int>}
     */
    public static function preferences(User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['tree'] ?? [];
        $order = array_values(array_unique(array_intersect($stored['order'] ?? [], self::SECTIONS)));

        return [
            'order' => [...$order, ...array_values(array_diff(self::SECTIONS, $order))],
            'hidden' => array_values(array_intersect(self::SECTIONS, $stored['hidden'] ?? [])),
            'favorites' => array_map(intval(...), $stored['favorites'] ?? []),
        ];
    }

    /**
     * @param  array{order?: list<string>, hidden?: list<string>, favorites?: list<int>}  $changes
     */
    public static function save(User $user, array $changes): void
    {
        $user->forceFill(['nav_preferences' => array_merge($user->nav_preferences ?? [], ['tree' => array_merge(self::preferences($user), $changes)])])->save();
    }

    public static function toggleSection(User $user, string $section): void
    {
        abort_unless(in_array($section, self::SECTIONS, true), 422);
        $hidden = self::preferences($user)['hidden'];
        self::save($user, ['hidden' => in_array($section, $hidden, true) ? array_values(array_diff($hidden, [$section])) : [...$hidden, $section]]);
    }

    public static function moveSection(User $user, string $section, int $by): void
    {
        $order = self::preferences($user)['order'];
        $at = array_search($section, $order, true);
        abort_if($at === false, 422);
        $to = $at + ($by < 0 ? -1 : 1);

        if (isset($order[$to])) {
            [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
            self::save($user, ['order' => array_values($order)]);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function sectionNames(): array
    {
        return ['favorites' => __('Favourites'), 'pages' => __('Shared'), 'private' => __('Private'), 'spaces' => __('Spaces')];
    }
}
