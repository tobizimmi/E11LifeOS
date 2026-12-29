<?php

namespace App\Support\Editing;

use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Who is writing on a page right now, so that two people know of each other.
 */
class EditingNow
{
    private const SECONDS = 40;

    /**
     * Notes the member and returns the names of the others.
     *
     * @return list<string>
     */
    public static function with(Item $page, User $user): array
    {
        $key = 'editing-now:'.$page->id;
        $writers = array_filter((array) Cache::get($key, []), fn (mixed $writer): bool => is_array($writer) && $writer['at'] > now()->timestamp - self::SECONDS);
        $writers[$user->id] = ['name' => $user->name, 'at' => now()->timestamp];
        Cache::put($key, $writers, self::SECONDS);

        return array_values(array_map(fn (array $writer): string => (string) $writer['name'], array_diff_key($writers, [$user->id => true])));
    }

    public static function leave(Item $page, User $user): void
    {
        $key = 'editing-now:'.$page->id;
        Cache::put($key, array_diff_key((array) Cache::get($key, []), [$user->id => true]), self::SECONDS);
    }
}
