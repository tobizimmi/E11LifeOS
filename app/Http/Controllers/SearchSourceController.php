<?php

namespace App\Http\Controllers;

use App\Support\Search\DocumentSearch;
use App\Support\Search\SearchFilter;
use App\Support\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Throwable;

/**
 * Hits of one outside source (paperless, drives, Google Drive, mails) as a piece of HTML for the
 * palette and the search page. Each source is its own request: a slow one never holds up the
 * others, and the browser drops it as soon as something else is typed.
 */
class SearchSourceController extends Controller
{
    private const MAX = 90;

    public function __invoke(Request $request, string $source): View
    {
        $user = $request->user();
        abort_unless(array_key_exists($source, DocumentSearch::sources($user)), 404);

        // The session is not needed any more; the next request need not wait for this one.
        $request->session()->save();

        $deep = $request->boolean('page');
        $limit = $deep ? max(10, min(self::MAX, $request->integer('limit', 20))) : 6;
        $term = SearchTerm::parse($request->string('q')->toString());
        $filter = SearchFilter::make(...array_map(fn (string $key): string => $request->string($key)->toString(), ['period' => 'period', 'from' => 'from', 'to' => 'to', 'order' => 'order']), titleOnly: $request->boolean('titles'));
        $hits = [];
        $failed = false;

        if (! $term->tooShort()) {
            try {
                $hits = DocumentSearch::search($user, $source, $term, $deep ? $limit + 1 : $limit, $filter, $deep);
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
            }
        }

        return view('search.hits', [
            'hits' => array_slice($hits, 0, $limit),
            'more' => count($hits) > $limit && $limit < self::MAX,
            'term' => $term,
            'failed' => $failed,
            'page' => $deep,
            'note' => $deep && $source === DocumentSearch::MAIL && ! $filter->hasPeriod() ? __('Your newest :count mails are searched. Older ones are found with a period.', ['count' => number_format(DocumentSearch::NEWEST_MAILS_DEEP, 0, ',', '.')]) : null,
        ]);
    }
}
