<?php

namespace App\Support;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;

/**
 * One look for all symbols: emojis written in the templates (and in the catalogues they show, such
 * as categories) appear as one-colour line icons (resources/icons/symbols.php).
 *
 * The exchange happens while Blade compiles a template, so templates keep the short emoji and every
 * new page follows by itself. Emojis people chose themselves (lists, habits, pages …) stay as they
 * are: only the emojis of the template and echoes of a catalogue icon ("$x['icon']", "->icon()")
 * are exchanged. PDFs and e-mails keep their emojis.
 */
class Symbols
{
    /** Emoji with its variation, skin tone and joined parts. */
    private const EMOJI = '[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{23E9}-\x{23FF}\x{231A}\x{231B}\x{2139}\x{21A9}\x{21AA}\x{2328}\x{25B6}\x{25C0}\x{27A1}]\x{FE0F}?[\x{1F3FB}-\x{1F3FF}]?(?:\x{200D}.\x{FE0F}?)*+';

    /** Echoes that show the icon of a catalogue. */
    private const CATALOGUE = '/\[[\'"]icon[\'"]\]|->icon\(\)|::icon\(|[iI]cons?\[|^\s*\$(?:icon|\w+Icon)\s*$/';

    /** Pages and collections without an own icon show one of these. */
    private const DEFAULTS = ['📄', '🗂️', '🗂'];

    /** @var array{emojis: array<string, string>, dots: array<string, string>, icons: array<string, string>}|null */
    private static ?array $symbols = null;

    /**
     * The text, escaped, with line icons for its emojis. An HtmlString (a chosen emoji) stays as it is.
     */
    public static function html(mixed $text): string
    {
        return $text instanceof Htmlable ? $text->toHtml() : self::exchange(e($text));
    }

    /**
     * Like html(), but only for emojis that came from the template (marked by compile()).
     */
    public static function marked(mixed $text): string
    {
        return (string) preg_replace_callback('/\x{E000}([^\x{E001}]+)\x{E001}/u', fn (array $match) => self::svg($match[1]) ?? $match[1], e($text));
    }

    /**
     * The icon of a page or collection: a line icon for the default, the chosen emoji otherwise.
     */
    public static function chosen(mixed $icon): string
    {
        return in_array($icon, self::DEFAULTS, true) ? self::html($icon) : e($icon);
    }

    /**
     * A title the app put together ("🔑 Rent due"): a line icon for the emoji in front, emojis further on stay.
     */
    public static function leading(mixed $title): string
    {
        return (string) preg_replace_callback('/^'.self::EMOJI.'/u', fn (array $match) => self::svg($match[0]) ?? $match[0], e($title));
    }

    public static function svg(string $emoji): ?string
    {
        $symbols = self::symbols();
        $emoji = str_replace("\u{FE0F}", '', $emoji);

        if (isset($symbols['dots'][$emoji])) {
            return '<svg class="e11-symbol '.$symbols['dots'][$emoji].'" width="1em" height="1em" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="12" r="6"/></svg>';
        }

        return isset($symbols['emojis'][$emoji])
            ? '<svg class="e11-symbol" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$symbols['icons'][$symbols['emojis'][$emoji]].'</svg>'
            : null;
    }

    /**
     * Exchanges the emojis of a template before Blade compiles it. Comments, PHP, scripts, tags with
     * their attributes and directives are left alone.
     */
    public static function compile(string $template): string
    {
        if (self::keepsEmojis((string) Blade::getPath())) {
            return $template;
        }

        $arguments = '(?<args>\((?:[^()\'"]++|\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"|(?&args))*+\))';
        $pattern = '~(?<skip>\{\{--.*?--\}\}|<\?(?:php|=).*?(?:\?>|\z)|@php\b(?!\s*\().*?@endphp|@verbatim\b.*?@endverbatim|<(?<raw>script|style|textarea|title)\b.*?</\k<raw>>|@\{\{.*?\}\}|\{!!.*?!!\}|@\w+\s*+'.$arguments.')'
            .'|(?<option><option\b.*?</option>)'
            .'|\{\{(?<echo>.*?)\}\}'
            .'|(?<tag></?[a-zA-Z](?:\{\{.*?\}\}|@\w+\s*+(?&args)|"[^"]*+"|\'[^\']*+\'|[^\'">])*+>)'
            .'|(?<emoji>'.self::EMOJI.')~su';

        // Lists written in the template: @foreach (['want' => '🔖 '.__('…')] as $key => $label) … {{ $label }}
        $loops = [];
        $result = preg_replace_callback($pattern, function (array $match) use (&$loops): string {
            if (str_starts_with($match[0], '@foreach') && preg_match('/'.self::EMOJI.'.*\sas\s+(.+)\)$/su', $match[0], $names)) {
                preg_match_all('/\$\w+/', $names[1], $variables);
                $loops = [...$loops, ...$variables[0]];
            }

            return match (true) {
                ($match['option'] ?? null) !== null => self::option($match['option']),
                ($match['echo'] ?? null) !== null => in_array(trim($match['echo']), $loops, true) ? '{!! \\'.self::class.'::html('.trim($match['echo']).') !!}' : self::echo($match['echo'], $match[0]),
                ($match['emoji'] ?? null) !== null => self::svg($match['emoji']) ?? $match['emoji'],
                default => $match[0],
            };
        }, $template, flags: PREG_UNMATCHED_AS_NULL);

        return $result ?? $template;
    }

    private static function echo(string $expression, string $original): string
    {
        if (str_contains($expression, 'displayIcon()')) {
            return '{!! \\'.self::class.'::chosen('.trim($expression).') !!}';
        }

        if (preg_match(self::CATALOGUE, $expression) || preg_match('/(?:__|trans_choice)\(\s*[\'"][^\'"]*'.self::EMOJI.'/u', $expression)) {
            return '{!! \\'.self::class.'::html('.trim($expression).') !!}';
        }

        $marked = preg_replace_callback('/'.self::EMOJI.'/u', fn (array $match) => self::svg($match[0]) === null ? $match[0] : "\u{E000}{$match[0]}\u{E001}", $expression);

        return $marked === null || $marked === $expression ? $original : '{!! \\'.self::class.'::marked('.trim($marked).') !!}';
    }

    /**
     * The list of a select shows text only: without the emoji rather than with one in colour.
     */
    private static function option(string $option): string
    {
        $option = (string) preg_replace('/\{\{\s*\$\w+(?:\[[^\]]+\])*\[\'icon\'\](?:\s*\?\?\s*\'[^\']*\')?\s*\}\}\s*/u', '', $option);

        return (string) preg_replace_callback('/('.self::EMOJI.')\s?/u', fn (array $match) => self::svg($match[1]) === null ? $match[0] : '', $option);
    }

    private static function exchange(string $html): string
    {
        return (string) preg_replace_callback('/'.self::EMOJI.'/u', fn (array $match) => self::svg($match[0]) ?? $match[0], $html);
    }

    private static function keepsEmojis(string $path): bool
    {
        return preg_match('~/(?:pdf/|[^/]*pdf[^/]*\.blade\.php$|mail/business-document)~', str_replace('/livewire/pdf/', '/livewire/', $path)) === 1;
    }

    /**
     * @return array{emojis: array<string, string>, dots: array<string, string>, icons: array<string, string>}
     */
    private static function symbols(): array
    {
        return self::$symbols ??= require resource_path('icons/symbols.php');
    }
}
