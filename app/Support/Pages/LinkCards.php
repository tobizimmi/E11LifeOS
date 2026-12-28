<?php

namespace App\Support\Pages;

use App\Models\Attachment;
use App\Models\User;
use App\Support\BookmarkImages;
use App\Support\LinkPreview;
use App\Support\Security\UrlGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A web address as a card in a page: ":::embed {type="link" url="…" title="…" text="…" image="…"} :::".
 * The page is read once, when the card is put in; its picture is kept here, so that whoever opens the
 * page later does not tell the other site.
 */
class LinkCards
{
    private const PER_MINUTE = 20;

    /**
     * The card as Markdown; without title and picture when the page could not be read.
     */
    public static function markdown(string $url, User $user, int $householdId): ?string
    {
        $url = trim($url);

        if (mb_strlen($url) > 2000 || ! UrlGuard::hasValidShape($url)) {
            return null;
        }

        $meta = null;

        if (RateLimiter::attempt('link-card:'.$user->id, self::PER_MINUTE, fn (): bool => true)) {
            try {
                $meta = LinkPreview::fetch($url);
            } catch (RuntimeException) {
                // The card then only names the site.
            }
        }

        $attributes = array_filter([
            'url' => str_replace(['"', '{', '}', ' ', '<', '>'], ['%22', '%7B', '%7D', '%20', '%3C', '%3E'], $url),
            'title' => self::plain((string) ($meta['title'] ?? ''), 140),
            'text' => self::plain((string) ($meta['description'] ?? ''), 220),
            'image' => ($meta['images'] ?? []) === [] ? '' : (string) self::picture($meta['images'][0], $user, $householdId),
        ], fn (string $value): bool => $value !== '');

        return ':::embed {type="link" '.implode(' ', array_map(fn (string $key, string $value): string => $key.'="'.$value.'"', array_keys($attributes), $attributes)).'} :::';
    }

    /**
     * One line without what would end the block or its value.
     */
    private static function plain(string $text, int $length): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', strtr($text, ['"' => '”', '{' => '(', '}' => ')', '[[' => '[', ']]' => ']', '==' => '=']))), $length, '…');
    }

    private static function picture(string $url, User $user, int $householdId): ?string
    {
        $jpeg = BookmarkImages::jpeg($url);
        $file = $jpeg === null ? false : tempnam(sys_get_temp_dir(), 'card');

        if ($file === false) {
            return null;
        }

        try {
            file_put_contents($file, $jpeg);

            return Attachment::storeUpload(new UploadedFile($file, 'vorschau.jpg', 'image/jpeg', null, true), $householdId, null, $user->id)->url();
        } finally {
            @unlink($file);
        }
    }
}
