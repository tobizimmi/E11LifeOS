<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\User;
use App\Support\NoteMarkdown;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * One living part of a page (a table, a list, the calendar …) on its own: the editor shows it in a
 * frame where it stands in the text, so it is the same while writing as while reading. It decides
 * like the page itself what the member may see.
 */
class PageEmbedController extends Controller
{
    private const ATTRIBUTES = ['type', 'list', 'collection', 'view', 'mode', 'scope', 'page', 'show', 'node', 'url', 'title', 'text', 'image'];

    public function __invoke(Request $request, int $item): View
    {
        /** @var User $user */
        $user = $request->user();
        $household = $user->currentHousehold() ?? abort(404);
        $page = Item::query()->forHousehold($household->id)->visibleTo($user)->ofType(Item::TYPE_NOTE)->findOrFail($item);
        $attributes = [];

        foreach (self::ATTRIBUTES as $name) {
            $value = $request->query($name);

            if (is_string($value) && $value !== '') {
                $attributes[] = $name.'="'.str_replace(['"', '{', '}', "\r", "\n"], ['”', '', '', ' ', ' '], mb_substr($value, 0, 2000)).'"';
            }
        }

        // Only for showing: the page itself is not touched.
        $shown = clone $page;
        $shown->content = ['body' => ':::embed {'.implode(' ', $attributes).'} :::'];

        return view('pages.embed', ['parts' => NoteMarkdown::parts($shown, $user), 'pageId' => $page->id]);
    }
}
