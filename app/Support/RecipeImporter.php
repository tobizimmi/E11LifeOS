<?php

namespace App\Support;

use App\Support\Security\AddressNotAllowed;
use App\Support\Security\PublicPage;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns a web page, photos/screenshots, a PDF or pasted text into a recipe draft for the form.
 * Web pages are read from their schema.org data first; Claude is only asked when there is none.
 *
 * Draft shape: title, description, servings, prepTime, cookTime (int|null),
 * ingredients [{amount, unit, name, isSection}], steps [string], nutrition (per serving, only what the
 * source states: calories, protein, carbs, fat, fiber), imageUrl, sourceUrl, sourceType.
 */
class RecipeImporter
{
    /**
     * Enough page text for any recipe; navigation and comments beyond that are noise.
     */
    private const MAX_PAGE_TEXT = 50000;

    /** Pages and pictures beyond that are not read. */
    private const MAX_BYTES = 20_000_000;

    /**
     * Units recognised when splitting "200 g Mehl" into amount, unit and name.
     */
    private const UNITS = 'kg|g|mg|l|ml|cl|dl|EL|TL|Tl|El|Msp|Prise|Prisen|Pck|Päckchen|Packung|Dose|Dosen|Becher|Bund|Stück|Stk|Scheibe|Scheiben|Zehe|Zehen|Tasse|Tassen|Glas|Gläser|Handvoll|Tbsp|tbsp|Tsp|tsp|cup|cups|oz|lb';

    public function __construct(private RecipeAi $ai, private InstagramPostReader $instagram) {}

    /**
     * @return array<string, mixed>
     */
    public function fromUrl(string $url, ?string $caption = null): array
    {
        if (InstagramPostReader::isInstagram($url)) {
            return $this->fromInstagram($url, $caption);
        }

        $html = PublicPage::text($this->fetch($url));

        $schema = $this->jsonLdRecipe($html) ?? $this->microdataRecipe($html);
        $draft = $schema ? $this->draftFromSchema($schema) : $this->normalize($this->ai->extractFromText($this->pageText($html)));

        // Some sites show the values on the page but leave them out of their structured data.
        $draft['nutrition'] = $draft['nutrition'] ?: RecipeNutrition::fromText($this->pageText($html));
        $draft['imageUrl'] ??= $this->metaContent($html, 'og:image');
        $draft['imageUrl'] = $draft['imageUrl'] ? $this->absoluteUrl($draft['imageUrl'], $url) : null;

        return ['sourceUrl' => $url, 'sourceType' => 'WEB'] + $draft;
    }

    /**
     * Only the nutrition values a recipe page states, for recipes saved earlier without them.
     *
     * @return array<string, float>
     */
    public function nutritionFromUrl(string $url): array
    {
        $html = PublicPage::text($this->fetch($url));
        $schema = $this->jsonLdRecipe($html) ?? $this->microdataRecipe($html);

        return ($schema ? $this->draftFromSchema($schema)['nutrition'] : []) ?: RecipeNutrition::fromText($this->pageText($html));
    }

    /**
     * Instagram posts and reels: the caption holds the recipe, the AI turns it into the draft.
     *
     * @return array<string, mixed>
     */
    private function fromInstagram(string $url, ?string $caption = null): array
    {
        $address = $this->instagram->resolve($url);

        if ($address === null && blank($caption)) {
            throw new RecipeAiException(__('Instagram does not say which post is behind this link. Copy the link of the post itself (“…” › “Link”), or paste the post text into “Post text”.'));
        }

        // Links of the share button run out; the one of the post stays.
        $url = $address['url'] ?? $url;
        $post = $address !== null ? $this->instagram->read($address) : ['caption' => null, 'imageUrl' => null];
        // A pasted caption is complete; Instagram's own description is often shortened.
        $post['caption'] = filled($caption) ? $caption : $post['caption'];

        if (blank($post['caption']) && filled($post['imageUrl'])) {
            // As in RezepteApp2: the form opens with the photo, the rest is filled in by hand.
            return [
                'sourceUrl' => $url, 'sourceType' => 'INSTAGRAM', 'title' => __('Instagram recipe'), 'description' => '', 'servings' => null,
                'prepTime' => null, 'cookTime' => null, 'ingredients' => [], 'steps' => [], 'imageUrl' => $post['imageUrl'],
                'notice' => __('Instagram gave out only the photo. Paste the post text into “Post text” on the import page, or fill in ingredients and steps here.'),
            ];
        }

        if (blank($post['caption'])) {
            throw new RecipeAiException(__('Instagram does not give out the text of this post. Paste the post text into “Post text” or import a screenshot as photo.'));
        }

        try {
            $draft = $this->normalize($this->ai->extractFromText($post['caption']));
        } catch (RecipeNotFoundException $exception) {
            throw blank($caption)
                ? new RecipeNotFoundException(__('There is no recipe in the text Instagram gives out. It is often shortened, or the recipe is in the comments or the video. Copy the full text into “Post text” or import a screenshot as photo.'), previous: $exception)
                : $exception;
        }

        $draft['imageUrl'] = $post['imageUrl'];

        return ['sourceUrl' => $url, 'sourceType' => 'INSTAGRAM'] + $draft;
    }

    /**
     * @return array<string, mixed>
     */
    public function fromText(string $text): array
    {
        return ['sourceType' => 'TEXT'] + $this->normalize($this->ai->extractFromText($text));
    }

    /**
     * @param  array<int, UploadedFile>  $images
     * @return array<string, mixed>
     */
    public function fromImages(array $images): array
    {
        $prepared = array_map(fn (UploadedFile $image) => RecipeImages::forAi($image), $images);

        return ['sourceType' => 'IMAGE'] + $this->checked($this->ai->extractFromImages($prepared), count($prepared));
    }

    /**
     * @return array<string, mixed>
     */
    public function fromPdf(UploadedFile $pdf): array
    {
        return ['sourceType' => 'PDF'] + $this->checked($this->ai->extractFromPdf((string) file_get_contents($pdf->getRealPath())));
    }

    /**
     * The draft of a photo or PDF, with a hint when something could not be read for certain.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function checked(array $raw, int $pictures = 0): array
    {
        $draft = $this->normalize($raw);
        $unclear = collect(is_array($raw['unclear'] ?? null) ? $raw['unclear'] : [])
            ->filter(fn ($line) => is_string($line) && trim($line) !== '')
            ->map(fn (string $line) => Str::limit(trim($line), 120))
            ->take(8);
        $ingredients = collect($draft['ingredients'])->reject(fn (array $ingredient) => $ingredient['isSection']);

        if ($ingredients->isEmpty() || ($raw['hasIngredientList'] ?? true) === false) {
            $draft['notice'] = $pictures > 0
                ? trans_choice('There is no list of ingredients on the photo. Is a page missing? Then import again and choose all pages together.|There is no list of ingredients on the :count photos. Is a page missing? Then import again and choose all pages together.', $pictures)
                : __('No list of ingredients was found. Please check the ingredients.');
        } elseif ($unclear->isNotEmpty()) {
            $draft['notice'] = __('Not everything was clearly readable. Please check: :lines', ['lines' => $unclear->implode('; ')]);
        } elseif ($ingredients->count() > 2 && $ingredients->every(fn (array $ingredient) => $ingredient['amount'] === '')) {
            $draft['notice'] = __('No amounts were found for the ingredients. Please check them, or take the photo again from closer up.');
        }

        return $draft;
    }

    /**
     * Downloads the draft's photo into the household's recipe photos; null if that fails.
     */
    public function downloadImage(string $url, int $householdId): ?string
    {
        // Signed CDN links (Instagram, Facebook) break when &amp; stays encoded.
        $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5);

        try {
            $response = $this->fetch($url, preg_match('/instagram|cdninstagram|fbcdn/i', (string) parse_url($url, PHP_URL_HOST)) ? 'https://www.instagram.com/' : null);

            return str_starts_with((string) $response->header('Content-Type'), 'image/')
                ? RecipeImages::store($response->body(), $householdId)
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Cleans up whatever the source delivered into the draft shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalize(array $raw): array
    {
        $text = fn (string $key): string => is_scalar($raw[$key] ?? null) ? (string) $raw[$key] : '';
        $positive = fn ($value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null;

        return [
            'title' => Str::limit(trim(strip_tags(html_entity_decode($text('title')))), 500, '') ?: __('Imported recipe'),
            'description' => trim(strip_tags(html_entity_decode($text('description')))),
            'servings' => $positive($raw['servings'] ?? null),
            'prepTime' => $positive($raw['prepTime'] ?? null),
            'cookTime' => $positive($raw['cookTime'] ?? null),
            'ingredients' => collect($raw['ingredients'] ?? [])
                ->map(fn ($ingredient) => is_string($ingredient) ? self::parseIngredient($ingredient) : $ingredient)
                ->filter(fn ($ingredient) => is_array($ingredient) && is_scalar($ingredient['name'] ?? null) && trim((string) $ingredient['name']) !== '')
                ->map(self::withAmount(...))
                ->map(fn (array $ingredient) => [
                    'amount' => mb_substr(trim((string) ($ingredient['amount'] ?? '')), 0, 50),
                    'unit' => mb_substr(trim((string) ($ingredient['unit'] ?? '')), 0, 50),
                    'name' => mb_substr(trim(html_entity_decode((string) $ingredient['name'])), 0, 255),
                    'isSection' => (bool) ($ingredient['isSection'] ?? false),
                ])
                ->take(200)
                ->values()
                ->all(),
            'steps' => collect($raw['steps'] ?? [])
                ->filter(fn ($step) => is_scalar($step))
                ->map(fn ($step) => trim(strip_tags(html_entity_decode((string) $step))))
                ->filter()
                ->take(100)
                ->values()
                ->all(),
            'nutrition' => RecipeNutrition::clean($raw['nutrition'] ?? []),
            'imageUrl' => is_string($raw['imageUrl'] ?? null) ? $raw['imageUrl'] : null,
        ];
    }

    /**
     * "200 g Mehl" delivered as the name alone is split, so that the amount can be scaled.
     *
     * @param  array<array-key, mixed>  $ingredient
     * @return array<array-key, mixed>
     */
    private static function withAmount(array $ingredient): array
    {
        if (! empty($ingredient['isSection']) || trim(($ingredient['amount'] ?? '').($ingredient['unit'] ?? '')) !== '') {
            return $ingredient;
        }

        $split = self::parseIngredient((string) $ingredient['name']);

        return $split['name'] === '' ? $ingredient : $split + $ingredient;
    }

    /**
     * "200 g Mehl", "1/2 TL Salz", "3 Eier", "Salz" → amount, unit, name.
     *
     * @return array{amount: string, unit: string, name: string}
     */
    public static function parseIngredient(string $line): array
    {
        $line = trim(preg_replace('/\s+/u', ' ', html_entity_decode($line)));

        if (preg_match('/^((?:\d+\s*\/\s*\d+|\d+(?:[.,]\d+)?|[½⅓⅔¼¾⅛])(?:\s*[-–]\s*\d+(?:[.,]\d+)?)?(?:\s+\d+\s*\/\s*\d+)?)\s*(.*)$/u', $line, $amount)) {
            $rest = trim($amount[2]);

            if (preg_match('/^('.self::UNITS.')(?![\p{L}])\.?\s+(.+)$/iu', $rest, $unit)) {
                return ['amount' => trim($amount[1]), 'unit' => $unit[1], 'name' => trim($unit[2])];
            }

            return ['amount' => trim($amount[1]), 'unit' => '', 'name' => $rest];
        }

        return ['amount' => '', 'unit' => '', 'name' => $line];
    }

    /**
     * Only public http(s) addresses: the server must not be used to reach the local network.
     */
    private function fetch(string $url, ?string $referer = null): Response
    {
        try {
            return PublicPage::get($url, array_filter([
                'User-Agent' => 'Mozilla/5.0 (compatible; E11LifeOS recipe import)',
                'Accept-Language' => 'de,en;q=0.5',
                'Referer' => $referer,
            ]), self::MAX_BYTES)['response'];
        } catch (AddressNotAllowed $exception) {
            throw new RecipeAiException(__('This address cannot be imported.'), previous: $exception);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonLdRecipe(string $html): ?array
    {
        preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si', $html, $matches);

        foreach ($matches[1] as $json) {
            $recipe = $this->findRecipeNode(self::looseJson($json));

            if ($recipe) {
                return $recipe;
            }
        }

        return null;
    }

    /**
     * Many pages put line breaks inside the texts of their data or wrap it in a comment.
     */
    private static function looseJson(string $json): mixed
    {
        $json = trim((string) preg_replace('#^\s*(?:<!--|/\*\s*<!\[CDATA\[\s*\*/|//\s*<!\[CDATA\[|<!\[CDATA\[)|(?:-->|/\*\s*\]\]>\s*\*/|//\s*\]\]>|\]\]>)\s*$#', '', $json));

        return json_decode($json, true) ?? json_decode((string) preg_replace('/[\x00-\x1F]+/', ' ', $json), true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRecipeNode(mixed $node): ?array
    {
        if (! is_array($node)) {
            return null;
        }

        if (array_intersect(['Recipe', 'http://schema.org/Recipe', 'https://schema.org/Recipe'], array_filter((array) ($node['@type'] ?? []), is_string(...))) !== []) {
            return $node;
        }

        foreach (array_merge((array) ($node['@graph'] ?? []), isset($node['mainEntity']) ? [$node['mainEntity']] : [], array_is_list($node) ? $node : []) as $child) {
            if ($found = $this->findRecipeNode($child)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function microdataRecipe(string $html): ?array
    {
        $dom = new DOMDocument;

        if (trim($html) === '' || ! @$dom->loadHTML('<?xml encoding="UTF-8">'.$html)) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $root = $xpath->query('//*[contains(@itemtype, "schema.org/Recipe")]')->item(0);

        if (! $root) {
            return null;
        }

        $recipe = [];

        foreach ($xpath->query('.//*[@itemprop]', $root) as $property) {
            $name = $property->getAttribute('itemprop');
            $value = trim($property->getAttribute('content') ?: $property->getAttribute('src') ?: $property->textContent);

            if (in_array($name, ['recipeIngredient', 'ingredients', 'recipeInstructions'], true)) {
                $recipe[$name][] = $value;
            } else {
                $recipe[$name] ??= $value;
            }
        }

        return $recipe;
    }

    /**
     * @param  array<string, mixed>  $schema  schema.org Recipe (JSON-LD or microdata)
     * @return array<string, mixed>
     */
    public function draftFromSchema(array $schema): array
    {
        $steps = [];
        $collectSteps = function (mixed $instruction) use (&$collectSteps, &$steps) {
            if (is_string($instruction)) {
                array_push($steps, ...preg_split('/\R+/u', $instruction));
            } elseif (is_array($instruction) && isset($instruction['itemListElement'])) {
                array_map($collectSteps, (array) $instruction['itemListElement']);
            } elseif (is_array($instruction) && array_is_list($instruction)) {
                array_map($collectSteps, $instruction);
            } elseif (is_array($instruction)) {
                $steps[] = $instruction['text'] ?? $instruction['name'] ?? '';
            }
        };
        $collectSteps($schema['recipeInstructions'] ?? []);

        $image = $schema['image'] ?? null;
        $image = is_array($image) ? ($image['url'] ?? $image['contentUrl'] ?? $image[0] ?? null) : $image;
        $image = is_array($image) ? ($image['url'] ?? null) : $image;

        return $this->normalize([
            'title' => $schema['name'] ?? '',
            'description' => $schema['description'] ?? '',
            'servings' => $this->servings($schema['recipeYield'] ?? null),
            'prepTime' => $this->minutes($schema['prepTime'] ?? null),
            'cookTime' => $this->minutes($schema['cookTime'] ?? null) ?? $this->minutes($schema['totalTime'] ?? null),
            'ingredients' => array_values(array_filter((array) ($schema['recipeIngredient'] ?? $schema['ingredients'] ?? []), 'is_string')),
            'steps' => $steps,
            // Microdata puts the values next to the others instead of below "nutrition".
            'nutrition' => RecipeNutrition::fromSchema(is_array($schema['nutrition'] ?? null) ? $schema['nutrition'] : $schema),
            'imageUrl' => is_string($image) ? $image : null,
        ]);
    }

    /**
     * ISO 8601 durations ("PT1H30M") or plain minutes.
     */
    private function minutes(mixed $duration): ?int
    {
        if (is_string($duration) && preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?)?/i', trim($duration), $match) && $match[0] !== 'P') {
            $minutes = (int) ($match[1] ?? 0) * 1440 + (int) ($match[2] ?? 0) * 60 + (int) ($match[3] ?? 0);

            return $minutes > 0 ? $minutes : null;
        }

        return is_numeric($duration) && (int) $duration > 0 ? (int) $duration : null;
    }

    private function servings(mixed $yield): ?int
    {
        $yield = is_array($yield) ? ($yield[0] ?? null) : $yield;

        return is_scalar($yield) && preg_match('/\d+/', (string) $yield, $match) ? (int) $match[0] : null;
    }

    private function pageText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg|nav|footer|header)\b[^>]*>.*?</\1>#si', ' ', $html);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html))));

        return mb_substr($text, 0, self::MAX_PAGE_TEXT);
    }

    private function metaContent(string $html, string $property): ?string
    {
        $quoted = preg_quote($property, '#');

        foreach ([
            '#<meta[^>]*(?:name|property)=["\']'.$quoted.'["\'][^>]*content=["\']([^"\']+)["\']#i',
            '#<meta[^>]*content=["\']([^"\']+)["\'][^>]*(?:name|property)=["\']'.$quoted.'["\']#i',
        ] as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
            }
        }

        return null;
    }

    private function absoluteUrl(string $url, string $base): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');

        return str_starts_with($url, '//') ? ($parts['scheme'] ?? 'https').':'.$url : $origin.'/'.ltrim($url, '/');
    }
}
