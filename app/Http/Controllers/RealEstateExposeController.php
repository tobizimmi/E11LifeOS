<?php

namespace App\Http\Controllers;

use App\Models\RealEstate;
use App\Support\RealEstate\EstateBankFolder;
use App\Support\RealEstate\EstateExpose;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The exposé of a property and the folder for the bank as PDF, for the web app and, with a token,
 * for the mobile app.
 */
class RealEstateExposeController extends Controller
{
    public function expose(Request $request, int $realEstate, string $purpose): Response
    {
        abort_unless(in_array($purpose, EstateExpose::PURPOSES, true), 404);
        $user = $request->user();
        $property = RealEstate::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->find($realEstate) ?? abort(404);

        return $this->pdf(EstateExpose::pdf($property, $purpose, $user), EstateExpose::filename($property, $purpose));
    }

    public function bank(Request $request): Response
    {
        $user = $request->user();
        $household = $user->currentHousehold() ?? abort(404);

        return $this->pdf(EstateBankFolder::pdf($user, $household->id, $request->boolean('names'), $request->boolean('worth')), 'unterlagen-bank-'.now()->format('Y-m-d').'.pdf');
    }

    private function pdf(string $content, string $name): Response
    {
        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'"', 'Cache-Control' => 'private, no-store']);
    }
}
