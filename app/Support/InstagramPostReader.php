<?php

namespace App\Support;

use App\Support\Security\PublicPage;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads the caption and photo of a public Instagram post or reel. Instagram shows desktop page
 * requests only a login page, so the post is read as on an iPhone (as in RezepteApp2: the page
 * then carries og:description and the photo), then from its embed page, the link preview data
 * and – when the server has an Apify key – via Apify.
 */
class InstagramPostReader
{
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const LINK_PREVIEW = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';

    private const DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

    private const APIFY_URL = 'https://api.apify.com/v2/acts/apify~instagram-scraper/run-sync-get-dataset-items';

    /** What Instagram says about itself on the login page instead of the text of a post. */
    private const LOGIN_PAGE = '/(log ?in to (see|instagram)|create an account or log in|welcome back to instagram|erstelle ein konto oder melde dich|melde dich (an|bei instagram)|willkommen zurück bei instagram)/iu';

    public static function isInstagram(string $url): bool
    {
        return preg_match('/(^|\.)(instagram\.com|instagr\.am)$/', strtolower((string) parse_url($url, PHP_URL_HOST))) === 1;
    }

    /**
     * The post's shortcode for instagram.com/p/…, /reel/…, /reels/… and /tv/… links, else null. The
     * links of the share button (/share/…, /share/reel/…) carry a code of their own: resolve() asks for the post.
     */
    public static function shortcode(string $url): ?string
    {
        if (! self::isInstagram($url) || self::isShareLink($url)) {
            return null;
        }

        return self::postIn((string) parse_url($url, PHP_URL_PATH))['code'] ?? null;
    }

    private static function isShareLink(string $url): bool
    {
        return preg_match('#^/share/#i', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * @return array{code: string, url: string}|null
     */
    private static function postIn(string $path): ?array
    {
        return preg_match('#/(p|reel|tv)s?/([A-Za-z0-9_-]+)#', $path, $match) && ! str_starts_with(strtolower($path), '/share/')
            ? ['code' => $match[2], 'url' => 'https://www.instagram.com/'.$match[1].'/'.$match[2].'/'] : null;
    }

    /**
     * The address of the post behind any link to a post, also one of the share button: Instagram leads on to the
     * post, to the login page that names it, or names it in the page itself. Null when it does not.
     *
     * @return array{code: string, url: string}|null
     */
    public function resolve(string $url): ?array
    {
        if (! self::isInstagram($url)) {
            return null;
        }

        if (! self::isShareLink($url)) {
            return self::postIn((string) parse_url($url, PHP_URL_PATH));
        }

        foreach ([self::IPHONE, self::LINK_PREVIEW] as $userAgent) {
            try {
                $page = $this->page($url, $userAgent);
            } catch (Throwable) {
                continue;
            }

            parse_str((string) parse_url($page['url'], PHP_URL_QUERY), $query);
            $next = is_string($query['next'] ?? null) ? (string) parse_url($query['next'], PHP_URL_PATH) : '';
            $post = self::postIn((string) parse_url($page['url'], PHP_URL_PATH)) ?? self::postIn($next) ?? self::postIn($this->ownAddress($page['html']));

            if ($post !== null) {
                return $post;
            }
        }

        return null;
    }

    /** The address a page gives for itself. */
    private function ownAddress(string $html): string
    {
        if (preg_match('#<link[^>]*rel=["\']canonical["\'][^>]*href=["\']([^"\']+)["\']#i', $html, $match)) {
            return (string) parse_url(html_entity_decode($match[1]), PHP_URL_PATH);
        }

        return (string) parse_url((string) $this->meta($html, 'og:url'), PHP_URL_PATH);
    }

    /**
     * Caption and photo of the post; caption is null when Instagram gives nothing out. A shortened
     * caption is kept while the other sources are asked for a longer one.
     *
     * @param  array{code: string, url: string}  $post  see resolve()
     * @return array{caption: ?string, imageUrl: ?string}
     */
    public function read(array $post): array
    {
        $caption = null;
        $imageUrl = null;
        $sources = [
            fn () => $this->fromPage($post['url'], self::IPHONE),
            fn () => $this->fromEmbed($post['code']),
            fn () => $this->fromPage('https://www.instagram.com/p/'.$post['code'].'/', self::LINK_PREVIEW),
            'paid' => fn () => $this->fromApify($post['code']),
        ];

        foreach ($sources as $kind => $source) {
            // Costs something: only when Instagram itself gave nothing.
            if ($kind === 'paid' && $caption !== null) {
                break;
            }

            try {
                $found = $source();
            } catch (Throwable) {
                continue;
            }

            $imageUrl ??= $found['imageUrl'];

            if (mb_strlen((string) $found['caption']) > mb_strlen((string) $caption)) {
                $caption = $found['caption'];
                $imageUrl = $found['imageUrl'] ?? $imageUrl;
            }

            if ($caption !== null && ! self::isShortened($caption)) {
                break;
            }
        }

        // No text, but perhaps the photo: the form still opens with it.
        return ['caption' => $caption, 'imageUrl' => $imageUrl];
    }

    private static function isShortened(string $caption): bool
    {
        return preg_match('/(…|\.\.\.)\s*$/u', $caption) === 1;
    }

    /**
     * Never leaves Instagram, whatever its pages lead to.
     *
     * @return array{html: string, url: string}
     */
    private function page(string $url, string $userAgent): array
    {
        $page = PublicPage::get($url, ['User-Agent' => $userAgent, 'Accept-Language' => 'de,en;q=0.5'], timeout: 15, allowed: self::isInstagram(...));

        return ['html' => PublicPage::text($page['response']), 'url' => $page['url']];
    }

    /**
     * The public embed page ("/embed/captioned/") shows the caption without a login, as text or in its data.
     *
     * @return array{caption: ?string, imageUrl: ?string}
     */
    private function fromEmbed(string $shortcode): array
    {
        $html = $this->page('https://www.instagram.com/p/'.$shortcode.'/embed/captioned/', self::DESKTOP)['html'];
        $caption = null;

        if (preg_match('#<div class="Caption"[^>]*>(.*?)<div class="CaptionComments"#si', $html, $match)) {
            $inner = preg_replace('#<a class="CaptionUsername".*?</a>#si', '', $match[1]);
            $caption = $this->plain((string) $inner);
        }

        preg_match('#<img[^>]*class="[^"]*EmbeddedMediaImage[^"]*"[^>]*src="([^"]+)"#i', $html, $image);
        $data = blank($caption) || ! isset($image[1]) ? $this->embeddedData($html) : [];

        return ['caption' => $caption ?: ($data['caption'] ?? null), 'imageUrl' => isset($image[1]) ? html_entity_decode($image[1]) : ($data['imageUrl'] ?? null)];
    }

    /**
     * @return array{caption?: string, imageUrl?: string}
     */
    private function embeddedData(string $html): array
    {
        if (! preg_match('#"contextJSON"\s*:\s*("(?:[^"\\\\]++|\\\\.)*+")#', $html, $match)) {
            return [];
        }

        $media = data_get(json_decode((string) json_decode($match[1]), true), 'context.media') ?? data_get(json_decode((string) json_decode($match[1]), true), 'gql_data.shortcode_media');
        $caption = data_get($media, 'edge_media_to_caption.edges.0.node.text');
        $image = data_get($media, 'display_url');

        return array_filter(['caption' => is_string($caption) ? trim($caption) : null, 'imageUrl' => is_string($image) ? $image : null]);
    }

    /**
     * The post page as an iPhone or a link preview sees it: og:description holds the caption
     * ("12 likes, 3 comments - name on date: "caption"", often shortened), twitter:image the photo.
     *
     * @return array{caption: ?string, imageUrl: ?string}
     */
    private function fromPage(string $url, string $userAgent): array
    {
        $html = $this->page($url, $userAgent)['html'];

        return [
            'caption' => self::captionFromDescription((string) $this->meta($html, 'og:description')),
            'imageUrl' => $this->meta($html, 'twitter:image') ?: $this->meta($html, 'twitter:image:src') ?: $this->meta($html, 'og:image'),
        ];
    }

    private function meta(string $html, string $property): ?string
    {
        foreach ([
            '#<meta[^>]*(?:property|name)=["\']'.preg_quote($property, '#').'["\'][^>]*content=["\']([^"\']*)["\']#i',
            '#<meta[^>]*content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']'.preg_quote($property, '#').'["\']#i',
        ] as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
            }
        }

        return null;
    }

    /**
     * The caption part of og:description; the whole description when it has no quoted part
     * (Instagram cuts long captions off, then the closing quote is missing). Null when too short or
     * when it is only the login page speaking.
     */
    public static function captionFromDescription(string $description): ?string
    {
        if (preg_match(self::LOGIN_PAGE, $description)) {
            return null;
        }

        $caption = preg_match('/[：:]\s*["“„”](.+?)["”“]?\s*\.?\s*$/su', $description, $match) ? $match[1] : $description;
        $caption = trim(html_entity_decode($caption, ENT_QUOTES | ENT_HTML5));

        return mb_strlen($caption) > 20 ? $caption : null;
    }

    /**
     * Apify's Instagram scraper (only with APIFY_API_KEY, also used by the Instagram analysis).
     *
     * @return array{caption: ?string, imageUrl: ?string}
     */
    private function fromApify(string $shortcode): array
    {
        if (blank(config('services.instagram.apify_key'))) {
            return ['caption' => null, 'imageUrl' => null];
        }

        $item = (array) (Http::withToken((string) config('services.instagram.apify_key'))->timeout(120)
            ->post(self::APIFY_URL, ['directUrls' => ['https://www.instagram.com/p/'.$shortcode.'/'], 'resultsType' => 'posts', 'resultsLimit' => 1])
            ->throw()->json()[0] ?? []);

        return ['caption' => isset($item['caption']) ? $this->plain((string) $item['caption']) : null, 'imageUrl' => $item['displayUrl'] ?? null];
    }

    private function plain(string $html): string
    {
        $text = preg_replace('#<br\s*/?>#i', "\n", $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace("/[ \t]+/u", ' ', $text));
    }
}
