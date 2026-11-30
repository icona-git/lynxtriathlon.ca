<?php

namespace App\Import;

use App\Models\Race;
use DateTimeImmutable;

/**
 * Reads the old WordPress "Race Listings" page and turns it into one plain array per race.
 *
 * What the page looked like: hand-typed Classic Editor HTML. An intro (an image, some &nbsp; spacer
 * paragraphs and one sentence), then a year heading (<h1>2026 Race Schedule</h1>), month headings
 * (<h2>, often with a coloured span), and under each month one block per race: a bold name line, then
 * lines "Date:", "Type:", "Distances:" (or "Distance:" / "Details:"), "Location:", "Organizer:" and a
 * link, usually "Race Link". The typing was never consistent: <b> and <strong>, the colon inside or
 * outside the bold, <span style="font-weight: 400;"> wrappers, <em> or <i> around the link, <hr />
 * after some months, and a closing sentence at the very end (returned as "outro"). The line breaks in the source matter,
 * because that is all that separates one line of a race from the next.
 *
 * What the parser does: it keeps everything before the first year heading as the intro (raw HTML,
 * trailing whitespace trimmed), then flattens the rest to lines of plain text (tags stripped, entities
 * decoded, non-breaking spaces made normal, whitespace collapsed) while remembering each link's address.
 * A block of lines between blank lines or headings is a race when it holds at least one "Label:" line;
 * its first line is the name. Wording is kept exactly as the page has it, including en dashes, curly
 * apostrophes and ?utm_source=... in addresses.
 *
 * Dates: start and end are Y-m-d, end is null for a one-day race, and the year comes from the date
 * line or else from the year heading above it. A date line that is not a date ("Every Saturday",
 * "Late July, date TBC", "September 2027") gets the first and last day of the month heading it sits
 * under. A recurring race listed under several months is one record per month; nothing is merged.
 * dateText is empty when the page's wording is what Race::DateLine() would print for those dates
 * (an unsaved Race is built in memory to ask it; nothing is written), otherwise it is the page's own
 * wording (for example "February 14", because the automatic line would add the year).
 *
 * Nothing is dropped silently. Whatever cannot be read with confidence goes into "warnings" with the
 * race name and the problem, and the race is still returned with what could be read: no date, no name,
 * a second link, an unknown line or a duplicate label, a date that disagrees with its month or year
 * heading. Text that is neither intro nor race (a stray sentence between races) is also a warning.
 * A race with no link is normal and gets empty linkUrl and linkText without a warning.
 *
 * How a person re-checks it: run RaceListingParserTest (it parses the saved copy of the page in
 * app/tests/fixtures and asserts the race count, the exact warnings and six races read by hand), or call
 * RaceListingParser::parse() on the page HTML and read the warnings list first, then compare a few
 * races with the live page.
 */
final class RaceListingParser
{
    private const MONTHS = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];

    private const LABEL_PATTERN = '/^(Date|Type|Distances|Distance|Details|Location|Organizer)\s*:\s*(.*)$/iu';

    private const MARK_HEADING = "\x01";
    private const MARK_LINK_START = "\x02";
    private const MARK_LINK_MID = "\x03";
    private const MARK_LINK_END = "\x04";

    /**
     * @return array{
     *   intro: string,
     *   races: list<array{title: string, start: string, end: ?string, dateText: string, type: string,
     *                     detailsLabel: string, details: string, location: string, organizer: string,
     *                     linkUrl: string, linkText: string}>,
     *   outro: string,      // the closing paragraph after the last race, raw HTML, or ''
     *   warnings: list<string>,
     * }
     */
    public static function parse(string $html): array
    {
        $html = str_replace(["\r\n", "\r"], "\n", $html);
        $warnings = [];
        $races = [];

        $offset = self::firstYearHeadingOffset($html);
        if ($offset === null) {
            $warnings[] = 'No year heading (for example "2026 Race Schedule") found: no races were read.';
            return ['intro' => rtrim($html), 'races' => [], 'outro' => '', 'warnings' => $warnings];
        }
        $intro = rtrim(substr($html, 0, $offset));
        [$body, $outro] = self::splitOutro(rtrim(substr($html, $offset)));

        $lines = self::flatten($body);
        $year = null;
        $month = null;
        $block = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, self::MARK_HEADING)) {
                self::finishBlock($block, $year, $month, $races, $warnings);
                $block = [];
                $kind = $line[1];
                $text = substr($line, 2);
                if ($kind === '1') {
                    $year = preg_match('/\b(\d{4})\b/', $text, $m) ? (int) $m[1] : null;
                    $month = null;
                    if ($year === null) {
                        $warnings[] = 'Year heading without a year: "' . $text . '".';
                    }
                } else {
                    $month = self::monthIn($text);
                    if ($month === null) {
                        $warnings[] = 'Month heading not recognised: "' . $text . '".';
                    }
                }
                continue;
            }
            if (self::visible($line) === '') {
                self::finishBlock($block, $year, $month, $races, $warnings);
                $block = [];
                continue;
            }
            $block[] = $line;
        }
        self::finishBlock($block, $year, $month, $races, $warnings);

        return ['intro' => $intro, 'races' => $races, 'outro' => $outro, 'warnings' => $warnings];
    }

    /**
     * The page ends with a closing sentence after the last race ("If you notice a race missing ... contact
     * form here."). The last paragraph is that closing text, kept as raw HTML, when it holds no label line
     * and no heading. Returns [the HTML before it, the closing HTML or ''].
     *
     * @return array{0: string, 1: string}
     */
    private static function splitOutro(string $body): array
    {
        $cut = strrpos($body, "\n\n");
        if ($cut === false) {
            return [$body, ''];
        }
        $tail = trim(substr($body, $cut + 2));
        if ($tail === '' || preg_match('/<h[1-6][\s>]/i', $tail)) {
            return [$body, ''];
        }
        foreach (self::flatten($tail) as $line) {
            if (preg_match(self::LABEL_PATTERN, self::visible($line))) {
                return [$body, ''];
            }
        }
        return [substr($body, 0, $cut), $tail];
    }

    /** Position of the first <h1> whose text holds a four-digit year, or null. */
    private static function firstYearHeadingOffset(string $html): ?int
    {
        if (!preg_match_all('#<h1\b[^>]*>(.*?)</h1>#is', $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return null;
        }
        foreach ($found as $match) {
            if (preg_match('/\b\d{4}\b/', self::plain($match[1][0]))) {
                return $match[0][1];
            }
        }
        return null;
    }

    /**
     * The page below the intro as lines of plain text. Year and month headings become one line each,
     * starting with MARK_HEADING and "1" or "2"; a link becomes MARK_LINK_START url MARK_LINK_MID text MARK_LINK_END.
     *
     * @return list<string>
     */
    private static function flatten(string $html): array
    {
        $html = (string) preg_replace_callback(
            '#<h([12])\b[^>]*>(.*?)</h\1>#is',
            static fn(array $m): string => "\n" . self::MARK_HEADING . $m[1] . self::plain($m[2]) . "\n",
            $html
        );
        $html = (string) preg_replace_callback(
            '#<a\b[^>]*?\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')[^>]*>(.*?)</a>#is',
            static fn(array $m): string => self::MARK_LINK_START . ($m[1] !== '' ? $m[1] : ($m[2] ?? ''))
                . self::MARK_LINK_MID . $m[3] . self::MARK_LINK_END,
            $html
        );
        $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = (string) preg_replace('#<[^>]*>#', '', $html);
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = [];
        foreach (explode("\n", $html) as $line) {
            $lines[] = self::squash($line);
        }
        return $lines;
    }

    /** Tags stripped, entities decoded, spaces normalised. */
    private static function plain(string $html): string
    {
        return self::squash(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    /** The line as a reader sees it: link markers replaced by the link text. */
    private static function visible(string $line): string
    {
        $line = (string) preg_replace_callback(
            '/\x02[^\x03]*\x03(.*?)\x04/su',
            static fn(array $m): string => self::squash($m[1]),
            $line
        );
        return self::squash($line);
    }

    private static function monthIn(string $text): ?int
    {
        foreach (self::MONTHS as $name => $number) {
            if (preg_match('/\b' . $name . '\b/i', $text)) {
                return $number;
            }
        }
        return null;
    }

    /**
     * @param list<string> $block
     * @param list<array<string, mixed>> $races
     * @param list<string> $warnings
     */
    private static function finishBlock(array $block, ?int $year, ?int $month, array &$races, array &$warnings): void
    {
        if ($block === []) {
            return;
        }
        $texts = array_map(self::visible(...), $block);
        $hasLabel = false;
        foreach ($texts as $text) {
            if (preg_match(self::LABEL_PATTERN, $text)) {
                $hasLabel = true;
                break;
            }
        }
        if (!$hasLabel) {
            $warnings[] = 'Stray text (neither intro nor a race): "' . implode(' ', $texts) . '".';
            return;
        }

        $race = [
            'title' => '', 'start' => '', 'end' => null, 'dateText' => '', 'type' => '',
            'detailsLabel' => '', 'details' => '', 'location' => '', 'organizer' => '',
            'linkUrl' => '', 'linkText' => '',
        ];
        $found = [];
        $links = [];
        $dateRaw = null;
        $problems = [];

        foreach ($block as $i => $line) {
            $text = $texts[$i];
            if (preg_match_all('/\x02([^\x03]*)\x03(.*?)\x04/su', $line, $m, PREG_SET_ORDER)) {
                foreach ($m as $link) {
                    $links[] = [html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::squash($link[2])];
                }
                if (self::squash((string) preg_replace('/\x02[^\x04]*\x04/su', '', $line)) === '') {
                    continue;
                }
            }
            if (preg_match(self::LABEL_PATTERN, $text, $m)) {
                $key = strtolower($m[1]);
                if (in_array($key, ['distances', 'distance', 'details'], true)) {
                    $slot = 'details';
                    $race['detailsLabel'] = $race['detailsLabel'] !== '' ? $race['detailsLabel'] : $m[1];
                } else {
                    $slot = $key;
                }
                if (isset($found[$slot])) {
                    $problems[] = 'a second "' . $m[1] . ':" line was ignored (' . $m[2] . ')';
                    continue;
                }
                $found[$slot] = true;
                if ($slot === 'date') {
                    $dateRaw = $m[2];
                } else {
                    $race[match ($slot) {
                        'type' => 'type', 'details' => 'details', 'location' => 'location', default => 'organizer',
                    }] = $m[2];
                }
                continue;
            }
            if ($i === 0) {
                $race['title'] = $text;
                continue;
            }
            $problems[] = 'unrecognised line "' . $text . '"';
        }

        if ($race['title'] === '') {
            $problems[] = 'no race name (the block starts with a label)';
        }
        if (count($links) > 1) {
            $problems[] = 'more than one link (' . implode(', ', array_column($links, 0)) . '); the first was used';
        }
        if ($links !== []) {
            [$race['linkUrl'], $race['linkText']] = $links[0];
            if (!preg_match('#^https?://#i', $race['linkUrl'])) {
                $problems[] = 'the link address does not start with http:// or https:// (' . $race['linkUrl'] . ')';
            }
        }

        self::applyDate($race, $dateRaw, $year, $month, $problems);

        foreach ($problems as $problem) {
            $warnings[] = 'Race "' . $race['title'] . '": ' . $problem . '.';
        }
        $races[] = $race;
    }

    /**
     * @param array<string, mixed> $race
     * @param list<string> $problems
     */
    private static function applyDate(array &$race, ?string $raw, ?int $year, ?int $month, array &$problems): void
    {
        if ($raw === null || $raw === '') {
            $problems[] = 'no date line';
            return;
        }
        $parsed = self::parseDate($raw, $year);
        if ($parsed === 'invalid') {
            $problems[] = 'the date "' . $raw . '" looks like a date but is not a real one';
            return;
        }
        if ($parsed === null) {
            // Not a date ("Every Saturday", "Late July, date TBC"): the whole month it is listed under.
            if ($year === null || $month === null) {
                $problems[] = 'the date "' . $raw . '" is not a date and there is no year and month heading above it';
                return;
            }
            $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
            $race['start'] = $first->format('Y-m-d');
            $race['end'] = $first->format('Y-m-t');
            $race['dateText'] = $raw;
            return;
        }

        [$start, $end, $explicitYear] = $parsed;
        $race['start'] = $start;
        $race['end'] = $end;
        if ($end !== null && $end < $start) {
            $problems[] = 'the date "' . $raw . '" ends before it starts';
        }
        if ($month !== null && (int) substr($start, 5, 2) !== $month) {
            $problems[] = 'the date "' . $raw . '" is listed under the month heading ' . ucfirst(array_search($month, self::MONTHS, true) ?: '');
        }
        if ($explicitYear && $year !== null && (int) substr($start, 0, 4) !== $year) {
            $problems[] = 'the date "' . $raw . '" is listed under the year heading ' . $year;
        }
        $race['dateText'] = $raw === self::automaticDateLine($start, $end) ? '' : $raw;
    }

    /**
     * @return array{0: string, 1: ?string, 2: bool}|'invalid'|null [start, end, date line carried a year]; null when not a date
     */
    private static function parseDate(string $raw, ?int $headingYear): array|string|null
    {
        $month = implode('|', array_keys(self::MONTHS));
        $dash = '\s*[–—-]\s*';
        $sy = null;
        $ey = null;
        if (preg_match("/^($month)\\s+(\\d{1,2})(?:,\\s*(\\d{4}))?\$/iu", $raw, $m)) {
            $sm = $em = self::MONTHS[strtolower($m[1])];
            $sd = $ed = (int) $m[2];
            $sy = $ey = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
        } elseif (preg_match("/^($month)\\s+(\\d{1,2}){$dash}(\\d{1,2})(?:,\\s*(\\d{4}))?\$/iu", $raw, $m)) {
            $sm = $em = self::MONTHS[strtolower($m[1])];
            $sd = (int) $m[2];
            $ed = (int) $m[3];
            $sy = $ey = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : null;
        } elseif (preg_match("/^($month)\\s+(\\d{1,2})(?:,\\s*(\\d{4}))?{$dash}($month)\\s+(\\d{1,2})(?:,\\s*(\\d{4}))?\$/iu", $raw, $m)) {
            $sm = self::MONTHS[strtolower($m[1])];
            $sd = (int) $m[2];
            $sy = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
            $em = self::MONTHS[strtolower($m[4])];
            $ed = (int) $m[5];
            $ey = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : null;
        } else {
            return null;
        }

        $explicit = $sy !== null || $ey !== null;
        if ($sy === null && $ey === null) {
            $sy = $headingYear;
            $ey = $headingYear !== null && $em < $sm ? $headingYear + 1 : $headingYear;
        } elseif ($sy === null) {
            $sy = $em < $sm ? $ey - 1 : $ey;
        } elseif ($ey === null) {
            $ey = $em < $sm ? $sy + 1 : $sy;
        }
        if ($sy === null || $ey === null || !checkdate($sm, $sd, $sy) || !checkdate($em, $ed, $ey)) {
            return 'invalid';
        }
        $start = sprintf('%04d-%02d-%02d', $sy, $sm, $sd);
        $end = sprintf('%04d-%02d-%02d', $ey, $em, $ed);
        return [$start, $end === $start ? null : $end, $explicit];
    }

    /** What the new site prints by itself for these dates, asked of an unsaved Race (never written). */
    private static function automaticDateLine(string $start, ?string $end): string
    {
        $race = Race::create();
        $race->StartDate = $start;
        $race->EndDate = $end;
        return $race->DateLine();
    }
}
