<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Support\Links;
use App\Support\LinkTargets;
use App\Support\Pages\LinkCards;
use App\Support\Security\ApiTaskLens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API: links between pages, tasks, collection entries and recipes – what a node links to,
 * what links to it, and linking it with anything else.
 */
class LinksController extends ApiController
{
    public function index(string $type, int $id): JsonResponse
    {
        $this->assertVisible($type, $id);

        return $this->ok($this->overview($type, $id));
    }

    public function search(Request $request, string $type, int $id): JsonResponse
    {
        $this->assertVisible($type, $id);
        $term = (string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        $overview = Links::overview($type, $id, $this->user(), $this->household()->id);
        $known = array_map(fn (array $node): string => Links::key($node['type'], $node['id']), $overview['linked']);
        $hidden = array_map(fn (int $task): string => Links::key(Links::ITEM, $task), $this->workTasks());

        return $this->ok($this->nodes(Links::search($term, $this->user(), $this->household()->id, [Links::key($type, $id), ...$known, ...$hidden], 12)));
    }

    /**
     * Everything that can be linked by its title, for relation columns and links in pages; "only" limits
     * it to one kind (LinkTargets::relationTargets()) or, with "card", to what can stand in a page as a card;
     * "keys" asks for the names of known ones instead.
     */
    public function targets(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'only' => ['nullable', 'string', 'max:40'], 'keys' => ['nullable', 'string', 'max:6000']]);

        // Only the names of what is linked already, for a filter by one of them.
        if (filled($data['keys'] ?? null)) {
            $refs = array_filter(array_map(Links::parseKey(...), array_slice(explode(',', $data['keys']), 0, 200)));

            return $this->ok($this->nodes(array_values(Links::nodes(array_values($refs), $this->user(), $this->household()->id))));
        }

        $hidden = array_map(fn (int $task): string => Links::key(Links::ITEM, $task), $this->workTasks());
        $found = Links::search((string) ($data['q'] ?? ''), $this->user(), $this->household()->id, $hidden, 15, (string) ($data['only'] ?? ''));

        // Work tasks are left out of $found already, so both lists are the same length.
        return $this->ok(array_map(fn (array $node, array $full): array => $node + ['path' => (string) parse_url($full['url'], PHP_URL_PATH)], $this->nodes($found), $found));
    }

    /**
     * A web address as a card for a page (LinkCards), as the line that stands in its text.
     */
    public function preview(Request $request): JsonResponse
    {
        $url = $request->validate(['url' => ['required', 'string', 'max:2000']])['url'];
        $markdown = LinkCards::markdown($url, $this->user(), $this->household()->id) ?? abort(422, __('Please enter a valid web address (https://…).'));

        return $this->ok(['markdown' => $markdown]);
    }

    /**
     * What is known about a person, place, trip, vehicle or property, for a card in a page.
     */
    public function card(string $type, int $id): JsonResponse
    {
        $record = LinkTargets::query($type, $this->user(), $this->household()->id)?->find($id) ?? abort(404);
        $node = LinkTargets::node($type, $record);

        return $this->ok(['title' => $node['title'], 'icon' => $node['icon'], 'kind' => $node['kind'], 'path' => (string) parse_url($node['url'], PHP_URL_PATH), 'rows' => LinkTargets::card($type, $record)]);
    }

    public function store(Request $request, string $type, int $id): JsonResponse
    {
        $this->assertVisible($type, $id);
        [$toType, $toId] = $this->target($request);
        $this->assertVisible($toType, $toId);
        Links::addManual($type, $id, $toType, $toId, $this->household()->id, $this->user()->id);

        return $this->ok($this->overview($type, $id), 201);
    }

    public function destroy(Request $request, string $type, int $id): JsonResponse
    {
        $this->assertVisible($type, $id);
        [$toType, $toId] = $this->target($request);
        Links::removeManual($type, $id, $toType, $toId);

        return $this->ok($this->overview($type, $id));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function target(Request $request): array
    {
        return Links::parseKey($request->validate(['key' => ['required', 'string', 'max:40']])['key']) ?? abort(422);
    }

    /**
     * @return array{linked: list<array<string, mixed>>, linked_from: list<array<string, mixed>>}
     */
    private function overview(string $type, int $id): array
    {
        $overview = Links::overview($type, $id, $this->user(), $this->household()->id);

        return ['linked' => $this->nodes($overview['linked']), 'linked_from' => $this->nodes($overview['linkedFrom'])];
    }

    /**
     * Work tasks never show up in the app's normal answers.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function nodes(array $nodes): array
    {
        $work = $this->workTasks();
        $shown = array_filter($nodes, fn (array $node): bool => $node['type'] !== Links::ITEM || ! in_array($node['id'], $work, true));

        return array_values(array_map(fn (array $node): array => [
            'key' => Links::key($node['type'], $node['id']),
            'type' => $node['type'],
            'id' => $node['id'],
            'title' => $node['title'],
            'icon' => $node['icon'],
            'kind' => $node['kind'],
            'removable' => (bool) ($node['removable'] ?? false),
        ], $shown));
    }

    /**
     * @return list<int>
     */
    private function workTasks(): array
    {
        return once(fn (): array => ApiTaskLens::workTaskIds($this->household()->id));
    }

    private function assertVisible(string $type, int $id): void
    {
        if ($type !== Links::ITEM) {
            abort_if(Links::nodes([[$type, $id]], $this->user(), $this->household()->id) === [], 404);

            return;
        }

        ApiTaskLens::guard(Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->findOrFail($id));
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
