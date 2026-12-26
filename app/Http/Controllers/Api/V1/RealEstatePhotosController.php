<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Models\RealEstateUnit;
use App\Support\RealEstate\EstatePhotos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The picture folder of a property for the mobile app.
 */
class RealEstatePhotosController extends ApiController
{
    public function index(int $estate): JsonResponse
    {
        return $this->ok($this->payload($this->find($estate)));
    }

    public function store(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(['photo' => ['required', 'image', 'max:'.EstatePhotos::MAX_KILOBYTES]] + EstatePhotos::rules($property));
        $photo = EstatePhotos::store($property, $request->file('photo'), $data, $this->user());

        return $this->ok($this->payload($property) + ['id' => $photo->id], 201);
    }

    public function update(Request $request, int $estate, int $photo): JsonResponse
    {
        $property = $this->find($estate);
        $model = $property->photos()->findOrFail($photo);
        $data = $request->validate(['starred' => ['sometimes', 'boolean'], 'cover' => ['sometimes', 'boolean']] + ($request->has('section') ? EstatePhotos::rules($property) : []));

        if (isset($data['section'])) {
            $model->update(EstatePhotos::clean($data));
        }

        if (isset($data['starred'])) {
            $model->update(['starred' => (bool) $data['starred']]);
        }

        if (isset($data['cover']) && (bool) $data['cover'] !== $model->is_cover) {
            EstatePhotos::toggleCover($model);
        }

        return $this->ok($this->payload($property));
    }

    public function destroy(int $estate, int $photo): JsonResponse
    {
        $property = $this->find($estate);
        $property->photos()->findOrFail($photo)->delete();

        return $this->ok($this->payload($property));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(RealEstate $property): array
    {
        $property->load('photos.unit', 'units');

        return [
            'sections' => RealEstatePhoto::sectionLabels(),
            'rooms' => EstatePhotos::rooms($property),
            'units' => $property->units->map(fn (RealEstateUnit $unit): array => ['id' => $unit->id, 'name' => $unit->name])->values()->all(),
            'photos' => collect(EstatePhotos::groups($property, 'all'))->pluck('photos')->flatten(1)->map(fn (RealEstatePhoto $photo): array => [
                'id' => $photo->id, 'section' => $photo->section, 'unit_id' => $photo->unit_id, 'unit' => $photo->unit?->name, 'room' => $photo->room, 'note' => $photo->note,
                'taken_on' => $photo->taken_on?->toDateString(), 'starred' => $photo->starred, 'cover' => $photo->is_cover,
            ])->values()->all(),
            'max' => EstatePhotos::MAX_PER_PROPERTY,
        ];
    }

    private function find(int $id): RealEstate
    {
        return RealEstate::query()->visibleTo($this->user(), $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.')))->find($id) ?? abort(404);
    }
}
