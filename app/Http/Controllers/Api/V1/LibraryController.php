<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\Item;
use App\Support\LibraryActions;
use App\Support\LibraryTree;
use App\Support\PageTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mobile API: pages and collections in one tree, see LibraryTree. The order of the list is the order
 * of the tree; "parent" says below which page something stands.
 */
class LibraryController extends ApiController
{
    private const KEY = ['required', 'string', 'regex:/^(page|collection):\d+$/'];

    public function index(): JsonResponse
    {
        return $this->ok($this->data());
    }

    public function move(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => self::KEY, 'parent' => ['present', 'nullable', 'integer'], 'index' => ['required', 'integer', 'min:0']]);
        $tree = $this->tree();
        abort_if($tree->node($data['key']) === null, 404);
        abort_unless($tree->move($data['key'], $data['parent'] === null ? null : (int) $data['parent'], (int) $data['index']), 422, __('This cannot be moved there.'));

        return $this->ok($this->data());
    }

    public function favorite(Request $request): JsonResponse
    {
        $this->tree()->toggleFavorite($request->validate(['key' => self::KEY])['key']);

        return $this->ok($this->data());
    }

    public function rename(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => self::KEY, 'title' => ['required', 'string', 'max:255'], 'icon' => ['present', 'nullable', 'string', 'max:16']]);
        LibraryActions::rename($this->record($data['key']), $data['title'], $data['icon'], $this->user());

        return $this->ok($this->data());
    }

    public function duplicate(Request $request): JsonResponse
    {
        $copy = LibraryActions::duplicate($this->record($request->validate(['key' => self::KEY])['key']), $this->user(), $this->householdId());

        return $this->ok($this->data() + ['made' => ($copy instanceof Item ? 'page:' : 'collection:').$copy->id], 201);
    }

    /**
     * Pages can be taken back; what stands below them moves to the top. A table is gone with its entries.
     */
    public function destroy(Request $request): JsonResponse
    {
        $record = $this->record($request->validate(['key' => self::KEY])['key']);

        if ($record instanceof Item) {
            return $this->deleted($record);
        }

        $record->delete();

        return $this->ok(['undo' => null]);
    }

    /**
     * Which parts of the tree the member sees, and in which order.
     */
    public function sections(Request $request): JsonResponse
    {
        $data = $request->validate(['order' => ['required', 'array'], 'order.*' => ['string', Rule::in(LibraryTree::SECTIONS)], 'hidden' => ['present', 'array'], 'hidden.*' => ['string', Rule::in(LibraryTree::SECTIONS)]]);
        LibraryTree::save($this->user(), ['order' => array_values(array_unique($data['order'])), 'hidden' => array_values(array_unique($data['hidden']))]);

        return $this->ok($this->data());
    }

    /**
     * What a new page starts with when it is made from a template.
     */
    public function template(Request $request): JsonResponse
    {
        $key = $request->validate(['key' => ['required', 'string', 'max:40']])['key'];

        return $this->ok(PageTemplates::start($key, $this->user(), $this->householdId()) ?? abort(404));
    }

    public function templates(): JsonResponse
    {
        $built = PageTemplates::builtIn();
        $own = PageTemplates::own($this->user(), $this->householdId())->map(fn ($page): array => ['key' => 'page:'.$page->id, 'icon' => $page->displayIcon(), 'title' => (string) $page->title, 'description' => '', 'own' => true])->values()->all();

        return $this->ok([...$own, ...array_map(fn (string $key): array => ['key' => $key, 'icon' => $built[$key]['icon'], 'title' => $built[$key]['title'], 'description' => $built[$key]['description'], 'own' => false], array_keys($built))]);
    }

    public function saveTemplate(int $page): JsonResponse
    {
        $tree = $this->tree();
        abort_if($tree->node('page:'.$page) === null, 404);
        PageTemplates::saveFrom(Item::findOrFail($page), $this->user());

        return $this->ok(null, 201);
    }

    /**
     * The page or table behind a node, to be changed: a protected one only while the areas are open.
     */
    private function record(string $key): Item|Collection
    {
        $tree = $this->tree();
        $node = $tree->node($key) ?? abort(404);
        abort_unless($tree->mayChange($node), 423, __('Please confirm that it is you.'));

        return $node['type'] === 'page' ? Item::findOrFail($node['id']) : Collection::findOrFail($node['id']);
    }

    private function tree(): LibraryTree
    {
        return new LibraryTree($this->user(), $this->householdId());
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, favorites: list<string>, sections: list<array{key: string, name: string, hidden: bool}>}
     */
    private function data(): array
    {
        $tree = $this->tree();
        $nodes = [];
        $walk = function (string $place, int $depth, bool $private) use (&$walk, &$nodes, $tree): void {
            $children = $tree->children($place);

            foreach ($children as $index => $node) {
                $nodes[] = array_diff_key($node, ['url' => 0, 'position' => 0]) + ['depth' => $depth, 'index' => $index, 'section' => $private ? 'private' : 'pages', 'children' => count($tree->children($node['key']))];
                $walk($node['key'], $depth + 1, $private);
            }
        };
        $walk('shared', 0, false);
        $walk('private', 0, true);

        $preferences = LibraryTree::preferences($this->user());
        $names = LibraryTree::sectionNames();

        return [
            'nodes' => $nodes,
            'favorites' => array_column($tree->favorites(), 'key'),
            'sections' => array_map(fn (string $section): array => ['key' => $section, 'name' => $names[$section], 'hidden' => in_array($section, $preferences['hidden'], true)], $preferences['order']),
        ];
    }
}
