<?php

namespace App\Http\Controllers;

use App\Support\LinkTargets;
use App\Support\Security\Vault;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Stable address of a person, place, trip, vehicle or property (/link/{type}/{id}), used by links in
 * texts and relation columns; leads to where the record is shown. Bookings and holdings ask for the
 * lock first.
 */
class OpenLinkController extends Controller
{
    public function __invoke(Request $request, string $type, int $id): RedirectResponse
    {
        if (in_array($type, LinkTargets::PROTECTED, true) && ! Vault::allows($request->user(), Vault::FINANCE)) {
            return redirect()->guest(route('vault.unlock'));
        }

        $household = $request->user()->currentHousehold() ?? abort(404);
        $record = LinkTargets::query($type, $request->user(), $household->id)?->find($id) ?? abort(404);

        return redirect(LinkTargets::page($type, $record));
    }
}
