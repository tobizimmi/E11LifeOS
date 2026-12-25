<?php

namespace App\Http\Controllers;

use App\Support\ViewLevel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Switches how much an area shows (Simple, Normal, Everything) and returns to the page.
 */
class ViewLevelController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        ViewLevel::set($request->user(), $request->string('level')->toString(), $request->string('area')->toString() ?: null);

        return back();
    }
}
