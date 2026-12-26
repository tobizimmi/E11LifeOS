<?php

namespace App\Http\Controllers;

use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Support\RealEstate\EstatePhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pictures of a property as files, for the web app and, with a token, for the mobile app.
 */
class RealEstatePhotoController extends Controller
{
    public function show(Request $request, int $realEstate, int $photo): StreamedResponse
    {
        $model = $this->find($request, $realEstate)->photos()->findOrFail($photo);
        $path = $request->boolean('small') ? $model->thumb_path : $model->path;
        abort_unless(Storage::disk(RealEstatePhoto::DISK)->exists($path), 404);
        $name = (Str::slug($model->place(), '-', 'de') ?: 'bild').'-'.$model->id.'.jpg';

        return Storage::disk(RealEstatePhoto::DISK)->response($path, $name, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400'], $request->boolean('download') ? 'attachment' : 'inline');
    }

    /**
     * The starred pictures, or those of a section, as ZIP.
     */
    public function zip(Request $request, int $realEstate): BinaryFileResponse
    {
        $property = $this->find($request, $realEstate);
        $view = $request->string('view', 'starred')->toString();
        $photos = collect(EstatePhotos::groups($property, $view, $request->integer('unit') ?: null))->pluck('photos')->flatten(1);

        return response()->download(EstatePhotos::archive($photos), 'bilder-'.Str::slug($property->name).'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function find(Request $request, int $id): RealEstate
    {
        $user = $request->user();

        return RealEstate::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->find($id) ?? abort(404);
    }
}
