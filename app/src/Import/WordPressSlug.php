<?php

namespace App\Import;

use Normalizer;

/**
 * The slug WordPress made from a category or tag name, so an old /category/<slug>/ or /tag/<slug>/ address can be
 * matched to the blog term of that name (App\Control\WordPressRedirectController).
 *
 * Terms are matched by name because silverstripe/blog rebuilds every term's URL segment from its name whenever a
 * post is saved: a WordPress slug cannot be pinned on a term. On the 2026-11-30 backup only one of the 63 terms
 * the live site linked gets a different segment ("Strength & Functional Movement": WordPress
 * `strength-functional-movement`, the blog `strength-and-functional-movement`).
 *
 * A port of WordPress 7.1.5's sanitize_title() (remove_accents() then sanitize_title_with_dashes() in its
 * "display" context, the one WordPress uses to match a slug in a request) for the term names this site has
 * (GPL v2 or later, like WordPress). WordPress stores a term name HTML-escaped ("Strength &amp; Functional
 * Movement"), and its slug code then drops the entity, so the name is escaped first. remove_accents() is
 * approximated by Unicode decomposition (é to e); a letter with no decomposition is percent-encoded, as
 * WordPress's utf8_uri_encode() does with what remove_accents() leaves.
 */
final class WordPressSlug
{
    public static function fromName(string $name): string
    {
        // As WordPress stores it: & < > " ' as entities.
        $title = htmlspecialchars(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $title = self::removeAccents($title);

        // sanitize_title_with_dashes(), display context.
        $title = strip_tags($title);
        $title = (string) preg_replace('|%([a-fA-F0-9][a-fA-F0-9])|', '---$1---', $title);
        $title = str_replace('%', '', $title);
        $title = (string) preg_replace('|---([a-fA-F0-9][a-fA-F0-9])---|', '%$1', $title);
        if (preg_match('//u', $title) && preg_match('/[\x80-\xff]/', $title)) {
            $title = self::uriEncode(mb_strtolower($title, 'UTF-8'));
        }
        $title = strtolower($title);
        $title = (string) preg_replace('/&.+?;/', '', $title);
        $title = str_replace('.', '-', $title);
        $title = (string) preg_replace('/[^%a-z0-9 _-]/', '', $title);
        $title = (string) preg_replace('/\s+/', '-', $title);
        $title = (string) preg_replace('|-+|', '-', $title);
        return trim($title, '-');
    }

    /**
     * A slug from a request path, in the form fromName() returns: lower case, non-ASCII percent-encoded.
     * `/category/Swim/` and `/category/caf%C3%A9/` both work.
     */
    public static function normalise(string $slug): string
    {
        return strtolower(rawurlencode(rawurldecode($slug)));
    }

    private static function removeAccents(string $text): string
    {
        if (!preg_match('/[\x80-\xff]/', $text)) {
            return $text;
        }
        $special = ['ß' => 'ss', 'Æ' => 'AE', 'æ' => 'ae', 'Ø' => 'O', 'ø' => 'o', 'Œ' => 'OE', 'œ' => 'oe',
            'Đ' => 'D', 'đ' => 'd', 'Ł' => 'L', 'ł' => 'l', 'Þ' => 'TH', 'þ' => 'th', 'Ð' => 'DH', 'ð' => 'dh'];
        $text = strtr($text, $special);
        $decomposed = class_exists(Normalizer::class) ? Normalizer::normalize($text, Normalizer::FORM_D) : $text;
        return (string) preg_replace('/\p{Mn}+/u', '', (string) $decomposed);
    }

    /** WordPress's utf8_uri_encode(): every non-ASCII byte as %xx, lower case. */
    private static function uriEncode(string $text): string
    {
        return (string) preg_replace_callback('/[\x80-\xff]/', static fn (array $m) => '%' . strtolower(bin2hex($m[0])), $text);
    }
}
