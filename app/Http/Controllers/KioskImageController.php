<?php

namespace App\Http\Controllers;

use App\Models\KioskImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A photo of the family screen, only for the household it belongs to (web and app).
 */
class KioskImageController extends Controller
{
    public function __invoke(Request $request, int $image): StreamedResponse
    {
        $household = $request->user()->currentHousehold() ?? abort(404);
        $found = KioskImage::where('household_id', $household->id)->find($image) ?? abort(404);
        abort_unless(Storage::disk(KioskImage::DISK)->exists($found->path), 404);

        return Storage::disk(KioskImage::DISK)->response($found->path, null, ['Cache-Control' => 'private, max-age=2592000']);
    }
}
