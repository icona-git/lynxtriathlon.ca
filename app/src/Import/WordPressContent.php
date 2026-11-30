<?php

namespace App\Import;

/**
 * Turns one WordPress post_content into the HTML the live page showed, ready to store in a SilverStripe
 * Content field. It runs WordPress's own `the_content` steps in WordPress's order:
 *
 * 1. Embeds (priority 8): a URL alone on its line becomes the player WordPress cached for that post
 *    (`_oembed_*` post meta), or a plain link where WordPress had no player (`{{unknown}}`), as WordPress did.
 * 2. WordPressFormatting::theContent(): wptexturize, wpautop, shortcode_unautop, capital_P_dangit, then
 *    (in WordPress's do_shortcode slot) the shortcodes below, then convert_smilies.
 * 3. Shortcodes: [caption] as WordPress printed it for a theme without HTML5 captions (i-max had none):
 *    `<div class="wp-caption ...">` with `<p class="wp-caption-text">`, which the vendored i-max stylesheet
 *    styles; [video] as WordPress's `<div class="wp-video"><video ...>` markup (no mediaelement script);
 *    [contact-form-7 ...] becomes `$UserDefinedForm`, where userforms puts the contact form. Other text in
 *    square brackets is left as text, as WordPress left unregistered shortcodes.
 * 4. Links: on this site's own host, an address that is a page or post becomes a `[sitetree_link,id=N]`
 *    shortcode (it follows the page if it is renamed); upload files become root-relative
 *    `/wp-content/uploads/...` paths (the media import maps them to assets); other site addresses become
 *    root-relative paths. Other hosts are untouched.
 * 5. The typographic entities wptexturize writes (&#8217; and friends) are stored as the characters they
 *    stand for, so editors see ’ rather than an entity. &#038; and other entities stay as they are.
 *
 * Each call records what it did in $notes (unresolved site links, embeds that became links), for the task's
 * report.
 */
final class WordPressContent
{
    /** The shortcodes WordPress had registered that occur in this site's content. */
    public const SHORTCODES = ['caption', 'wp_caption', 'video', 'embed', 'contact-form-7'];

    /** The host whose links are this site's. www. is optional, http and https both count. */
    private const SITE_HOST = '(?:www\.)?lynxtriathlon\.ca';

    /** The i-max theme's $content_width: the widest a [video] was printed. */
    private const CONTENT_WIDTH = 604;

    private const TEXTURIZE_ENTITIES = [8211, 8212, 8216, 8217, 8218, 8220, 8221, 8222, 8230, 8242, 8243, 215, 8482];

    /** @var list<string> */
    public array $notes = [];

    /** @var array<string, int> how many ids each [caption] id has had, for WordPress's unique-id suffixes */
    private array $captionIds = [];

    private int $videoInstance = 0;

    private int $postId = 0;

    /**
     * @param callable(string $path, string $query): ?string $resolveLink the href for a path on this site
     *     (decoded, starting with "/"; $query without "?"), or null to keep it as a root-relative path.
     */
    public function __construct(private $resolveLink)
    {
    }

    /**
     * @param list<string> $oembedCache the post's cached oEmbed values (`_oembed_*` meta, not `_oembed_time_*`)
     */
    public function render(string $raw, int $postId = 0, array $oembedCache = []): string
    {
        $this->captionIds = [];
        $this->videoInstance = 0;
        $this->postId = $postId;

        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        $text = $this->autoembed($text, $oembedCache);
        $text = WordPressFormatting::theContent($text, self::SHORTCODES, fn (string $html) => $this->doShortcodes($html, $oembedCache));
        $text = $this->rewriteLinks($text);
        return $this->decodeTexturizeEntities($text);
    }

    /** Plain text (a title): texturized as WordPress showed it, as characters, not entities. */
    public static function title(string $raw): string
    {
        $text = WordPressFormatting::texturize($raw);
        return html_entity_decode(trim($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    // --- 1. Embeds ---------------------------------------------------------------------------------

    /** WP_Embed::autoembed(): URLs on their own line, then URLs alone in a paragraph. */
    private function autoembed(string $text, array $oembedCache): string
    {
        if (!preg_match('#(^|\s|>)https?://#i', $text)) {
            return $text;
        }
        $callback = fn (array $m) => $m[1] . $this->embed($m[2], $oembedCache) . $m[3];
        $text = (string) preg_replace_callback('|^(\s*)(https?://[^\s<>"]+)(\s*)$|im', $callback, $text);
        return (string) preg_replace_callback('|(<p(?: [^>]*)?>\s*)(https?://[^\s<>"]+)(\s*</p>)|i', $callback, $text);
    }

    /** The cached player for a Vimeo or YouTube address, else a link to it (WordPress's maybe_make_link()). */
    private function embed(string $url, array $oembedCache): string
    {
        $id = null;
        if (preg_match('#^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d+)#i', $url, $m)) {
            $id = $m[1];
        } elseif (preg_match('#^https?://(?:www\.)?(?:youtu\.be/|youtube\.com/(?:watch\?v=|embed/))([\w-]{6,})#i', $url, $m)) {
            $id = $m[1];
        }
        if ($id !== null) {
            foreach ($oembedCache as $html) {
                if (str_starts_with(trim($html), '<iframe') && preg_match('#src="[^"]*/' . preg_quote($id, '#') . '[?"]#', $html)) {
                    return trim($html);
                }
            }
        }
        $this->notes[] = "embed kept as a link (WordPress had no player for it): {$url}";
        $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        return '<a href="' . $safe . '">' . $safe . '</a>';
    }

    // --- 3. Shortcodes -----------------------------------------------------------------------------

    /** do_shortcode() for the registered tags, with WordPress's regex (get_shortcode_regex()). */
    private function doShortcodes(string $html, array $oembedCache): string
    {
        if (!str_contains($html, '[')) {
            return $html;
        }
        $tags = implode('|', array_map(static fn ($t) => preg_quote($t, '/'), self::SHORTCODES));
        $regex = '/\[(\[?)(' . $tags . ')(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*?)(?:(\/)\]|\](?:([^\[]*+(?:\[(?!\/\2\])[^\[]*+)*+)\[\/\2\])?)(\]?)/s';
        return (string) preg_replace_callback($regex, function (array $m) use ($oembedCache) {
            if ($m[1] === '[' && ($m[6] ?? '') === ']') {
                return substr($m[0], 1, -1); // [[caption]] is an escaped shortcode: printed as text
            }
            $atts = self::parseAtts($m[3]);
            $content = $m[5] ?? '';
            return match ($m[2]) {
                'caption', 'wp_caption' => $this->caption($atts, $content),
                'video' => $this->video($atts, $content),
                'embed' => $this->embed(trim($content), $oembedCache),
                'contact-form-7' => '$UserDefinedForm',
                default => $m[0],
            };
        }, $html);
    }

    /** shortcode_parse_atts(). */
    private static function parseAtts(string $text): array
    {
        $atts = [];
        $pattern = '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|\'([^\']*)\'(?:\s|$)|(\S+)(?:\s|$)/';
        $text = (string) preg_replace("/[\x{00a0}\x{200b}]+/u", ' ', $text);
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                if (!empty($m[1])) {
                    $atts[strtolower($m[1])] = stripcslashes($m[2]);
                } elseif (!empty($m[3])) {
                    $atts[strtolower($m[3])] = stripcslashes($m[4]);
                } elseif (!empty($m[5])) {
                    $atts[strtolower($m[5])] = stripcslashes($m[6]);
                }
            }
        }
        return $atts;
    }

    /** img_caption_shortcode() for a theme without HTML5 caption support. */
    private function caption(array $atts, string $content): string
    {
        if (!isset($atts['caption'])) {
            if (preg_match('#((?:<a [^>]+>\s*)?<img [^>]+>(?:\s*</a>)?)(.*)#is', $content, $m)) {
                $content = $m[1];
                $atts['caption'] = trim($m[2]);
            }
        }
        $width = (int) ($atts['width'] ?? 0);
        $captionText = (string) ($atts['caption'] ?? '');
        if ($width < 1 || $captionText === '') {
            return $content;
        }
        $id = '';
        $captionId = '';
        $describedBy = '';
        if (!empty($atts['id'])) {
            $base = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $atts['id']);
            $n = $this->captionIds[$base] = ($this->captionIds[$base] ?? 0) + 1;
            $unique = $n === 1 ? $base : $base . '-' . $n;
            $id = 'id="' . htmlspecialchars($unique, ENT_QUOTES) . '" ';
            $captionIdValue = 'caption-' . str_replace('_', '-', $unique);
            $captionId = 'id="' . htmlspecialchars($captionIdValue, ENT_QUOTES) . '" ';
            $describedBy = 'aria-describedby="' . htmlspecialchars($captionIdValue, ENT_QUOTES) . '" ';
        }
        $class = trim('wp-caption ' . ($atts['align'] ?? 'alignnone') . ' ' . ($atts['class'] ?? ''));
        $style = 'style="width: ' . (10 + $width) . 'px" ';
        return sprintf(
            '<div %s%sclass="%s">%s%s</div>',
            $id,
            $style,
            htmlspecialchars($class, ENT_QUOTES),
            str_replace('<img ', '<img ' . $describedBy, $content),
            sprintf('<p %sclass="wp-caption-text">%s</p>', $captionId, $captionText)
        );
    }

    /** wp_video_shortcode() as the front end printed it (sized to the content width, no player script). */
    private function video(array $atts, string $content): string
    {
        $this->videoInstance++;
        $width = (int) ($atts['width'] ?? 640);
        $height = (int) ($atts['height'] ?? 360);
        if ($width > self::CONTENT_WIDTH) {
            $height = (int) round($height * self::CONTENT_WIDTH / $width);
            $width = self::CONTENT_WIDTH;
        }
        $types = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
            'mov' => 'video/quicktime', 'wmv' => 'video/x-ms-wmv', 'flv' => 'video/x-flv'];
        $sources = '';
        $fallback = '';
        foreach (array_merge(['src'], array_keys($types)) as $key) {
            $url = trim((string) ($atts[$key] ?? ''));
            if ($url === '') {
                continue;
            }
            $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $type = $types[$key] ?? ($types[$ext] ?? 'video/mp4');
            $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
            $sources .= '<source type="' . $type . '" src="' . $safe . '" />';
            $fallback = $fallback ?: '<a href="' . $safe . '">' . $safe . '</a>';
        }
        if ($sources === '') {
            $this->notes[] = '[video] shortcode with no file left as it was';
            return $content;
        }
        $attrs = sprintf('class="wp-video-shortcode" id="video-%d-%d" width="%d" height="%d" preload="metadata"',
            $this->postId, $this->videoInstance, $width, $height);
        return sprintf('<div style="width: %dpx;" class="wp-video"><video %s controls="controls">%s%s</video></div>',
            $width, $attrs, $sources, trim($content) !== '' ? trim($content) : $fallback);
    }

    // --- 4. Links ----------------------------------------------------------------------------------

    private function rewriteLinks(string $html): string
    {
        return (string) preg_replace_callback(
            '/(<[a-zA-Z][^>]*?\s(?:href|src)\s*=\s*)(["\'])(.*?)\2/s',
            function (array $m) {
                $value = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $new = $this->rewriteUrl($value);
                if ($new === null) {
                    return $m[0];
                }
                return $m[1] . $m[2] . htmlspecialchars($new, ENT_QUOTES, 'UTF-8', false) . $m[2];
            },
            $html
        );
    }

    /** The new address for $url, or null to leave the attribute exactly as it was. */
    private function rewriteUrl(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^(?:https?:)?//' . self::SITE_HOST . '(?=[/?\#]|$)#i', $url, $m)) {
            $rest = substr($url, strlen($m[0]));
        } elseif (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $rest = $url;
        } else {
            return null;
        }
        $fragment = '';
        if (($hash = strpos($rest, '#')) !== false) {
            $fragment = substr($rest, $hash);
            $rest = substr($rest, 0, $hash);
        }
        $query = '';
        if (($q = strpos($rest, '?')) !== false) {
            $query = substr($rest, $q + 1);
            $rest = substr($rest, 0, $q);
        }
        $path = $rest === '' ? '/' : $rest;
        if (stripos($path, '/wp-content/uploads/') === 0) {
            return $path . ($query !== '' ? '?' . $query : '') . $fragment;
        }
        $href = ($this->resolveLink)(rawurldecode($path), $query);
        if ($href === null) {
            $this->notes[] = 'site link kept as a path (no page or post answers it): ' . $path . ($query !== '' ? '?' . $query : '');
            return $path . ($query !== '' ? '?' . $query : '') . $fragment;
        }
        return $href . $fragment;
    }

    // --- 5. Entities -------------------------------------------------------------------------------

    private function decodeTexturizeEntities(string $html): string
    {
        $codes = implode('|', self::TEXTURIZE_ENTITIES);
        return (string) preg_replace_callback('/&#(' . $codes . ');/', static fn ($m) => mb_chr((int) $m[1], 'UTF-8'), $html);
    }
}
