<?php

namespace App\Models;

use App\Support\RecipeImages;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A recipe that was imported or begun but not saved yet: what stands in the form, kept until it is
 * saved or discarded. Only its member sees it.
 *
 * @property list<string>|null $original_images the photos or the PDF it was read from (RecipeOriginals)
 * @property array<string, mixed> $data the fields of the form (recipes/form) under their names
 */
#[Fillable(['household_id', 'user_id', 'title', 'data', 'image_path', 'original_images'])]
class RecipeDraft extends Model
{
    protected static function booted(): void
    {
        static::deleted(fn (RecipeDraft $draft) => array_map(RecipeImages::delete(...), [$draft->image_path, ...($draft->original_images ?? [])]));
    }

    protected function casts(): array
    {
        return ['data' => 'array', 'original_images' => 'array'];
    }

    /**
     * Keeps what the import read (see RecipeImporter for its shape).
     *
     * @param  array<string, mixed>  $draft
     * @param  list<string>  $originals
     */
    public static function fromImport(array $draft, int $householdId, int $userId, array $originals = []): self
    {
        // Only photos the import stored for this household.
        $image = (string) ($draft['imagePath'] ?? '');

        return self::create([
            'household_id' => $householdId,
            'user_id' => $userId,
            'title' => mb_substr((string) ($draft['title'] ?? ''), 0, 500),
            'image_path' => str_starts_with($image, 'recipes/'.$householdId.'/') ? $image : null,
            'original_images' => $originals ?: null,
            'data' => [
                'title' => (string) ($draft['title'] ?? ''),
                'description' => (string) ($draft['description'] ?? ''),
                'servings' => $draft['servings'] ?? null,
                'prepTime' => $draft['prepTime'] ?? null,
                'cookTime' => $draft['cookTime'] ?? null,
                'sourceUrl' => (string) ($draft['sourceUrl'] ?? ''),
                'sourceType' => $draft['sourceType'] ?? null,
                'importNotice' => $draft['notice'] ?? null,
                'ingredients' => array_values($draft['ingredients'] ?? []),
                'steps' => array_values($draft['steps'] ?? []),
                'nutrition' => array_map(fn (mixed $value): int => (int) round((float) $value), $draft['nutrition'] ?? []),
            ],
        ]);
    }
}
