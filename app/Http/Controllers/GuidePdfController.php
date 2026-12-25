<?php

namespace App\Http\Controllers;

use App\Support\Guide;
use App\Support\Navigation;
use App\Support\PdfTheme;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The guide as PDF to pass on: all areas the member may use, or the short one for new members.
 */
class GuidePdfController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $householdId = $user->currentHousehold()?->id;
        $short = $request->boolean('short');
        $cards = collect(Guide::cards($user))->groupBy('group');
        $title = $short ? __('Quick guide for members') : __('Guide');

        $html = view('guide.pdf', [
            'title' => $title,
            'short' => $short,
            'address' => (string) config('app.url'),
            'parts' => Guide::short(),
            'groups' => collect(Navigation::groups())->mapWithKeys(fn (string $label, string $group): array => [$label => $cards->get($group, collect())])->filter->isNotEmpty(),
            'theme' => PdfTheme::for($householdId, 'general'),
        ])->render();

        return response(PdfTheme::render($html, $householdId, 'A4'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($short ? 'kurzanleitung' : 'anleitung').'.pdf"',
        ]);
    }
}
