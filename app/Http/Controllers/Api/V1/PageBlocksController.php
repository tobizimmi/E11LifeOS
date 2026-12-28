<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Item;
use App\Support\Pages\ProtectedBlocks;
use App\Support\Security\Vault;
use Illuminate\Http\JsonResponse;

/**
 * Money, portfolio and health inside a private page for the app. The names of the routes belong to the
 * protected areas, so RequireVault asks before anything arrives here.
 */
class PageBlocksController extends ApiController
{
    public function finance(int $page, string $kind): JsonResponse
    {
        return $this->block($page, $kind, Vault::FINANCE);
    }

    public function health(int $page): JsonResponse
    {
        return $this->block($page, 'health', Vault::HEALTH);
    }

    private function block(int $page, string $kind, string $area): JsonResponse
    {
        abort_unless((ProtectedBlocks::KINDS[$kind] ?? null) === $area, 404);
        $user = $this->user();
        $household = $user->currentHousehold() ?? abort(404);
        $model = Item::query()->forHousehold($household->id)->visibleTo($user)->ofType(Item::TYPE_NOTE)->findOrFail($page);
        abort_unless(ProtectedBlocks::fits($model, $user), 403, __('This is shown only in private pages without a public link.'));

        return $this->ok(ProtectedBlocks::data($user, $household->id, $kind) ?? abort(404));
    }
}
