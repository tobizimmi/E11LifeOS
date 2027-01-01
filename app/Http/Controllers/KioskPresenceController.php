<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Kiosk\Presence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Asked by the family screen every few seconds: is somebody there, or may it go dark?
 */
class KioskPresenceController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $household = $user->currentHousehold() ?? abort(404);

        return response()->json(['there' => Presence::isSomebodyThere($user, $household)])->header('Cache-Control', 'no-store');
    }
}
