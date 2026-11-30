<?php

namespace App\Tests;

use App\Import\RaceListingParser;
use SilverStripe\Dev\SapphireTest;

/**
 * Checks the parser against the saved copy of the old WordPress Race Listings page (taken 2026-11-30)
 * and against a few small invented snippets for the odd typing the page has.
 *
 * If the fixture ever changes, the race count and the warnings list below are the two things to
 * re-check by eye against the page.
 */
class RaceListingParserTest extends SapphireTest
{
    private const FIXTURE = '/fixtures/wp-race-listings-2026-11-30.html';

    /** @return array{intro: string, races: list<array<string, mixed>>, warnings: list<string>} */
    private function fixture(): array
    {
        return RaceListingParser::parse((string) file_get_contents(__DIR__ . self::FIXTURE));
    }

    /** @param list<array<string, mixed>> $races */
    private function race(array $races, string $title, string $start): array
    {
        foreach ($races as $race) {
            if ($race['title'] === $title && $race['start'] === $start) {
                return $race;
            }
        }
        $this->fail('No race "' . $title . '" starting ' . $start);
    }

    public function testRaceCountAndWarnings(): void
    {
        $result = $this->fixture();
        // 2 races under 2026 (November, December) and 65 under 2027; the Nose Hill Park Run appears once per month.
        $this->assertCount(67, $result['races']);
        // Every block is a race; the closing "missing race" sentence is kept as the page's closing text.
        $this->assertSame([], $result['warnings']);
        $this->assertSame(
            '**If you notice a race missing from the list please fill out the contact form <a href="https://lynxtriathlon.ca/contact-us/">here</a>.',
            $result['outro']
        );
    }

    public function testSixReferenceRaces(): void
    {
        $races = $this->fixture()['races'];
        $expected = [
            ['Cochrane Wild Rose Women’s Indoor Fall Triathlon', '2026-11-08', null, '', 'Indoor Triathlon', 'Details',
                '10 min swim | 20 min spin | 15 min run', 'Cochrane, AB', 'RNR Premier Events',
                'https://www.wildrosewomensevents.com/fall-indoor-triathlon', 'Race Link'],
            ['12 Days of Christmas (Virtual)', '2026-12-01', '2026-12-12', '', 'Virtual Running Challenge', 'Distance',
                '12 km total', 'Calgary, AB', 'Dynamic Race Events', 'https://runyyc.ca/races/12ks-of-christmas/', 'Race Link'],
            ['Nose Hill Park Run', '2027-01-01', '2027-01-31', 'Every Saturday', 'Trail Running', 'Distances',
                '5 km', 'Calgary, AB', 'Park Run', 'https://www.parkrun.ca/', 'Race Link'],
            ['Edmonton Wild Rose Women’s Indoor Triathlon', '2027-02-14', null, 'February 14', 'Indoor Triathlon', 'Distances',
                '15 min swim / 15 min bike / 15 min run', 'Edmonton, AB', 'Wild Rose events',
                'https://rnrpremierevents.com/?utm_source=chatgpt.com', 'Race Link'],
            ['Cochrane Wild Rose Women’s Indoor Triathlon', '2027-02-28', null, 'February 28', 'Indoor Triathlon', 'Distances',
                '15 min swim / 15 min bike / 15 min run', 'Cochrane, AB', 'Wild Rose events',
                'https://rnrpremierevents.com/?utm_source=chatgpt.com', 'Race Link'],
            // The page says "July 10–11" with no year, the automatic line would be "July 10–11, 2027", so dateText keeps the page's wording.
            ['Sinister 7 Ultra', '2027-07-10', '2027-07-11', 'July 10–11', 'Ultra Trail Running', 'Distances',
                'Half marathon / 50 km / 50-mile / 100-mile / 100-mile relay', 'Crowsnest Pass, AB', 'Sinister Sports',
                'https://canadiandeathrace.com/?utm_source=chatgpt.com', 'Race Link'],
        ];
        foreach ($expected as [$title, $start, $end, $dateText, $type, $label, $details, $location, $organizer, $url, $linkText]) {
            $this->assertSame([
                'title' => $title, 'start' => $start, 'end' => $end, 'dateText' => $dateText, 'type' => $type,
                'detailsLabel' => $label, 'details' => $details, 'location' => $location, 'organizer' => $organizer,
                'linkUrl' => $url, 'linkText' => $linkText,
            ], $this->race($races, $title, $start), $title);
        }
    }

    public function testEveryRaceIsComplete(): void
    {
        $result = $this->fixture();
        foreach ($result['races'] as $race) {
            $name = $race['title'] . ' ' . $race['start'];
            $this->assertNotSame('', $race['title'], $name);
            $this->assertNotSame('', $race['start'], $name);
            $this->assertNotSame('', $race['type'], $name);
            $this->assertNotSame('', $race['location'], $name);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $race['start'], $name);
            if ($race['end'] !== null) {
                $this->assertLessThanOrEqual($race['end'], $race['start'], $name);
            }
            if ($race['linkUrl'] !== '') {
                $this->assertMatchesRegularExpression('#^https?://#', $race['linkUrl'], $name);
            }
            $this->assertStringNotContainsString("\u{A0}", $race['title'] . $race['details'] . $race['location'], $name);
            $this->assertDoesNotMatchRegularExpression('/<|&nbsp;|&amp;/', $race['title'] . $race['details'] . $race['dateText'], $name);
        }
    }

    public function testNotDatesAndRecurringRaces(): void
    {
        $races = $this->fixture()['races'];
        $this->assertSame(
            ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-09-01', '2027-10-01', '2027-11-01', '2027-12-01'],
            array_values(array_map(
                static fn(array $r): string => $r['start'],
                array_filter($races, static fn(array $r): bool => $r['title'] === 'Nose Hill Park Run')
            ))
        );
        $tbc = $this->race($races, 'IRONMAN 70.3 Calgary', '2027-07-01');
        $this->assertSame('2027-07-31', $tbc['end']);
        $this->assertSame('Late July, date TBC', $tbc['dateText']);
        $ogopogo = $this->race($races, 'Ogopogo Extreme', '2027-09-01');
        $this->assertSame('September 2027', $ogopogo['dateText']);
        $this->assertSame('Distance', $ogopogo['detailsLabel']);
        $death = $this->race($races, 'Canadian Death Race', '2027-07-31');
        $this->assertSame('2027-08-01', $death['end']);
        $this->assertSame('July 31–August 1', $death['dateText']);
    }

    public function testIntro(): void
    {
        $intro = $this->fixture()['intro'];
        $this->assertStringContainsString('At LYNX we celebrate all athletes', $intro);
        $this->assertStringContainsString('<img class="alignleft wp-image-5272"', $intro);
        $this->assertStringNotContainsString('Race Schedule', $intro);
        $this->assertDoesNotMatchRegularExpression('/\s$/', $intro);
        $this->assertDoesNotMatchRegularExpression('/<h1/i', $intro);
    }

    public function testOddTypingInASmallSnippet(): void
    {
        $html = "<p>Welcome</p>\n\n<h1>2027 Race Schedule</h1>\n<h2>June</h2>\n"
            . "<strong>Alpha Run</strong>\n<strong>Date</strong>: June 30 – July 2, 2027\n<b>Type:</b> Running\n"
            . "<b>Distances</b>: 5 km\n<strong>Location:</strong> Calgary, AB\n<strong>Organizer:</strong> Someone\n\n"
            . "<b>Beta&nbsp;Swim</b><b>\n</b><b>Date:</b><span style=\"font-weight: 400;\"> June 12</span><span>\n</span>"
            . "<b>Type:</b><span> Swimming</span><span>\n</span><b>Details:</b><span> 1 km</span><span>\n</span>"
            . "<b>Location:</b><span> Banff, AB</span><span>\n</span><b>Organizer:</b><span> Club</span><span>\n</span>"
            . "<em><a href=\"https://example.com/swim?a=1&amp;b=2\"><span>Race Link</span></a></em>\n";
        $result = RaceListingParser::parse($html);

        $this->assertSame('<p>Welcome</p>', $result['intro']);
        // A race with no link is normal: empty strings, no warning.
        $this->assertSame([], $result['warnings']);
        $this->assertSame([
            'title' => 'Alpha Run', 'start' => '2027-06-30', 'end' => '2027-07-02', 'dateText' => '',
            'type' => 'Running', 'detailsLabel' => 'Distances', 'details' => '5 km', 'location' => 'Calgary, AB',
            'organizer' => 'Someone', 'linkUrl' => '', 'linkText' => '',
        ], $result['races'][0]);
        $this->assertSame([
            'title' => 'Beta Swim', 'start' => '2027-06-12', 'end' => null, 'dateText' => 'June 12',
            'type' => 'Swimming', 'detailsLabel' => 'Details', 'details' => '1 km', 'location' => 'Banff, AB',
            'organizer' => 'Club', 'linkUrl' => 'https://example.com/swim?a=1&b=2', 'linkText' => 'Race Link',
        ], $result['races'][1]);
    }

    public function testProblemsAreWarnedNotDropped(): void
    {
        $html = "<h1>2027 Race Schedule</h1>\n<h2>May</h2>\n"
            . "<strong>No Date Run</strong>\n<strong>Type:</strong> Running\n<a href=\"https://a.example/\">Race Link</a>\n"
            . "<a href=\"https://b.example/\">Second</a>\n\n"
            . "Some stray sentence.\n\n"
            . "<h2>June</h2>\n<strong>Last Run</strong>\n<strong>Date:</strong> June 5, 2027\n\n"
            . "Closing words.\n";
        $result = RaceListingParser::parse($html);

        $this->assertCount(2, $result['races']);
        $this->assertSame('No Date Run', $result['races'][0]['title']);
        $this->assertSame('Closing words.', $result['outro']);
        $this->assertSame('', $result['races'][0]['start']);
        $this->assertSame('https://a.example/', $result['races'][0]['linkUrl']);
        $this->assertSame([
            'Race "No Date Run": more than one link (https://a.example/, https://b.example/); the first was used.',
            'Race "No Date Run": no date line.',
            'Stray text (neither intro nor a race): "Some stray sentence.".',
        ], $result['warnings']);
    }
}
