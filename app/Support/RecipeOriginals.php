<?php

namespace App\Support;

use App\Models\Recipe;
use App\Models\RecipeDraft;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The photos or the PDF an import was read from. They stay with the recipe, in the size the AI got
 * them, so that anybody of the household can look up what was not read correctly.
 */
class RecipeOriginals
{
    /**
     * @param  array<array-key, UploadedFile>  $files
     * @return list<string> paths on Recipe::IMAGE_DISK
     */
    public static function keep(array $files, int $householdId): array
    {
        $paths = [];

        foreach ($files as $file) {
            $pdf = $file->getMimeType() === 'application/pdf';
            $path = self::newPath($householdId, $pdf ? 'pdf' : 'jpg');
            // A missing original is no reason to lose the recipe that was read from it.
            $stored = rescue(fn (): bool => Storage::disk(Recipe::IMAGE_DISK)->put($path, $pdf ? (string) file_get_contents($file->getRealPath()) : RecipeImages::forAi($file)['data']), false);

            if ($stored) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<string>|null
     */
    public static function copy(?array $paths, int $householdId): ?array
    {
        $disk = Storage::disk(Recipe::IMAGE_DISK);
        $copies = [];

        foreach ($paths ?? [] as $path) {
            $copy = self::newPath($householdId, pathinfo($path, PATHINFO_EXTENSION));

            if ($disk->exists($path) && $disk->copy($path, $copy)) {
                $copies[] = $copy;
            }
        }

        return $copies ?: null;
    }

    /**
     * What the pages and the app show.
     *
     * @return list<array{index: int, pdf: bool, url: string}>
     */
    public static function of(Recipe|RecipeDraft $record): array
    {
        $route = $record instanceof Recipe ? 'recipes.original' : 'recipes.draft-original';

        return array_map(fn (string $path, int $index): array => [
            'index' => $index,
            'pdf' => str_ends_with($path, '.pdf'),
            'url' => route($route, [$record->getKey(), $index, 'v' => substr(md5($path), 0, 8)]),
        ], $list = $record->original_images ?? [], array_keys($list));
    }

    private static function newPath(int $householdId, string $extension): string
    {
        return sprintf('recipes/%d/originals/%s.%s', $householdId, Str::uuid(), $extension === 'pdf' ? 'pdf' : 'jpg');
    }
}
