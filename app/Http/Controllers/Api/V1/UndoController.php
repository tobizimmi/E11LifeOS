<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\UndoDelete;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API: takes back a deletion. The delete endpoints answer with the token ("undo"), valid
 * for ten minutes and only for the member who deleted.
 */
class UndoController extends ApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'size:40']])['token'];
        abort_unless(UndoDelete::restore($this->user(), $token), 410, __('This can no longer be undone.'));

        return $this->ok();
    }
}
