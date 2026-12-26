<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RealEstate\EstateMentor;
use App\Support\RealEstate\StressTest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The next steps with one's properties and the stress test for the mobile app.
 */
class RealEstateMentorController extends ApiController
{
    public function show(): JsonResponse
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return $this->ok(['mentor' => EstateMentor::for($this->user(), $household->id)]);
    }

    public function update(Request $request): JsonResponse
    {
        StressTest::save($this->user(), $request->validate(StressTest::rules()));

        return $this->show();
    }
}
