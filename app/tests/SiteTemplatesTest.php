<?php

namespace App\Tests;

use App\Models\HomeSlide;
use App\Models\Race;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Pages\HomePage;
use App\Pages\RaceListPage;
use Page;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\LinkField\Models\SiteTreeLink;

/**
 * The page types built to match the old WordPress theme: the race list (grouping, past races hidden,
 * dates), the home slider, the page shell (menu, title bar, footer lists), and that the site has no search.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit
 */
class SiteTemplatesTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    // --- Races ---------------------------------------------------------------------------------------

    /**
     * A winter date must come back as it went in. Under America/Edmonton it was saved a day early (PHP and
     * its ICU library disagreed about Alberta's clocks), which is why app/_config.php pins UTC.
     */
    public function testAWinterRaceDateIsStoredAsTyped(): void
    {
        $this->assertSame('UTC', date_default_timezone_get());
        $race = $this->makeRace($this->makeRaceList(), 'December race', '2026-12-01', '2026-12-12');
        $reloaded = Race::get()->byID($race->ID);
        $this->assertSame('2026-12-01', (string) $reloaded->StartDate);
        $this->assertSame('2026-12-12', (string) $reloaded->EndDate);
    }

    public function testPastRacesAreHiddenAndTheRestGroupedByYearAndMonth(): void
    {
        $page = $this->makeRaceList();
        $this->makeRace($page, 'Over', '2026-11-08');
        $this->makeRace($page, 'Last day today', '2026-11-28', '2026-11-30');
        $this->makeRace($page, 'Tomorrow', '2026-12-01');
        $this->makeRace($page, 'Earlier that day list order', '2027-02-14');
        $this->makeRace($page, 'Late February', '2027-02-28');
        $this->makeRace($page, 'Summer', '2027-07-10', '2027-07-11');

        $seen = [];
        foreach ($page->RaceSchedule('2026-11-30') as $year) {
            foreach ($year->Months as $month) {
                $seen[$year->Year][$month->Month] = $month->Races->column('Title');
            }
        }
        $this->assertSame([
            '2026' => ['November' => ['Last day today'], 'December' => ['Tomorrow']],
            '2027' => ['February' => ['Earlier that day list order', 'Late February'], 'July' => ['Summer']],
        ], $seen);

        // The day after its last day a race is gone, and so is a month or year left with nothing in it.
        $years = $page->RaceSchedule('2026-12-02')->column('Year');
        $this->assertSame(['2027'], $years);
        $this->assertSame(0, $page->RaceSchedule('2028-01-01')->count());
    }

    public function testRaceDateLineAndLink(): void
    {
        $page = $this->makeRaceList();
        $this->assertSame('November 8, 2026', $this->makeRace($page, 'One day', '2026-11-08')->DateLine());
        $this->assertSame('December 1–12, 2026', $this->makeRace($page, 'Same month', '2026-12-01', '2026-12-12')->DateLine());
        $this->assertSame('June 30 – July 2, 2027', $this->makeRace($page, 'Two months', '2027-06-30', '2027-07-02')->DateLine());
        $own = $this->makeRace($page, 'Own words', '2027-01-01', '2027-01-31', ['DateText' => 'Every Saturday']);
        $this->assertSame('Every Saturday', $own->DateLine());
        $this->assertSame('Distances', $own->DetailsLabelOrDefault());

        $own->LinkURL = 'https://www.parkrun.ca/';
        $this->assertSame('https://www.parkrun.ca/', $own->SafeLinkURL());
        $own->LinkURL = 'javascript:alert(1)';
        $this->assertNull($own->SafeLinkURL());
        $this->expectException(ValidationException::class);
        $own->write();
    }

    public function testRaceListPageShowsUpcomingRacesOnly(): void
    {
        $page = $this->makeRaceList();
        $this->makeRace($page, 'Long Gone Classic', '2020-05-01');
        $this->makeRace($page, 'Far Future Triathlon', '2099-08-15', null, [
            'RaceType' => 'Triathlon', 'Details' => 'Sprint / Olympic', 'Location' => 'Calgary, AB',
            'Organizer' => 'Somebody', 'LinkURL' => 'https://example.org/race',
        ]);
        $body = $this->get('/race-listings/')->getBody();
        $this->assertStringContainsString('2099 Race Schedule', $body);
        $this->assertStringContainsString('<h3 class="race-month">August</h3>', $body);
        $this->assertStringContainsString('<strong>Far Future Triathlon</strong>', $body);
        $this->assertStringContainsString('<strong>Date:</strong> August 15, 2099', $body);
        $this->assertStringContainsString('<strong>Distances:</strong> Sprint / Olympic', $body);
        $this->assertStringContainsString('<a href="https://example.org/race">Race Link</a>', $body);
        $this->assertStringNotContainsString('Long Gone Classic', $body);
        $this->assertSame(1, substr_count($body, '<h1'), 'one h1: the title bar');
    }

    // --- Home page and shell ---------------------------------------------------------------------------

    public function testHomePageSliderAndMenu(): void
    {
        $home = HomePage::create(['Title' => 'Home', 'URLSegment' => 'home']);
        $home->write();
        $about = $this->makePage('About', 'about');
        $child = $this->makePage('Coach Mary', 'coach-mary', $about->ID);
        $hidden = $this->makePage('Not in the menu', 'not-in-the-menu', 0, ['ShowInTopMenu' => 0]);

        $link = SiteTreeLink::create(['PageID' => $about->ID, 'LinkText' => 'About LYNX Triathlon']);
        $link->write();
        // No photo: the slider leaves a slide without one out, as the old theme did.
        HomeSlide::create(['HomePageID' => $home->ID, 'Title' => 'No photo', 'LinkID' => $link->ID, 'Sort' => 1])->write();
        $home->publishRecursive();

        $this->assertTrue((bool) $home->FullWidth, 'the home page is full width by default');
        $this->assertSame(0, $home->SliderSlides()->count());

        $body = $this->get('/')->getBody();
        $this->assertStringContainsString('<body class="home page nx-wide onecol-blog nx-no-search nx-full-width">', $body);
        $this->assertStringNotContainsString('id="da-slider"', $body, 'no slider without a slide that has a photo');
        $this->assertSame(1, substr_count($body, '<h1'), 'one h1 on the home page: the site title');
        $this->assertMatchesRegularExpression('#<li class="page_item page_item_has_children"><a href="/about/">About</a>#', $body);
        $this->assertStringContainsString('<ul class="children">', $body);
        $this->assertStringContainsString('href="/about/coach-mary/"', $body);
        $this->assertStringNotContainsString('Not in the menu', $body);

        $inner = $this->get('/about/coach-mary/')->getBody();
        $this->assertStringContainsString('<body class="page nx-wide onecol-blog nx-no-search">', $inner);
        $this->assertStringContainsString('<h1 class="entry-title">Coach Mary</h1>', $inner);
        $this->assertStringContainsString('current_page_ancestor', $inner);
        $this->assertSame(1, substr_count($inner, '<h1'), 'one h1 on an inner page: the title bar');
    }

    public function testBlogListAndFooterLists(): void
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog', 'HeroTitle' => 'Welcome to the LYNX Triathlon Blog']);
        $blog->write();
        $blog->publishRecursive();
        $words = implode(' ', array_map(fn ($i) => "word{$i}", range(1, 40)));
        // 05:30 UTC on 1 Dec 2025 is 22:30 on 30 Nov in Edmonton: the list must print the Edmonton date.
        $post = CustomBlogPost::create(['ParentID' => $blog->ID, 'Title' => 'Late evening post', 'Content' => "<p>{$words}</p>"]);
        $post->applyWordPressSlug('late-evening-post');
        $post->PublishDate = '2025-12-01 05:30:00';
        $post->write();
        $post->publishRecursive();

        $this->assertSame('2025-11-30', $post->LocalPublishDate()->Format('y-MM-dd'));
        $this->assertTrue($post->ExcerptTruncated());
        $this->assertSame(32, count(explode(' ', $post->ExcerptWords())));

        $body = $this->get('/blog/')->getBody();
        $this->assertStringContainsString('<h1 class="entry-title">Welcome to the LYNX Triathlon Blog</h1>', $body);
        $this->assertStringContainsString('<span class="pdate">30</span><span class="pmonth">Nov/25</span>', $body);
        $this->assertStringContainsString('November 30, 2025</time>', $body);
        $this->assertStringContainsString('word32<a class="moretag" href="/2025/11/30/late-evening-post/">Read More...</a>', $body);
        $this->assertStringNotContainsString('word33', $body);
        // Footer lists, on every page.
        $this->assertStringContainsString('<h3 class="widget-title">Recent Posts</h3>', $body);
        $this->assertMatchesRegularExpression('#<li><a href="/blog/archive/2025/11/">November 2025</a></li>#', $body);
        $this->assertSame(1, substr_count($body, '<h1'));
    }

    // --- No search ---------------------------------------------------------------------------------------

    /**
     * The site has no search (Dave, 2026-12-02: "It's the safest bet"). No page carries a search box, /search/
     * and anything under it go to the home page, and WordPress's /?s=term is the home page itself.
     */
    public function testThereIsNoSearch(): void
    {
        $home = HomePage::create(['Title' => 'Home', 'URLSegment' => 'home']);
        $home->write();
        $home->publishRecursive();
        $this->makePage('Swim Services', 'swim-services', 0, ['Content' => '<p>Private lessons.</p>']);
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();

        foreach (['/', '/swim-services/', '/blog/'] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $body = $response->getBody();
            $this->assertStringNotContainsString('search-form', $body, "no search box on {$url}");
            $this->assertStringNotContainsString('name="s"', $body, $url);
            $this->assertStringNotContainsString('topsearch', $body, $url);
            $this->assertStringNotContainsString('/search/', $body, $url);
            $this->assertStringContainsString('nx-no-search', $body, $url);
        }
        // The blog with no posts: the old theme's text, without its search sentence.
        $empty = $this->get('/blog/')->getBody();
        $this->assertStringContainsString('<p>It seems we can&rsquo;t find what you&rsquo;re looking for.</p>', $empty);
        $this->assertStringNotContainsString('searching', $empty);

        foreach (['/search/', '/search/?s=swim', '/search/swim/', '/search/?s=%25'] as $url) {
            $response = $this->get($url);
            $this->assertSame(301, $response->getStatusCode(), $url);
            $location = (string) $response->getHeader('Location');
            $this->assertMatchesRegularExpression('#^https?://[^/]+/$#', $location, "{$url} goes to the home page, term dropped");
        }

        $old = $this->get('/?s=swim');
        $this->assertSame(200, $old->getStatusCode(), 'WordPress\'s /?s=term is just the home page');
        $this->assertStringContainsString('<body class="home page', $old->getBody());
        $this->assertStringNotContainsString('s=swim', $old->getBody(), 'the term is not printed anywhere');
        $this->assertStringNotContainsString('Search Results', $old->getBody());
    }

    // --- helpers -----------------------------------------------------------------------------------------

    private function makePage(string $title, string $segment, int $parentId = 0, array $extra = []): Page
    {
        $page = Page::create(array_merge(['Title' => $title, 'URLSegment' => $segment, 'ParentID' => $parentId], $extra));
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    private function makeRaceList(): RaceListPage
    {
        $page = RaceListPage::create(['Title' => 'Race Listings', 'URLSegment' => 'race-listings']);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    private function makeRace(RaceListPage $page, string $title, string $start, ?string $end = null, array $extra = []): Race
    {
        $race = Race::create(array_merge(['PageID' => $page->ID, 'Title' => $title, 'StartDate' => $start, 'EndDate' => $end], $extra));
        $race->write();
        return $race;
    }
}
