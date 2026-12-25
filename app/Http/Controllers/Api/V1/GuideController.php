<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Guide;
use Illuminate\Http\JsonResponse;

/**
 * The guide for the app: one card per area the member may use, and the short version.
 */
class GuideController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        return $this->ok(['cards' => array_values(Guide::cards($this->user())), 'short' => Guide::short()]);
    }
}
