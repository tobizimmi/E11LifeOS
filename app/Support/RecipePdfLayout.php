<?php

namespace App\Support;

use App\Models\Recipe;

/**
 * Decides whether the ingredients of a recipe PDF fit beside the steps on the first page. A box
 * beside the text cannot continue on the next page, so a long list goes above the steps instead.
 */
class RecipePdfLayout
{
    /** Sizes tried in turn until a recipe that runs just over the page fits on one. */
    public const FITS = [1.0, 0.93, 0.86];

    /**
     * The PDF at full size, or a little tighter when that saves the second page.
     *
     * @param  callable(float): string  $render  makes the PDF at the given size
     */
    public static function onOnePage(callable $render): string
    {
        $full = null;

        foreach (self::FITS as $fit) {
            $pdf = $render($fit);
            $pages = self::pages($pdf);

            if ($pages <= 1) {
                return $pdf;
            }

            $full ??= $pdf;

            // Three pages and more never shrink to a single one.
            if ($pages > 2) {
                break;
            }
        }

        return $full;
    }

    public static function pages(string $pdf): int
    {
        return (int) preg_match_all('#/Type /Page\b(?!s)#', $pdf);
    }

    /**
     * Styles with every point size multiplied; the page margins (mm) stay.
     */
    public static function scale(string $css, float $fit): string
    {
        return $fit === 1.0 ? $css : (string) preg_replace_callback('/(\d+(?:\.\d+)?)pt/', fn (array $match): string => round((float) $match[1] * $fit, 2).'pt', $css);
    }

    /**
     * Estimated in points; rather too careful than a box running off the page.
     *
     * @param  list<array{amount: string, unit: string, name: string, isSection: bool}>  $ingredients
     * @param  array<string, mixed>  $layout
     */
    public static function ingredientsFitBesideSteps(Recipe $recipe, array $ingredients, array $layout, bool $hasImage): bool
    {
        $small = $layout['paper'] === 'A5';
        // Printable height and width of the page, line height and characters per line of each text.
        [$height, $width, $line] = $small ? [515, 352, 14.5] : [740, 504, 16];
        $photoBeside = $hasImage && $layout['photo'] === 'small';
        $fit = (float) ($layout['fit'] ?? 1);
        $height /= $fit;
        $width /= $fit;
        $textWidth = $width - ($photoBeside ? ($small ? 102 : 142) : 0);

        $used = $small ? 60 : 85;
        $used += $layout['nutrition'] && $recipe->nutritionValues() !== [] ? 48 : 0;
        $used += $hasImage && $layout['photo'] === 'large' ? $width * 0.375 * $fit ** 2 + 16 : 0;
        $titleLines = (int) ceil(mb_strlen($recipe->title) * ($small ? 10 : 13.5) / $textWidth);
        $descriptionLines = $layout['description'] && $recipe->description ? (int) ceil(mb_strlen($recipe->description) * ($small ? 4.8 : 5.5) / $textWidth) : 0;
        $head = $titleLines * ($small ? 21 : 29) + $descriptionLines * $line + 20;
        $used += $photoBeside ? max($head, $small ? 60 : 80) : $head;

        return $used + self::listHeight($ingredients, $small) <= $height;
    }

    /**
     * Estimated height of the ingredients box in points.
     *
     * @param  list<array{amount: string, unit: string, name: string, isSection: bool}>  $ingredients
     */
    public static function listHeight(array $ingredients, bool $small): float
    {
        $height = 50.0;

        foreach ($ingredients as $ingredient) {
            $height += (int) ceil(max(1, mb_strlen($ingredient['name'])) / ($small ? 15 : 19)) * ($small ? 14.5 : 16) + 8;
        }

        return $height;
    }
}
