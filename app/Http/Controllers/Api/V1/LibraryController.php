<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Item;
use App\Support\LibraryTree;
use App\Support\PageTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API: pages and collections in one tree, see LibraryTree. The order of the list is the order
 * of the tree; "parent" says below which page something stands.
 */
class LibraryController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok($this->data());
    }

    public function move(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'regex:/^(page|collection):\d+$/'], 'parent' => ['present', 'nullable', 'integer'], 'index' => ['required', 'integer', 'min:0']]);
        $tree = $this->tree();
        abort_if($tree->node($data['key']) === null, 404);
        abort_unless($tree->move($data['key'], $data['parent'] === null ? null : (int) $data['parent'], (int) $data['index']), 422, __('This cannot be moved there.'));

        return $this->ok($this->data());
    }

    public function favorite(Request $request): JsonResponse
    {
        $this->tree()->toggleFavorite($request->validate(['key' => ['required', 'string', 'regex:/^(page|collection):\d+$/']])['key']);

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

    private function tree(): LibraryTree
    {
        return new LibraryTree($this->user(), $this->householdId());
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, favorites: list<string>}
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

        return ['nodes' => $nodes, 'favorites' => array_column($tree->favorites(), 'key')];
    }
}
