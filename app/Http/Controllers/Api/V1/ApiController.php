<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\UndoDelete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Mobile API: every answer is {success: true, data: ...}, the format the Expo app expects.
 */
abstract class ApiController extends Controller
{
    protected function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    /**
     * Deletes the record and answers with the token that takes it back for ten minutes
     * ({@see UndoController}); null when its files make that impossible.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function deleted(Model $record, array $extra = []): JsonResponse
    {
        return $this->ok(['undo' => UndoDelete::delete($this->user(), $record)] + $extra);
    }

    /**
     * The days a public link may stay valid; null for no end.
     */
    protected function linkExpiry(mixed $days): ?Carbon
    {
        return $days === null ? null : now()->addDays((int) $days);
    }

    /**
     * A point in time as the app reads it.
     */
    protected function moment(mixed $value): ?string
    {
        return $value !== null ? Carbon::parse((string) $value)->toIso8601String() : null;
    }

    protected function user(): User
    {
        return auth()->user();
    }
}
