<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\RealEstate;
use App\Support\RealEstate\Deposits;
use App\Support\RealEstate\Landlord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What belongs to all let properties together: the deposits and the landlord's details.
 */
class RealEstateDepositsController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok(Deposits::all($this->user(), $this->currentHousehold()->id) + ['states' => Deposits::statusLabels()]);
    }

    public function update(Request $request, int $tenant): JsonResponse
    {
        Deposits::save($this->user(), $this->currentHousehold()->id, $tenant, $request->validate(Deposits::rules()));

        return $this->index();
    }

    public function landlord(int $estate): JsonResponse
    {
        return $this->ok($this->landlordOf($this->find($estate)));
    }

    public function saveLandlord(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $request->merge(['landlord_iban' => Landlord::iban((string) $request->input('landlord_iban')) ?: null]);
        $data = $request->validate(Landlord::rules() + ['everywhere' => ['sometimes', 'boolean']]);
        Landlord::save($property, array_diff_key($data, ['everywhere' => true]), $this->user(), (bool) ($data['everywhere'] ?? false));

        return $this->ok($this->landlordOf($property));
    }

    /**
     * @return array<string, mixed>
     */
    private function landlordOf(RealEstate $property): array
    {
        return ['landlord_name' => $property->landlord_name ?? $this->user()->name, 'landlord_address' => $property->landlord_address, 'landlord_iban' => $property->landlord_iban, 'others' => Landlord::others($property, $this->user())->count()];
    }

    private function find(int $id): RealEstate
    {
        return RealEstate::query()->visibleTo($this->user(), $this->currentHousehold()->id)->find($id) ?? abort(404);
    }

    private function currentHousehold(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
