<?php

namespace App\Support;

use App\Models\User;
use App\Support\Modules\ModuleCatalog;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The built-in guide: one short card per area (resources/guide), opened by the "?" of a page, as the
 * guide page with search, as PDF and through the global search.
 *
 * @phpstan-type Step array{text: string, url: ?string, label: ?string}
 * @phpstan-type Card array{key: string, group: string, label: string, icon: string, url: string, why: string, example: string, steps: list<Step>, tips: list<string>, with: array<string, string>, faq: array<string, string>, words: string}
 */
class Guide
{
    /** Days in which new members see the hint on areas they have not opened before. */
    private const NEW_DAYS = 60;

    /** Words that say nothing about the topic of a question. */
    private const FILLER = ['wie', 'was', 'wo', 'wer', 'wann', 'warum', 'kann', 'ich', 'man', 'eine', 'einen', 'ein', 'einer', 'der', 'die', 'das', 'den', 'dem', 'des', 'mit', 'und', 'oder', 'ist', 'sind', 'mein', 'meine', 'meinen', 'meiner', 'für', 'von', 'auf', 'aus', 'bei', 'zu', 'zum', 'zur', 'im', 'in', 'es', 'mir', 'mich', 'geht', 'mache', 'nicht'];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function source(): array
    {
        static $cards = null;

        return $cards ??= require resource_path('guide/de.php');
    }

    /**
     * The cards of the areas the member may use, in menu order.
     *
     * @return array<string, Card>
     */
    public static function cards(User $user): array
    {
        $areas = self::areas($user);
        $cards = [];

        foreach ($areas as $key => $area) {
            $card = self::source()[$key] ?? null;

            if ($card === null) {
                continue;
            }

            $cards[$key] = [
                'key' => $key, 'group' => $area['group'], 'label' => $area['label'], 'icon' => $area['icon'], 'url' => route($area['route']),
                'why' => $card['why'], 'example' => $card['example'],
                'steps' => array_map(fn (array $step): array => [
                    'text' => $step[0],
                    'url' => isset($step[1]) && self::reachable($areas, $step[1]) ? route($step[1], $step[3] ?? []) : null,
                    'label' => $step[2] ?? null,
                ], $card['steps']),
                'tips' => $card['tips'],
                'with' => array_map(fn (array $other): string => $other['label'], array_intersect_key($areas, array_flip($card['with']))),
                'faq' => $card['faq'],
                'words' => $card['words'],
            ];
        }

        return $cards;
    }

    /**
     * The area whose page is open, if it has a card.
     */
    public static function keyFor(User $user, ?string $routeName): ?string
    {
        if (! $routeName) {
            return null;
        }

        foreach (self::areas($user) as $key => $area) {
            if (isset(self::source()[$key]) && Str::is($area['active'], $routeName)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Answers to a question or a few words, best first.
     *
     * @return list<array{key: string, label: string, title: string, text: string, url: string}>
     */
    public static function search(User $user, string $term, int $limit = 5): array
    {
        $words = self::stems($term);

        if ($words === []) {
            return [];
        }

        $hits = [];

        foreach (self::cards($user) as $key => $card) {
            $url = route('guide.index', ['area' => $key]);
            $name = mb_strtolower($card['label'].' '.$card['words']);
            $best = self::score($words, $name) * 3 + self::score($words, mb_strtolower($card['why'].' '.$card['example'].' '.implode(' ', $card['tips']).' '.implode(' ', array_column($card['steps'], 'text'))));
            $hit = ['key' => $key, 'label' => $card['label'], 'title' => $card['label'], 'text' => $card['why'], 'url' => $url];

            foreach ($card['faq'] as $question => $answer) {
                $score = self::score($words, mb_strtolower($question)) * 4 + self::score($words, mb_strtolower($answer.' '.$name));

                if ($score > $best && self::score($words, mb_strtolower($question)) > 0) {
                    [$best, $hit] = [$score, ['key' => $key, 'label' => $card['label'], 'title' => $question, 'text' => $answer, 'url' => $url]];
                }
            }

            // Every word has to occur somewhere on the card.
            if (self::score($words, $name.' '.mb_strtolower(json_encode([$card['why'], $card['example'], $card['steps'], $card['tips'], $card['faq']], JSON_UNESCAPED_UNICODE) ?: '')) === count($words)) {
                $hits[] = ['score' => $best] + $hit;
            }
        }

        usort($hits, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(fn (array $hit): array => array_diff_key($hit, ['score' => true]), array_slice($hits, 0, $limit));
    }

    /**
     * New members get a hint (purpose, example, first step) on each area until they close it.
     */
    public static function hintsFor(User $user, string $key): bool
    {
        $preferences = $user->nav_preferences ?? [];

        return $key !== 'dashboard'
            && ($user->created_at?->isAfter(now()->subDays(self::NEW_DAYS)) || isset($preferences['start']))
            && ! in_array($key, $preferences['guide_seen'] ?? [], true) && ! ($preferences['guide_off'] ?? false);
    }

    public static function markSeen(User $user, string $key): void
    {
        $preferences = $user->nav_preferences ?? [];
        $seen = array_values(array_unique([...($preferences['guide_seen'] ?? []), $key]));

        if (isset(self::source()[$key]) && $seen !== ($preferences['guide_seen'] ?? [])) {
            $user->forceFill(['nav_preferences' => ['guide_seen' => $seen] + $preferences])->save();
        }
    }

    public static function hideHints(User $user): void
    {
        $user->forceFill(['nav_preferences' => ['guide_off' => true] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * @return list<array{title: string, text: string, points: list<string>}>
     */
    public static function short(): array
    {
        return require resource_path('guide/de-short.php');
    }

    /**
     * The areas of the menu and those beside it (pages, collections).
     *
     * @return array<string, array{group: string, label: string, icon: string, route: string, active: list<string>}>
     */
    private static function areas(User $user): array
    {
        $areas = Navigation::modules($user);

        foreach (self::source() as $key => $card) {
            if (isset($card['extra'])) {
                [$group, $label, $icon, $route, $active] = $card['extra'];
                $areas[$key] = ['group' => $group, 'label' => $label, 'icon' => $icon, 'route' => $route, 'active' => $active];
            }
        }

        return $areas;
    }

    /**
     * @param  array<string, array<string, mixed>>  $areas
     */
    private static function reachable(array $areas, string $route): bool
    {
        $module = Route::has($route) ? ModuleCatalog::forUrl(route($route)) : null;

        return Route::has($route) && ($module === null || isset($areas[$module]));
    }

    /**
     * @param  list<string>  $words
     */
    private static function score(array $words, string $text): int
    {
        return count(array_filter($words, fn (string $word): bool => str_contains($text, $word)));
    }

    /**
     * The meaningful words without their endings ("teile" finds "teilen", "Listen" finds "Liste").
     *
     * @return list<string>
     */
    private static function stems(string $term): array
    {
        $words = preg_split('/[^\p{L}\p{N}-]+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(
            fn (string $word): string => mb_strlen($word) > 4 ? (string) preg_replace('/(?:en|er|es|e|n|s|t)$/u', '', $word) : $word,
            array_filter($words, fn (string $word): bool => mb_strlen($word) > 1 && ! in_array($word, self::FILLER, true)),
        )));
    }
}
