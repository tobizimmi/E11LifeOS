<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Search\DocumentSearch;
use App\Support\Search\EntrySearch;
use App\Support\Search\SearchFilter;
use App\Support\Search\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The search page for the app: own entries by area, and each outside source with a request of its own.
 */
class SearchController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        [$term, $filter, $limit] = $this->search($request);
        $household = $this->user()->currentHousehold() ?? abort(404);
        $areas = EntrySearch::areas();
        $area = $request->validate(['area' => ['sometimes', 'nullable', Rule::in(array_keys($areas))]])['area'] ?? null;
        $search = new EntrySearch($this->user(), $household->id, $term, $filter);
        $found = $area === null ? $search->all($limit + 1) : ($term->tooShort() ? [] : array_filter([$area => $search->area($area, $limit + 1)]));

        return $this->ok([
            'areas' => array_map(fn (string $key, array $hits): array => [
                'key' => $key, 'label' => $areas[$key], 'hits' => array_slice($hits, 0, $limit), 'more' => count($hits) > $limit,
            ], array_keys($found), $found),
            'sources' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys(DocumentSearch::sources($this->user())), DocumentSearch::sources($this->user())),
        ]);
    }

    public function source(Request $request, string $source): JsonResponse
    {
        abort_unless(array_key_exists($source, DocumentSearch::sources($this->user())), 404);
        [$term, $filter, $limit] = $this->search($request);

        try {
            $hits = $term->tooShort() ? [] : DocumentSearch::search($this->user(), $source, $term, $limit + 1, $filter, deep: true);
        } catch (Throwable $exception) {
            report($exception);

            return $this->ok(['hits' => [], 'more' => false, 'failed' => true]);
        }

        return $this->ok(['hits' => array_slice($hits, 0, $limit), 'more' => count($hits) > $limit, 'failed' => false]);
    }

    /**
     * @return array{0: SearchTerm, 1: SearchFilter, 2: int}
     */
    private function search(Request $request): array
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'max:200'],
            'period' => ['sometimes', 'nullable', Rule::in(SearchFilter::PERIODS)],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'order' => ['sometimes', Rule::in(SearchFilter::ORDERS)],
            'titles' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return [
            SearchTerm::parse($data['q']),
            SearchFilter::make((string) ($data['period'] ?? ''), (string) ($data['from'] ?? ''), (string) ($data['to'] ?? ''), $data['order'] ?? 'best', (bool) ($data['titles'] ?? false)),
            (int) ($data['limit'] ?? 10),
        ];
    }
}
