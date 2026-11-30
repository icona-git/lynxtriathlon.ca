<?php

namespace App\Import;

/**
 * Turns a Yoast SEO title or description template ("%%title%% %%page%% %%sep%% %%sitename%%") into the text
 * Yoast printed, following WPSEO_Replace_Vars::replace() in Yoast 2x as the 2026-11-30 backup carries it:
 * tags stripped, known variables replaced, unknown ones removed, separators that end up next to each other
 * merged into one, whitespace tidied. Nothing else is changed, so a template that ended in a separator still
 * does ("Race Listings LYNX TRIATHLON |"): that is what the live page's <title> showed.
 *
 * Yoast collapsed only pairs of spaces; this collapses every run of whitespace, which a browser shows the same.
 */
final class YoastTitle
{
    /**
     * @param array<string, string> $vars variable name without the %% => its value ("sep", "sitename", "title" ...)
     */
    public static function render(string $template, array $vars): string
    {
        $text = self::stripTags($template);
        if (!str_contains($text, '%%')) {
            return self::tidy($text);
        }
        $sep = $vars['sep'] ?? '';
        $text = (string) preg_replace_callback('/%%([^%]+)%%/u', static fn ($m) => (string) ($vars[$m[1]] ?? ''), $text);
        if ($sep !== '') {
            $q = preg_quote($sep, '`');
            $text = (string) preg_replace('`' . $q . '(?:\s*' . $q . ')*`u', $sep, $text);
        }
        return self::tidy($text);
    }

    /** Yoast's separator setting ("sc-pipe") as the character it printed. */
    public static function separator(string $setting): string
    {
        return match ($setting) {
            'sc-dash' => '-',
            'sc-ndash' => '–',
            'sc-mdash' => '—',
            'sc-colon' => ':',
            'sc-middot' => '·',
            'sc-bull' => '•',
            'sc-star' => '*',
            'sc-smstar' => '⋆',
            'sc-pipe' => '|',
            'sc-tilde' => '~',
            'sc-laquo' => '«',
            'sc-raquo' => '»',
            'sc-lt' => '<',
            'sc-gt' => '>',
            default => '-',
        };
    }

    /** wp_strip_all_tags(): script and style blocks go with their contents, then every tag. */
    private static function stripTags(string $text): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        return strip_tags($text);
    }

    private static function tidy(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
