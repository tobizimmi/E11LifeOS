<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Support\Links;
use App\Support\Notes\NoteHelper;
use App\Support\Notes\NoteTidy;
use App\Support\PageMover;
use App\Support\Search\DocumentSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Help with pages for the app: where a quick note could be filed, what is related to a page, and
 * tidying up (empty pages, the same title twice, notes nobody filed).
 */
class PageHelpController extends ApiController
{
    /**
     * Places to file are only offered for quick notes; tags, links and related entries for every page.
     */
    public function show(int $page): JsonResponse
    {
        $note = $this->note($page);
        $helper = new NoteHelper($note, $this->user());
        $unfiled = $note->space_id === Space::notesInboxFor($note->household_id)->id;
        $parents = $unfiled ? $helper->parents() : collect();
        $query = $helper->query();
        $sources = $query !== '' ? DocumentSearch::sources($this->user()) : [];

        return $this->ok([
            'unfiled' => $unfiled,
            'parents' => $this->titles($parents),
            'tags' => $helper->tags(),
            'links' => $this->titles($helper->links()->reject(fn (Item $item): bool => $parents->contains('id', $item->id))),
            'related' => array_values($helper->related()->map(fn (Item $item): array => array_intersect_key(Links::itemNode($item), array_flip(['id', 'title', 'icon', 'kind', 'url', 'page'])))->all()),
            'query' => $query,
            'sources' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($sources), $sources),
        ]);
    }

    public function file(Request $request, int $page): JsonResponse
    {
        $note = $this->note($page);
        $parentId = (int) $request->validate(['parent_id' => ['required', 'integer']])['parent_id'];
        abort_unless(PageMover::parentIsAllowed($note, $parentId, $this->user(), $note->household_id), 404);
        $note->update(['space_id' => null, 'parent_id' => $parentId, 'position' => PageMover::positionForNewChild($note->household_id, $parentId)]);

        return $this->ok();
    }

    /**
     * Back to the quick notes ("Undo" after filing).
     */
    public function unfile(int $page): JsonResponse
    {
        $note = $this->note($page);
        $note->update(['space_id' => Space::notesInboxFor($note->household_id)->id, 'parent_id' => null]);

        return $this->ok();
    }

    public function tag(Request $request, int $page): JsonResponse
    {
        $note = $this->note($page);
        $name = $request->validate(['name' => ['required', 'string', 'max:60']])['name'];
        abort_unless(in_array($name, (new NoteHelper($note, $this->user()))->tags(), true), 422);
        $note->syncTagNames([...$note->tags->pluck('name')->all(), $name]);

        return $this->ok();
    }

    public function link(Request $request, int $page): JsonResponse
    {
        $note = $this->note($page);
        $id = (int) $request->validate(['id' => ['required', 'integer']])['id'];
        abort_unless(Item::query()->forHousehold($note->household_id)->visibleTo($this->user())->whereKey($id)->exists(), 404);
        Links::addManual(Links::ITEM, $note->id, Links::ITEM, $id, $note->household_id, $this->user()->id);

        return $this->ok();
    }

    public function tidy(): JsonResponse
    {
        $tidy = $this->tidyUp();

        return $this->ok([
            'empty' => $this->titles($tidy->empty()),
            'duplicates' => array_values($tidy->duplicates()->map(fn (Collection $pages): array => [
                'id' => $pages->first()->id,
                'title' => $pages->first()->title,
                'pages' => array_values($pages->map(fn (Item $page): array => ['id' => $page->id, 'created_on' => $page->created_at?->toDateString(), 'text' => Str::limit(trim(strip_tags($page->body())), 90)])->all()),
            ])->all()),
            'unfiled' => $this->titles($tidy->unfiled()),
        ]);
    }

    public function merge(int $page): JsonResponse
    {
        $kept = $this->tidyUp()->merge($page) ?? abort(404);

        return $this->ok(['id' => $kept->id, 'title' => $kept->title]);
    }

    /**
     * Deletes pages the tidying list names; anything else on the list of ids is left alone.
     */
    public function clear(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $tidy = $this->tidyUp();
        $pages = $tidy->empty()->concat($tidy->unfiled())->unique('id')->whereIn('id', $ids);
        $pages->each(fn (Item $page) => $page->delete());

        return $this->ok(['deleted' => $pages->count()]);
    }

    /**
     * @param  Collection<int, Item>  $pages
     * @return list<array{id: int, title: string}>
     */
    private function titles(Collection $pages): array
    {
        return array_values($pages->map(fn (Item $page): array => ['id' => $page->id, 'title' => $page->title])->all());
    }

    private function tidyUp(): NoteTidy
    {
        return new NoteTidy($this->user(), $this->household()->id);
    }

    private function note(int $id): Item
    {
        return Item::query()->ofType(Item::TYPE_NOTE)->forHousehold($this->household()->id)->visibleTo($this->user())->with('tags')->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
