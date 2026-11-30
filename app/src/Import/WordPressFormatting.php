<?php

namespace App\Import;

/**
 * Ported from WordPress 7.1.5 wp-includes/formatting.php and shortcodes.php (GPL v2 or later).
 * Used only by the one-off WordPress import.
 *
 * The old site stored its posts as Classic Editor HTML: mostly without <p> tags, with straight quotes,
 * and with shortcodes. WordPress formatted that text only when it displayed it. The importer must store
 * what the visitor actually saw, so these are literal ports of the display-time formatting functions.
 * Only what had to change was changed: WordPress globals became parameters, apply_filters() became its
 * default value, and _x() / __() became the English string.
 *
 *  - autop()           wpautop(): blank lines become paragraphs, single newlines become <br />.
 *  - shortcodeUnautop() shortcode_unautop(): takes a shortcode that stands alone back out of its <p>.
 *  - texturize()       wptexturize(): curly quotes, primes, apostrophes, dashes, ellipsis, and so on.
 *  - convertSmilies()  convert_smilies(): ":)" and friends become emoji (see its docblock).
 *  - capitalPDangit()  capital_P_dangit(): "Wordpress" becomes "WordPress".
 *  - theContent()      the formatting part of the the_content filter chain, in WordPress's order.
 */
final class WordPressFormatting
{
    /** wp_spaces_regexp() default. */
    private const SPACES = '[\r\n\t ]|\xC2\xA0|&nbsp;';

    /** English defaults for texturize(), built on first use. They do not depend on shortcodes. */
    private static ?array $tz = null;

    /** The smilies regex and table, built on first use (smilies_init()). */
    private static ?array $smilies = null;

    /** html_split regex cache (get_html_split_regex()). */
    private static ?string $htmlSplitRegex = null;

    /** The wptexturize-specific html regex (without shortcodes), cached by _get_wptexturize_split_regex(). */
    private static ?string $texturizeHtmlRegex = null;

    private function __construct()
    {
    }

    // ------------------------------------------------------------------------------------------
    // the_content chain
    // ------------------------------------------------------------------------------------------

    /**
     * The formatting part of WordPress's the_content filter chain, in the order wp-includes/default-filters.php
     * (and class-wp-embed.php) registers it. WordPress runs these, by priority and then registration order:
     *
     *   8   WP_Embed::run_shortcode, WP_Embed::autoembed        LEFT TO THE CALLER (run BEFORE this method)
     *   8   apply_block_hooks_to_content_from_post_object       not run (no blocks on this site)
     *   9   do_blocks                                           not run (no blocks on this site)
     *   10  wptexturize                                         RUNS 1st   (texturize)
     *   10  wpautop                                             RUNS 2nd   (autop)
     *   10  shortcode_unautop                                   RUNS 3rd   (shortcodeUnautop)
     *   10  prepend_attachment                                  not run (importer does not need it)
     *   10  wp_replace_insecure_home_url                        LEFT TO THE CALLER (links)
     *   11  capital_P_dangit  (registered earlier in the file)  RUNS 4th   (capitalPDangit)
     *   11  do_shortcode                                        LEFT TO THE CALLER, but see $expandShortcodes
     *   12  wp_filter_content_tags                              LEFT TO THE CALLER (images, lazy loading, srcset)
     *   20  convert_smilies                                     RUNS 5th   (convertSmilies)
     *
     * So in real WordPress: embeds are expanded first, then the text is texturized, paragraphed and un-wrapped,
     * "Wordpress" is fixed, shortcodes are then expanded (their output is NOT texturized or paragraphed), image
     * tags are rewritten, and smilies are converted LAST, over the shortcode output and the rewritten tags too.
     *
     * Consequences for the caller: expand [embed] and bare-URL embeds BEFORE calling this; expand every other
     * shortcode AFTER it (never before, or their HTML would be texturized and wrapped in <p>). To keep smilies
     * correctly last, pass the caller's shortcode and image handling as $expandShortcodes: it is called with the
     * text at the exact point where do_shortcode (priority 11) and wp_filter_content_tags (12) would have run,
     * i.e. after capitalPDangit() and before convertSmilies(). If it is null that step is skipped, and the
     * caller must accept that smilies were converted before its own expansion.
     *
     * @param string[]      $shortcodeTags    Registered shortcode names (the keys of WordPress's $shortcode_tags).
     * @param callable|null $expandShortcodes fn(string): string, the do_shortcode / wp_filter_content_tags slot.
     */
    public static function theContent(string $text, array $shortcodeTags, ?callable $expandShortcodes = null): string
    {
        $text = self::texturize($text, $shortcodeTags);
        $text = self::autop($text);
        $text = self::shortcodeUnautop($text, $shortcodeTags);
        $text = self::capitalPDangit($text);
        if ($expandShortcodes !== null) {
            $text = $expandShortcodes($text);
        }
        return self::convertSmilies($text);
    }

    // ------------------------------------------------------------------------------------------
    // wptexturize
    // ------------------------------------------------------------------------------------------

    /**
     * wptexturize() with WordPress's English strings, run_wptexturize on, no filters, and no
     * $wp_cockneyreplace override. Nothing is cached across calls except the English strings, so
     * different $shortcodeTags on a later call are honoured.
     *
     * @param string[] $shortcodeTags Registered shortcode names that texturize must step over.
     */
    public static function texturize(string $text, array $shortcodeTags = []): string
    {
        $t = self::texturizeTables();

        // If there's nothing to do, just stop.
        if (empty($text)) {
            return $text;
        }

        $static_characters = $t['static_characters'];
        $static_replacements = $t['static_replacements'];
        $dynamic_characters = $t['dynamic_characters'];
        $dynamic_replacements = $t['dynamic_replacements'];
        $apos = $t['apos'];
        $prime = $t['prime'];
        $double_prime = $t['double_prime'];
        $opening_quote = $t['opening_quote'];
        $closing_quote = $t['closing_quote'];
        $opening_single_quote = $t['opening_single_quote'];
        $closing_single_quote = $t['closing_single_quote'];
        $open_q_flag = '<!--oq-->';
        $open_sq_flag = '<!--osq-->';
        $apos_flag = '<!--apos-->';

        $no_texturize_tags = ['pre', 'code', 'kbd', 'style', 'script', 'tt'];
        $no_texturize_shortcodes = ['code'];

        $no_texturize_tags_stack = [];
        $no_texturize_shortcodes_stack = [];

        // Look for shortcodes and HTML elements.

        preg_match_all('@\[/?([^<>&/\[\]\x00-\x20=]++)@', $text, $matches);
        $tagnames = array_intersect($shortcodeTags, $matches[1]);
        $found_shortcodes = !empty($tagnames);
        $shortcode_regex = $found_shortcodes ? self::texturizeShortcodeRegex($tagnames) : '';
        $regex = self::texturizeSplitRegex($shortcode_regex);

        $textarr = preg_split($regex, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        foreach ($textarr as &$curl) {
            // Only call _wptexturize_pushpop_element if $curl is a delimiter.
            $first = $curl[0];
            if ('<' === $first) {
                if (str_starts_with($curl, '<!--')) {
                    // This is an HTML comment delimiter.
                    continue;
                } else {
                    // This is an HTML element delimiter.

                    // Replace each & with &#038; unless it already looks like an entity.
                    $curl = preg_replace('/&(?!#(?:\d+|x[a-f0-9]+);|[a-z1-4]{1,8};)/i', '&#038;', $curl);

                    self::pushpopElement($curl, $no_texturize_tags_stack, $no_texturize_tags);
                }
            } elseif ('' === trim($curl)) {
                // This is a newline between delimiters. Performance improves when we check this.
                continue;
            } elseif ('[' === $first && $found_shortcodes && 1 === preg_match('/^' . $shortcode_regex . '$/', $curl)) {
                // This is a shortcode delimiter.

                if (!str_starts_with($curl, '[[') && !str_ends_with($curl, ']]')) {
                    // Looks like a normal shortcode.
                    self::pushpopElement($curl, $no_texturize_shortcodes_stack, $no_texturize_shortcodes);
                } else {
                    // Looks like an escaped shortcode.
                    continue;
                }
            } elseif (empty($no_texturize_shortcodes_stack) && empty($no_texturize_tags_stack)) {
                // This is neither a delimiter, nor is this content inside of no_texturize pairs. Do texturize.

                $curl = str_replace($static_characters, $static_replacements, $curl);

                if (str_contains($curl, "'")) {
                    $curl = preg_replace($dynamic_characters['apos'], $dynamic_replacements['apos'], $curl);
                    $curl = self::texturizePrimes($curl, "'", $prime, $open_sq_flag, $closing_single_quote);
                    $curl = str_replace($apos_flag, $apos, $curl);
                    $curl = str_replace($open_sq_flag, $opening_single_quote, $curl);
                }
                if (str_contains($curl, '"')) {
                    $curl = preg_replace($dynamic_characters['quote'], $dynamic_replacements['quote'], $curl);
                    $curl = self::texturizePrimes($curl, '"', $double_prime, $open_q_flag, $closing_quote);
                    $curl = str_replace($open_q_flag, $opening_quote, $curl);
                }
                if (str_contains($curl, '-')) {
                    $curl = preg_replace($dynamic_characters['dash'], $dynamic_replacements['dash'], $curl);
                }

                // 9x9 (times), but never 0x9999.
                if (1 === preg_match('/(?<=\d)x\d/', $curl)) {
                    // Searching for a digit is 10 times more expensive than for the x, so we avoid doing this one!
                    $curl = preg_replace('/\b(\d(?(?<=0)[\d\.,]+|[\d\.,]*))x(\d[\d\.,]*)\b/', '$1&#215;$2', $curl);
                }

                // Replace each & with &#038; unless it already looks like an entity.
                $curl = preg_replace('/&(?!#(?:\d+|x[a-f0-9]+);|[a-z1-4]{1,8};)/i', '&#038;', $curl);
            }
        }
        unset($curl);

        return implode('', $textarr);
    }

    /** The "run once" setup block of wptexturize(), with English strings. */
    private static function texturizeTables(): array
    {
        if (self::$tz !== null) {
            return self::$tz;
        }

        $open_q_flag = '<!--oq-->';
        $open_sq_flag = '<!--osq-->';
        $apos_flag = '<!--apos-->';

        $opening_quote = '&#8220;';
        $closing_quote = '&#8221;';
        $apos = '&#8217;';
        $prime = '&#8242;';
        $double_prime = '&#8243;';
        $opening_single_quote = '&#8216;';
        $closing_single_quote = '&#8217;';
        $en_dash = '&#8211;';
        $em_dash = '&#8212;';

        $cockney = explode(
            ',',
            "'tain't,'twere,'twas,'tis,'twill,'til,'bout,'nuff,'round,'cause,'em"
        );
        $cockneyreplace = explode(
            ',',
            '&#8217;tain&#8217;t,&#8217;twere,&#8217;twas,&#8217;tis,&#8217;twill,&#8217;til,&#8217;bout,&#8217;nuff,&#8217;round,&#8217;cause,&#8217;em'
        );

        $static_characters = array_merge(['...', '``', '\'\'', ' (tm)'], $cockney);
        $static_replacements = array_merge(['&#8230;', $opening_quote, $closing_quote, ' &#8482;'], $cockneyreplace);

        $dynamic_characters = ['apos' => [], 'quote' => [], 'dash' => []];
        $dynamic_replacements = ['apos' => [], 'quote' => [], 'dash' => []];
        $dynamic = [];
        $spaces = self::SPACES;

        // '99' and '99" are ambiguous among other patterns; assume it's an abbreviated year at the end of a quotation.
        if ("'" !== $apos || "'" !== $closing_single_quote) {
            $dynamic['/\'(\d\d)\'(?=\Z|[.,:;!?)}\-\]]|&gt;|' . $spaces . ')/'] = $apos_flag . '$1' . $closing_single_quote;
        }
        if ("'" !== $apos || '"' !== $closing_quote) {
            $dynamic['/\'(\d\d)"(?=\Z|[.,:;!?)}\-\]]|&gt;|' . $spaces . ')/'] = $apos_flag . '$1' . $closing_quote;
        }

        // '99 '99s '99's (apostrophe)  But never '9 or '99% or '999 or '99.0.
        if ("'" !== $apos) {
            $dynamic['/\'(?=\d\d(?:\Z|(?![%\d]|[.,]\d)))/'] = $apos_flag;
        }

        // Quoted numbers like '0.42'.
        if ("'" !== $opening_single_quote && "'" !== $closing_single_quote) {
            $dynamic['/(?<=\A|' . $spaces . ')\'(\d[.,\d]*)\'/'] = $open_sq_flag . '$1' . $closing_single_quote;
        }

        // Single quote at start, or preceded by (, {, <, [, ", -, or spaces.
        if ("'" !== $opening_single_quote) {
            $dynamic['/(?<=\A|[([{"\-]|&lt;|' . $spaces . ')\'/'] = $open_sq_flag;
        }

        // Apostrophe in a word. No spaces, double apostrophes, or other punctuation.
        if ("'" !== $apos) {
            $dynamic['/(?<!' . $spaces . ')\'(?!\Z|[.,:;!?"\'(){}[\]\-]|&[lg]t;|' . $spaces . ')/'] = $apos_flag;
        }

        $dynamic_characters['apos'] = array_keys($dynamic);
        $dynamic_replacements['apos'] = array_values($dynamic);
        $dynamic = [];

        // Quoted numbers like "42".
        if ('"' !== $opening_quote && '"' !== $closing_quote) {
            $dynamic['/(?<=\A|' . $spaces . ')"(\d[.,\d]*)"/'] = $open_q_flag . '$1' . $closing_quote;
        }

        // Double quote at start, or preceded by (, {, <, [, -, or spaces, and not followed by spaces.
        if ('"' !== $opening_quote) {
            $dynamic['/(?<=\A|[([{\-]|&lt;|' . $spaces . ')"(?!' . $spaces . ')/'] = $open_q_flag;
        }

        $dynamic_characters['quote'] = array_keys($dynamic);
        $dynamic_replacements['quote'] = array_values($dynamic);
        $dynamic = [];

        // Dashes and spaces.
        $dynamic['/---/'] = $em_dash;
        $dynamic['/(?<=^|' . $spaces . ')--(?=$|' . $spaces . ')/'] = $em_dash;
        $dynamic['/(?<!xn)--/'] = $en_dash;
        $dynamic['/(?<=^|' . $spaces . ')-(?=$|' . $spaces . ')/'] = $en_dash;

        $dynamic_characters['dash'] = array_keys($dynamic);
        $dynamic_replacements['dash'] = array_values($dynamic);

        return self::$tz = [
            'static_characters' => $static_characters,
            'static_replacements' => $static_replacements,
            'dynamic_characters' => $dynamic_characters,
            'dynamic_replacements' => $dynamic_replacements,
            'apos' => $apos,
            'prime' => $prime,
            'double_prime' => $double_prime,
            'opening_quote' => $opening_quote,
            'closing_quote' => $closing_quote,
            'opening_single_quote' => $opening_single_quote,
            'closing_single_quote' => $closing_single_quote,
        ];
    }

    /**
     * wptexturize_primes(): implements a logic tree to determine whether or not "7'." represents seven feet,
     * then converts the special char into either a prime char or a closing quote char.
     */
    private static function texturizePrimes(string $haystack, string $needle, string $prime, string $open_quote, string $close_quote): string
    {
        $spaces = self::SPACES;
        $flag = '<!--wp-prime-or-quote-->';
        $quote_pattern = "/$needle(?=\\Z|[.,:;!?)}\\-\\]]|&gt;|" . $spaces . ')/';
        $prime_pattern = "/(?<=\\d)$needle/";
        $flag_after_digit = "/(?<=\\d)$flag/";
        $flag_no_digit = "/(?<!\\d)$flag/";

        $sentences = explode($open_quote, $haystack);

        foreach ($sentences as $key => &$sentence) {
            if (!str_contains($sentence, $needle)) {
                continue;
            } elseif (0 !== $key && 0 === substr_count($sentence, $close_quote)) {
                $sentence = preg_replace($quote_pattern, $flag, $sentence, -1, $count);
                if ($count > 1) {
                    // This sentence appears to have multiple closing quotes. Attempt Vulcan logic.
                    $sentence = preg_replace($flag_no_digit, $close_quote, $sentence, -1, $count2);
                    if (0 === $count2) {
                        // Try looking for a quote followed by a period.
                        $count2 = substr_count($sentence, "$flag.");
                        if ($count2 > 0) {
                            // Assume the rightmost quote-period match is the end of quotation.
                            $pos = strrpos($sentence, "$flag.");
                        } else {
                            /*
                             * When all else fails, make the rightmost candidate a closing quote.
                             * This is most likely to be problematic in the context of bug #18549.
                             */
                            $pos = strrpos($sentence, $flag);
                        }
                        $sentence = substr_replace($sentence, $close_quote, $pos, strlen($flag));
                    }
                    // Use conventional replacement on any remaining primes and quotes.
                    $sentence = preg_replace($prime_pattern, $prime, $sentence);
                    $sentence = preg_replace($flag_after_digit, $prime, $sentence);
                    $sentence = str_replace($flag, $close_quote, $sentence);
                } elseif (1 === $count) {
                    // Found only one closing quote candidate, so give it priority over primes.
                    $sentence = str_replace($flag, $close_quote, $sentence);
                    $sentence = preg_replace($prime_pattern, $prime, $sentence);
                } else {
                    // No closing quotes found. Just run primes pattern.
                    $sentence = preg_replace($prime_pattern, $prime, $sentence);
                }
            } else {
                $sentence = preg_replace($prime_pattern, $prime, $sentence);
                $sentence = preg_replace($quote_pattern, $close_quote, $sentence);
            }
            if ('"' === $needle && str_contains($sentence, '"')) {
                $sentence = str_replace('"', $close_quote, $sentence);
            }
        }
        unset($sentence);

        return implode($open_quote, $sentences);
    }

    /**
     * _wptexturize_pushpop_element(): searches for disabled element tags. Pushes element to stack on tag open
     * and pops on tag close. Assumes first char of $text is tag opening and last char is tag closing.
     */
    private static function pushpopElement(string $text, array &$stack, array $disabled_elements): void
    {
        // Is it an opening tag or closing tag?
        if (isset($text[1]) && '/' !== $text[1]) {
            $opening_tag = true;
            $name_offset = 1;
        } elseif (0 === count($stack)) {
            // Stack is empty. Just stop.
            return;
        } else {
            $opening_tag = false;
            $name_offset = 2;
        }

        // Parse out the tag name.
        $space = strpos($text, ' ');
        if (false === $space) {
            $space = -1;
        } else {
            $space -= $name_offset;
        }
        $tag = substr($text, $name_offset, $space);

        // Handle disabled tags.
        if (in_array($tag, $disabled_elements, true)) {
            if ($opening_tag) {
                /*
                 * This disables texturize until we find a closing tag of our type
                 * (e.g. <pre>) even if there was invalid nesting before that.
                 *
                 * Example: in the case <pre>sadsadasd</code>"baba"</pre>
                 *          "baba" won't be texturized.
                 */
                array_push($stack, $tag);
            } elseif (end($stack) === $tag) {
                array_pop($stack);
            }
        }
    }

    /** _get_wptexturize_split_regex(): the combined regular expression for HTML and shortcodes. */
    private static function texturizeSplitRegex(string $shortcode_regex = ''): string
    {
        if (self::$texturizeHtmlRegex === null) {
            $comment_regex =
                '!'             // Start of comment, after the <.
                . '(?:'         // Unroll the loop: Consume everything until --> is found.
                .     '-(?!->)' // Dash not followed by end of comment.
                .     '[^\-]*+' // Consume non-dashes.
                . ')*+'         // Loop possessively.
                . '(?:-->)?';   // End of comment. If not found, match all input.

            self::$texturizeHtmlRegex =
                '<'                  // Find start of element.
                . '(?(?=!--)'        // Is this a comment?
                .     $comment_regex // Find end of comment.
                . '|'
                .     '[^>]*>?'      // Find end of element. If not found, match all input.
                . ')';
        }

        if (empty($shortcode_regex)) {
            return '/(' . self::$texturizeHtmlRegex . ')/';
        }
        return '/(' . self::$texturizeHtmlRegex . '|' . $shortcode_regex . ')/';
    }

    /** _get_wptexturize_shortcode_regex(): the regular expression for shortcodes. */
    private static function texturizeShortcodeRegex(array $tagnames): string
    {
        $tagregexp = implode('|', array_map('preg_quote', $tagnames));
        $tagregexp = "(?:$tagregexp)(?=[\\s\\]\\/])"; // Excerpt of get_shortcode_regex().
        return
            '\['                // Find start of shortcode.
            . '[\/\[]?'         // Shortcodes may begin with [/ or [[.
            . $tagregexp        // Only match registered shortcodes, because performance.
            . '(?:'
            .     '[^\[\]<>]+'  // Shortcodes do not contain other shortcodes. Quantifier critical.
            . '|'
            .     '<[^\[\]>]*>' // HTML elements permitted. Prevents matching ] before >.
            . ')*+'             // Possessive critical.
            . '\]'              // Find end of shortcode.
            . '\]?';            // Shortcodes may end with ]].
    }

    // ------------------------------------------------------------------------------------------
    // wpautop
    // ------------------------------------------------------------------------------------------

    /**
     * wpautop(): replaces double line breaks with paragraph elements; remaining line breaks become <br />
     * unless $br is false. Line breaks within <script>, <style>, <svg> and <math> are not affected.
     */
    public static function autop(string $text, bool $br = true): string
    {
        $pre_tags = [];

        if ('' === trim($text)) {
            return '';
        }

        // Just to make things a little easier, pad the end.
        $text = $text . "\n";

        /*
         * Pre tags shouldn't be touched by autop.
         * Replace pre tags with placeholders and bring them back after autop.
         */
        if (str_contains($text, '<pre')) {
            $text_parts = explode('</pre>', $text);
            $last_part = array_pop($text_parts);
            $text = '';
            $i = 0;

            foreach ($text_parts as $text_part) {
                $start = strpos($text_part, '<pre');

                // Malformed HTML?
                if (false === $start) {
                    $text .= $text_part;
                    continue;
                }

                $name = "<pre wp-pre-tag-$i></pre>";
                $pre_tags[$name] = substr($text_part, $start) . '</pre>';

                $text .= substr($text_part, 0, $start) . $name;
                ++$i;
            }

            $text .= $last_part;
        }
        // Change multiple <br>'s into two line breaks, which will turn into paragraphs.
        $text = preg_replace('|<br\s*/?>\s*<br\s*/?>|', "\n\n", $text);

        $allblocks = '(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary)';

        // Add a double line break above block-level opening tags.
        $text = preg_replace('!(<' . $allblocks . '[\s/>])!', "\n\n$1", $text);

        // Add a double line break below block-level closing tags.
        $text = preg_replace('!(</' . $allblocks . '>)!', "$1\n\n", $text);

        // Add a double line break after hr tags, which are self closing.
        $text = preg_replace('!(<hr\s*?/?>)!', "$1\n\n", $text);

        // Standardize newline characters to "\n".
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Find newlines in all elements and add placeholders.
        $text = self::replaceInHtmlTags($text, ["\n" => ' <!-- wpnl --> ']);

        // Collapse line breaks before and after <option> elements so they don't get autop'd.
        if (str_contains($text, '<option')) {
            $text = preg_replace('|\s*<option|', '<option', $text);
            $text = preg_replace('|</option>\s*|', '</option>', $text);
        }

        /*
         * Collapse line breaks inside <object> elements, before <param> and <embed> elements
         * so they don't get autop'd.
         */
        if (str_contains($text, '</object>')) {
            $text = preg_replace('|(<object[^>]*>)\s*|', '$1', $text);
            $text = preg_replace('|\s*</object>|', '</object>', $text);
            $text = preg_replace('%\s*(</?(?:param|embed)[^>]*>)\s*%', '$1', $text);
        }

        /*
         * Collapse line breaks inside <audio> and <video> elements,
         * before and after <source> and <track> elements.
         */
        if (str_contains($text, '<source') || str_contains($text, '<track')) {
            $text = preg_replace('%([<\[](?:audio|video)[^>\]]*[>\]])\s*%', '$1', $text);
            $text = preg_replace('%\s*([<\[]/(?:audio|video)[>\]])%', '$1', $text);
            $text = preg_replace('%\s*(<(?:source|track)[^>]*>)\s*%', '$1', $text);
        }

        // Collapse line breaks before and after <figcaption> elements.
        if (str_contains($text, '<figcaption')) {
            $text = preg_replace('|\s*(<figcaption[^>]*>)|', '$1', $text);
            $text = preg_replace('|</figcaption>\s*|', '</figcaption>', $text);
        }

        // Remove more than two contiguous line breaks.
        $text = preg_replace("/\n\n+/", "\n\n", $text);

        // Split up the contents into an array of strings, separated by double line breaks.
        $paragraphs = preg_split('/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY);

        // Reset $text prior to rebuilding.
        $text = '';

        // Rebuild the content as a string, wrapping every bit with a <p>.
        foreach ($paragraphs as $paragraph) {
            $text .= '<p>' . trim($paragraph, "\n") . "</p>\n";
        }

        // Under certain strange conditions it could create a P of entirely whitespace.
        $text = preg_replace('|<p>\s*</p>|', '', $text);

        // Add a closing <p> inside <div>, <address>, or <form> tag if missing.
        $text = preg_replace('!<p>([^<]+)</(div|address|form)>!', '<p>$1</p></$2>', $text);

        // If an opening or closing block element tag is wrapped in a <p>, unwrap it.
        $text = preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $text);

        // In some cases <li> may get wrapped in <p>, fix them.
        $text = preg_replace('|<p>(<li.+?)</p>|', '$1', $text);

        // If a <blockquote> is wrapped with a <p>, move it inside the <blockquote>.
        $text = preg_replace('!<p><blockquote((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>!i', '<blockquote$1><p>', $text);
        $text = str_replace('</blockquote></p>', '</p></blockquote>', $text);

        // If an opening or closing block element tag is preceded by an opening <p> tag, remove it.
        $text = preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)!', '$1', $text);

        // If an opening or closing block element tag is followed by a closing <p> tag, remove it.
        $text = preg_replace('!(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $text);

        // Optionally insert line breaks.
        if ($br) {
            // Replace newlines that shouldn't be touched with a placeholder.
            $text = preg_replace_callback('/<(script|style|svg|math).*?<\/\\1>/s', [self::class, 'autopNewlinePreservationHelper'], $text);

            // Normalize <br>.
            $text = str_replace(['<br>', '<br/>'], '<br />', $text);

            // Replace any new line characters that aren't preceded by a <br /> with a <br />.
            $text = preg_replace('|(?<!<br />)\s*\n|', "<br />\n", $text);

            // Replace newline placeholders with newlines.
            $text = str_replace('<WPPreserveNewline />', "\n", $text);
        }

        // If a <br /> tag is after an opening or closing block tag, remove it.
        $text = preg_replace('!(</?' . $allblocks . '[^>]*>)\s*<br />!', '$1', $text);

        // If a <br /> tag is before a subset of opening or closing block tags, remove it.
        $text = preg_replace('!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!', '$1', $text);
        $text = preg_replace("|\n</p>$|", '</p>', $text);

        // Replace placeholder <pre> tags with their original content.
        if (!empty($pre_tags)) {
            $text = str_replace(array_keys($pre_tags), array_values($pre_tags), $text);
        }

        // Restore newlines in all elements.
        if (str_contains($text, '<!-- wpnl -->')) {
            $text = str_replace([' <!-- wpnl --> ', '<!-- wpnl -->'], "\n", $text);
        }

        return $text;
    }

    /** _autop_newline_preservation_helper(): newline preservation helper for autop(). */
    private static function autopNewlinePreservationHelper(array $matches): string
    {
        return str_replace("\n", '<WPPreserveNewline />', $matches[0]);
    }

    /** wp_html_split(): separates HTML elements and comments from the text. */
    private static function htmlSplit(string $input): array
    {
        return preg_split(self::htmlSplitRegex(), $input, -1, PREG_SPLIT_DELIM_CAPTURE);
    }

    /** get_html_split_regex(): the regular expression for an HTML element. */
    private static function htmlSplitRegex(): string
    {
        if (self::$htmlSplitRegex === null) {
            $comments =
                '!'             // Start of comment, after the <.
                . '(?:'         // Unroll the loop: Consume everything until --> is found.
                .     '-(?!->)' // Dash not followed by end of comment.
                .     '[^\-]*+' // Consume non-dashes.
                . ')*+'         // Loop possessively.
                . '(?:-->)?';   // End of comment. If not found, match all input.

            $cdata =
                '!\[CDATA\['    // Start of comment, after the <.
                . '[^\]]*+'     // Consume non-].
                . '(?:'         // Unroll the loop: Consume everything until ]]> is found.
                .     '](?!]>)' // One ] not followed by end of comment.
                .     '[^\]]*+' // Consume non-].
                . ')*+'         // Loop possessively.
                . '(?:]]>)?';   // End of comment. If not found, match all input.

            $escaped =
                '(?='             // Is the element escaped?
                .    '!--'
                . '|'
                .    '!\[CDATA\['
                . ')'
                . '(?(?=!-)'      // If yes, which type?
                .     $comments
                . '|'
                .     $cdata
                . ')';

            self::$htmlSplitRegex =
                '/('                // Capture the entire match.
                .     '<'           // Find start of element.
                .     '(?'          // Conditional expression follows.
                .         $escaped  // Find end of escaped element.
                .     '|'           // ...else...
                .         '[^>]*>?' // Find end of normal element.
                .     ')'
                . ')/';
        }

        return self::$htmlSplitRegex;
    }

    /** wp_replace_in_html_tags(): replaces characters or phrases within HTML elements only. */
    private static function replaceInHtmlTags(string $haystack, array $replace_pairs): string
    {
        // Find all elements.
        $textarr = self::htmlSplit($haystack);
        $changed = false;

        // Optimize when searching for one item.
        if (1 === count($replace_pairs)) {
            // Extract $needle and $replace.
            $needle = array_key_first($replace_pairs);
            $replace = $replace_pairs[$needle];

            // Loop through delimiters (elements) only.
            for ($i = 1, $c = count($textarr); $i < $c; $i += 2) {
                if (str_contains($textarr[$i], $needle)) {
                    $textarr[$i] = str_replace($needle, $replace, $textarr[$i]);
                    $changed = true;
                }
            }
        } else {
            // Extract all $needles.
            $needles = array_keys($replace_pairs);

            // Loop through delimiters (elements) only.
            for ($i = 1, $c = count($textarr); $i < $c; $i += 2) {
                foreach ($needles as $needle) {
                    if (str_contains($textarr[$i], $needle)) {
                        $textarr[$i] = strtr($textarr[$i], $replace_pairs);
                        $changed = true;
                        // After one strtr() break out of the foreach loop and look at next element.
                        break;
                    }
                }
            }
        }

        if ($changed) {
            $haystack = implode($textarr);
        }

        return $haystack;
    }

    // ------------------------------------------------------------------------------------------
    // shortcode_unautop
    // ------------------------------------------------------------------------------------------

    /**
     * shortcode_unautop(): don't auto-p wrap shortcodes that stand alone.
     *
     * @param string[] $tags Registered shortcode names (WordPress's array_keys($shortcode_tags)).
     */
    public static function shortcodeUnautop(string $text, array $tags): string
    {
        if (empty($tags)) {
            return $text;
        }

        $tagregexp = implode('|', array_map('preg_quote', $tags));
        $spaces = self::SPACES;

        $pattern =
            '/'
            . '<p>'                              // Opening paragraph.
            . '(?:' . $spaces . ')*+'            // Optional leading whitespace.
            . '('                                // 1: The shortcode.
            .     '\\['                          // Opening bracket.
            .     "($tagregexp)"                 // 2: Shortcode name.
            .     '(?![\\w-])'                   // Not followed by word character or hyphen.
                                                 // Unroll the loop: Inside the opening shortcode tag.
            .     '[^\\]\\/]*'                   // Not a closing bracket or forward slash.
            .     '(?:'
            .         '\\/(?!\\])'               // A forward slash not followed by a closing bracket.
            .         '[^\\]\\/]*'               // Not a closing bracket or forward slash.
            .     ')*?'
            .     '(?:'
            .         '\\/\\]'                   // Self closing tag and closing bracket.
            .     '|'
            .         '\\]'                      // Closing bracket.
            .         '(?:'                      // Unroll the loop: Optionally, anything between the opening and closing shortcode tags.
            .             '[^\\[]*+'             // Not an opening bracket.
            .             '(?:'
            .                 '\\[(?!\\/\\2\\])' // An opening bracket not followed by the closing shortcode tag.
            .                 '[^\\[]*+'         // Not an opening bracket.
            .             ')*+'
            .             '\\[\\/\\2\\]'         // Closing shortcode tag.
            .         ')?'
            .     ')'
            . ')'
            . '(?:' . $spaces . ')*+'            // Optional trailing whitespace.
            . '<\\/p>'                           // Closing paragraph.
            . '/';

        return preg_replace($pattern, '$1', $text);
    }

    // ------------------------------------------------------------------------------------------
    // convert_smilies
    // ------------------------------------------------------------------------------------------

    /**
     * convert_smilies() with use_smilies on. Smiley codes are replaced only in text, never inside tags or inside
     * <code>, <pre>, <style>, <script> or <textarea>, and only when the code stands alone between whitespace.
     *
     * translate_smiley() in WordPress 7.1.5 returns an emoji character for every smiley except one, and this
     * method returns the same character. The exception is ":mrgreen:", which WordPress maps to the image
     * wp-includes/images/smilies/mrgreen.png and renders as an <img class="wp-smiley">. WordPress's own table
     * gives no emoji for it, so this method leaves the text ":mrgreen:" unchanged rather than invent one.
     */
    public static function convertSmilies(string $text): string
    {
        $s = self::smiliesTable();
        $wp_smiliessearch = $s['search'];

        // HTML loop taken from texturize function, could possible be consolidated.
        $textarr = preg_split('/(<[^>]*>)/U', $text, -1, PREG_SPLIT_DELIM_CAPTURE); // Capture the tags as well as in between.

        if (false === $textarr) {
            // Return default text.
            return $text;
        }

        // Loop stuff.
        $stop = count($textarr);
        $output = '';

        // Ignore processing of specific tags.
        $tags_to_ignore = 'code|pre|style|script|textarea';
        $ignore_block_element = '';

        for ($i = 0; $i < $stop; $i++) {
            $content = $textarr[$i];

            // If we're in an ignore block, wait until we find its closing tag.
            if ('' === $ignore_block_element && preg_match('/^<(' . $tags_to_ignore . ')[^>]*>/', $content, $matches)) {
                $ignore_block_element = $matches[1];
            }

            // If it's not a tag and not in ignore block.
            if ('' === $ignore_block_element && strlen($content) > 0 && '<' !== $content[0]) {
                $content = preg_replace_callback($wp_smiliessearch, [self::class, 'translateSmiley'], $content);
            }

            // Did we exit ignore block?
            if ('' !== $ignore_block_element && '</' . $ignore_block_element . '>' === $content) {
                $ignore_block_element = '';
            }

            $output .= $content;
        }

        return $output;
    }

    /** translate_smiley(): one smiley code to its emoji; an image-backed smiley is left as typed (see convertSmilies()). */
    private static function translateSmiley(array $matches): string
    {
        if (0 === count($matches)) {
            return '';
        }

        $smiley = trim(reset($matches));
        $img = self::smiliesTable()['trans'][$smiley];

        $ext = preg_match('/\.([^.]+)$/', $img, $m) ? strtolower($m[1]) : false;
        $image_exts = ['jpg', 'jpeg', 'jpe', 'gif', 'png', 'webp', 'avif'];

        // Don't convert smilies that aren't images - they're probably emoji.
        if (!in_array($ext, $image_exts, true)) {
            return $img;
        }

        // WordPress outputs an <img> here and its table has no emoji for it: leave the text as it was.
        return $matches[0];
    }

    /** smilies_init(): the default $wpsmiliestrans table and the $wp_smiliessearch regular expression. */
    private static function smiliesTable(): array
    {
        if (self::$smilies !== null) {
            return self::$smilies;
        }

        $wpsmiliestrans = [
            ':mrgreen:' => 'mrgreen.png',
            ':neutral:' => "\xf0\x9f\x98\x90",
            ':twisted:' => "\xf0\x9f\x98\x88",
            ':arrow:'   => "\xe2\x9e\xa1",
            ':shock:'   => "\xf0\x9f\x98\xaf",
            ':smile:'   => "\xf0\x9f\x99\x82",
            ':???:'     => "\xf0\x9f\x98\x95",
            ':cool:'    => "\xf0\x9f\x98\x8e",
            ':evil:'    => "\xf0\x9f\x91\xbf",
            ':grin:'    => "\xf0\x9f\x98\x80",
            ':idea:'    => "\xf0\x9f\x92\xa1",
            ':oops:'    => "\xf0\x9f\x98\xb3",
            ':razz:'    => "\xf0\x9f\x98\x9b",
            ':roll:'    => "\xf0\x9f\x99\x84",
            ':wink:'    => "\xf0\x9f\x98\x89",
            ':cry:'     => "\xf0\x9f\x98\xa5",
            ':eek:'     => "\xf0\x9f\x98\xae",
            ':lol:'     => "\xf0\x9f\x98\x86",
            ':mad:'     => "\xf0\x9f\x98\xa1",
            ':sad:'     => "\xf0\x9f\x99\x81",
            '8-)'       => "\xf0\x9f\x98\x8e",
            '8-O'       => "\xf0\x9f\x98\xaf",
            ':-('       => "\xf0\x9f\x99\x81",
            ':-)'       => "\xf0\x9f\x99\x82",
            ':-?'       => "\xf0\x9f\x98\x95",
            ':-D'       => "\xf0\x9f\x98\x80",
            ':-P'       => "\xf0\x9f\x98\x9b",
            ':-o'       => "\xf0\x9f\x98\xae",
            ':-x'       => "\xf0\x9f\x98\xa1",
            ':-|'       => "\xf0\x9f\x98\x90",
            ';-)'       => "\xf0\x9f\x98\x89",
            // This one transformation breaks regular text with frequency.
            //     '8)' => "\xf0\x9f\x98\x8e",
            '8O'        => "\xf0\x9f\x98\xaf",
            ':('        => "\xf0\x9f\x99\x81",
            ':)'        => "\xf0\x9f\x99\x82",
            ':?'        => "\xf0\x9f\x98\x95",
            ':D'        => "\xf0\x9f\x98\x80",
            ':P'        => "\xf0\x9f\x98\x9b",
            ':o'        => "\xf0\x9f\x98\xae",
            ':x'        => "\xf0\x9f\x98\xa1",
            ':|'        => "\xf0\x9f\x98\x90",
            ';)'        => "\xf0\x9f\x98\x89",
            ':!:'       => "\xe2\x9d\x97",
            ':?:'       => "\xe2\x9d\x93",
        ];

        /*
         * NOTE: we sort the smilies in reverse key order. This is to make sure
         * we match the longest possible smilie (:???: vs :?) as the regular
         * expression used below is first-match
         */
        krsort($wpsmiliestrans);

        $spaces = self::SPACES;

        // Begin first "subpattern".
        $wp_smiliessearch = '/(?<=' . $spaces . '|^)';

        $subchar = '';
        foreach ($wpsmiliestrans as $smiley => $img) {
            $smiley = (string) $smiley;
            $firstchar = substr($smiley, 0, 1);
            $rest = substr($smiley, 1);

            // New subpattern?
            if ($firstchar !== $subchar) {
                if ('' !== $subchar) {
                    $wp_smiliessearch .= ')(?=' . $spaces . '|$)';  // End previous "subpattern".
                    $wp_smiliessearch .= '|(?<=' . $spaces . '|^)'; // Begin another "subpattern".
                }

                $subchar = $firstchar;
                $wp_smiliessearch .= preg_quote($firstchar, '/') . '(?:';
            } else {
                $wp_smiliessearch .= '|';
            }

            $wp_smiliessearch .= preg_quote($rest, '/');
        }

        $wp_smiliessearch .= ')(?=' . $spaces . '|$)/m';

        return self::$smilies = ['trans' => $wpsmiliestrans, 'search' => $wp_smiliessearch];
    }

    // ------------------------------------------------------------------------------------------
    // capital_P_dangit
    // ------------------------------------------------------------------------------------------

    /**
     * capital_P_dangit() as it runs on the_content (not the title branch): "Wordpress" becomes "WordPress"
     * after a space, an opening single or double curly quote, ">" or "(".
     */
    public static function capitalPDangit(string $text): string
    {
        $dblq = '&#8220;';
        return str_replace(
            [' Wordpress', '&#8216;Wordpress', $dblq . 'Wordpress', '>Wordpress', '(Wordpress'],
            [' WordPress', '&#8216;WordPress', $dblq . 'WordPress', '>WordPress', '(WordPress'],
            $text
        );
    }
}
