<?php

namespace App\Tests;

use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Tasks\ImportWordPressTask;
use App\Tasks\SeedDevBlogPostsTask;
use Page;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Blog posts answer at their WordPress address, /YYYY/MM/DD/slug/, with no redirect, and $Link prints that
 * address everywhere (ICONA ruling, 2026-11-30). Runs in UTC (SapphireTest sets it), so every date here
 * also proves the America/Edmonton conversion.
 *
 *   ddev exec vendor/bin/phpunit
 */
class BlogDatedUrlTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    /**
     * The whole inventory: all 162 published posts of the 2026-11-30 WordPress site, seeded with their real
     * publish times (33 of them fall on the next day in UTC).
     */
    public function testEveryInventoryPostAnswersAtItsWordPressAddress(): void
    {
        $this->assertSame('UTC', date_default_timezone_get(), 'the test relies on running in UTC');
        $counts = SeedDevBlogPostsTask::seedFromFixture();
        $rows = SeedDevBlogPostsTask::fixtureRows();
        $this->assertCount(162, $rows);
        $this->assertSame(162, $counts['created']);

        $utcDateDiffers = 0;
        foreach ($rows as $row) {
            $path = $row['path'];
            $post = CustomBlogPost::findByDatedPath($row['year'], $row['month'], $row['day'], $row['slug']);
            $this->assertNotNull($post, "no post resolves {$path}");
            $this->assertSame($path, $post->Link(), "Link() of {$path}");
            $this->assertSame($path, parse_url($post->AbsoluteLink(), PHP_URL_PATH), "AbsoluteLink() of {$path}");
            if (substr($row['gmt'], 0, 10) !== "{$row['year']}-{$row['month']}-{$row['day']}") {
                $utcDateDiffers++;
            }

            $response = $this->get($path);
            $this->assertSame(200, $response->getStatusCode(), "status of {$path}");
            $this->assertEmpty($response->getHeader('Location'), "{$path} must not redirect");
            $this->assertSame($path, $this->canonicalPath($response), "canonical of {$path}");
            $this->assertStringContainsString(htmlspecialchars($row['title'], ENT_QUOTES), $response->getBody(), "title on {$path}");
        }
        $this->assertSame(33, $utcDateDiffers, 'posts whose UTC date differs from their address date');

        $this->assertEqualsCanonicalizing(array_column($rows, 'path'), $this->blogIndexPostLinks(), 'blog index links');
        $this->assertEqualsCanonicalizing(array_column($rows, 'path'), $this->sitemapPostPaths(), 'sitemap locations');

        $rss = $this->get('/blog/rss/');
        $this->assertSame(200, $rss->getStatusCode());
        preg_match_all('#<link>([^<]+)</link>#', $rss->getBody(), $m);
        $rssPaths = array_filter(array_map(fn ($u) => parse_url(html_entity_decode($u), PHP_URL_PATH), $m[1]),
            fn ($p) => preg_match('#^/\d{4}/#', (string) $p));
        $this->assertNotEmpty($rssPaths, 'RSS lists posts');
        $this->assertEmpty(array_diff($rssPaths, array_column($rows, 'path')), 'RSS links are dated addresses');
    }

    public function testAddressDateIsThePublishDateInEdmonton(): void
    {
        $blog = $this->makeBlog();
        // 05:41 UTC on 25 Sept 2018 is 23:41 on the 24th in Edmonton (MDT, UTC-6).
        $summer = $this->makePost($blog, 'Swim Squad Lane Etiquette', 'swim-squad-lane-etiquette', '2018-09-25 05:41:30');
        $this->assertSame('/2018/09/24/swim-squad-lane-etiquette/', $summer->Link());
        // 06:30 UTC on 5 Jan 2019 is 23:30 on the 4th in Edmonton (MST, UTC-7); 06:59 UTC on 5 Jan is still the 4th.
        $winter = $this->makePost($blog, 'Winter', 'winter-post', '2019-01-05 06:59:59');
        $this->assertSame('/2019/01/04/winter-post/', $winter->Link());
        $morning = $this->makePost($blog, 'Morning', 'morning-post', '2019-01-05 07:00:00');
        $this->assertSame('/2019/01/05/morning-post/', $morning->Link());

        $this->assertSame(200, $this->get('/2018/09/24/swim-squad-lane-etiquette/')->getStatusCode());
        $this->assertSame(404, $this->get('/2018/09/25/swim-squad-lane-etiquette/')->getStatusCode(), 'the UTC date is not the address');
        $this->assertSame(200, $this->get('/2019/01/04/winter-post/')->getStatusCode());
        $this->assertSame(404, $this->get('/2019/01/05/winter-post/')->getStatusCode());
    }

    public function testWrongDateOrSlugIsNotFound(): void
    {
        $blog = $this->makeBlog();
        $this->makePost($blog, 'Nice 70.3', 'nice-70-3', '2026-11-25 03:29:44');
        $this->assertSame(200, $this->get('/2026/11/24/nice-70-3/')->getStatusCode());

        foreach ([
            '/2026/11/23/nice-70-3/',      // wrong day
            '/2025/11/24/nice-70-3/',      // wrong year
            '/2026/11/24/nice-70-4/',      // wrong slug
            '/2026/11/24/Nice-70-3/',      // slug letters are case-sensitive
            '/2026/11/24/nice-70-3/extra/', // nothing lives under a post
            '/2026/1/24/nice-70-3/',       // WordPress always zero-padded
            '/2026/02/30/nice-70-3/',      // no such date
            '/2026/11/25/',                // a date archive with no post that day on the club's clock
            '/2026/10/',
            '/2025/',
            '/0000/00/00/nice-70-3/',
        ] as $path) {
            $this->assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        // Date archives that hold the post redirect to the blog's (WordPressRedirectsTest has the rest).
        foreach (['/2026/11/24/' => '/blog/archive/2026/11/24/', '/2026/11/' => '/blog/archive/2026/11/', '/2026/' => '/blog/archive/2026/'] as $path => $target) {
            $response = $this->get($path);
            $this->assertSame(301, $response->getStatusCode(), $path);
            $this->assertSame($target, parse_url($response->getHeader('Location'), PHP_URL_PATH), $path);
        }
    }

    public function testKeptWordPressSlugWithEncodedCharacters(): void
    {
        $blog = $this->makeBlog();
        $wpSlug = 'endurance-at-altitude-%f0%9f%8f%94%ef%b8%8f-nafiseh-and-rohams-story';
        $post = $this->makePost($blog, 'Endurance at Altitude', $wpSlug, '2026-01-20 19:00:00');
        $this->assertSame('endurance-at-altitude-nafiseh-and-rohams-story', $post->URLSegment);
        $this->assertSame($wpSlug, $post->LegacySlug);
        $this->assertSame("/2026/01/20/{$wpSlug}/", $post->Link());

        $response = $this->get("/2026/01/20/{$wpSlug}/");
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame("/2026/01/20/{$wpSlug}/", $this->canonicalPath($response));
        $upperHex = preg_replace_callback('/%[0-9a-f]{2}/', fn ($m) => strtoupper($m[0]), $wpSlug);
        $this->assertSame(200, $this->get("/2026/01/20/{$upperHex}/")->getStatusCode(), 'hex case is equivalent');
        $this->assertSame(404, $this->get('/2026/01/20/endurance-at-altitude-nafiseh-and-rohams-story/')->getStatusCode(), 'one address per post');

        // A plain slug keeps no legacy copy.
        $plain = $this->makePost($blog, 'Plain', 'know-your-numbers', '2018-09-10 02:01:36');
        $this->assertNull($plain->LegacySlug);
        $this->assertSame('/2018/09/09/know-your-numbers/', $plain->Link());
    }

    public function testDraftsAndFuturePostsAreNotFound(): void
    {
        $blog = $this->makeBlog();
        $draft = CustomBlogPost::create(['Title' => 'Draft', 'ParentID' => $blog->ID, 'PublishDate' => '2020-05-05 18:00:00']);
        $draft->applyWordPressSlug('draft-post');
        $draft->write();
        $this->assertSame(404, $this->get('/2020/05/05/draft-post/')->getStatusCode(), 'never published');

        $date = DBDatetime::now()->modify('+10 days')->getValue();
        $future = $this->makePost($blog, 'Future', 'future-post', $date);
        $this->assertSame($date, DB::prepared_query('SELECT "PublishDate" FROM "BlogPost_Live" WHERE "ID" = ?', [$future->ID])->value(),
            'the scheduled post is published with its future date');
        [$y, $m, $d] = $future->getURLDateParts();
        $this->assertSame(404, $this->get("/{$y}/{$m}/{$d}/future-post/")->getStatusCode(), 'scheduled, not yet public');
    }

    public function testTheBlogsOwnAddressForAPostRedirectsToTheDatedOne(): void
    {
        $blog = $this->makeBlog();
        $this->makePost($blog, 'Know Your Numbers', 'know-your-numbers', '2018-09-10 02:01:36');
        $response = $this->get('/blog/know-your-numbers/');
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('/2018/09/09/know-your-numbers/', parse_url($response->getHeader('Location'), PHP_URL_PATH));
    }

    public function testOtherAddressesAreNotSwallowed(): void
    {
        $blog = $this->makeBlog();
        $this->makePost($blog, 'Know Your Numbers', 'know-your-numbers', '2018-09-10 02:01:36');
        $about = Page::create(['Title' => 'About', 'URLSegment' => 'about']);
        $about->write();
        $about->publishRecursive();
        $coach = Page::create(['Title' => 'Coach Mary', 'URLSegment' => 'coach-mary', 'ParentID' => $about->ID]);
        $coach->write();
        $coach->publishRecursive();
        // A real top-level page whose segment looks like a year keeps its address.
        $yearPage = Page::create(['Title' => 'Season 2027', 'URLSegment' => '2027']);
        $yearPage->write();
        $yearPage->publishRecursive();

        $this->assertSame(200, $this->get('/about/')->getStatusCode());
        $this->assertSame(200, $this->get('/about/coach-mary/')->getStatusCode());
        $this->assertSame(200, $this->get('/2027/')->getStatusCode());
        $this->assertSame(200, $this->get('/blog/')->getStatusCode());
        $this->assertSame(200, $this->get('/blog/archive/2018/09/')->getStatusCode(), 'four-segment blog archive');
        $this->assertSame(200, $this->get('/sitemap.xml')->getStatusCode());
        $this->assertSame(200, $this->get('/Security/login/')->getStatusCode());
        $admin = $this->get('/admin/');
        $this->assertContains($admin->getStatusCode(), [302, 403], '/admin goes to the login, never a 404');
        $this->assertSame(404, $this->get('/about/2018/09/09/know-your-numbers/')->getStatusCode(), 'only at the site root');
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    private function makeBlog(): CustomBlog
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();
        return $blog;
    }

    /**
     * Written and published with the blog's "published before now" filter off, as the import does: with it on, a
     * future-dated post is stamped with the current second as it is published (see BlogRssFeedTest::makePost).
     */
    private function makePost(CustomBlog $blog, string $title, string $wpSlug, string $publishDate): CustomBlogPost
    {
        return ImportWordPressTask::inDraft(function () use ($blog, $title, $wpSlug, $publishDate) {
            $post = CustomBlogPost::create(['Title' => $title, 'ParentID' => $blog->ID, 'PublishDate' => $publishDate]);
            $post->applyWordPressSlug($wpSlug);
            $post->write();
            $post->publishRecursive();
            return $post;
        });
    }

    private function canonicalPath(HTTPResponse $response): ?string
    {
        if (!preg_match('#<link rel="canonical" href="([^"]+)"#', (string) $response->getBody(), $m)) {
            return null;
        }
        return parse_url(html_entity_decode($m[1]), PHP_URL_PATH);
    }

    /** Every dated link on every page of the blog index, following its pagination. */
    private function blogIndexPostLinks(): array
    {
        $links = [];
        for ($start = 0, $guard = 0; $guard < 100; $start += 10, $guard++) {
            $response = $this->get('/blog/' . ($start ? "?start={$start}" : ''));
            $this->assertSame(200, $response->getStatusCode());
            // The post titles of the list (themes/app-theme/templates/App/Includes/PostListItem.ss).
            preg_match_all('#<h2 class="entry-title"><a href="([^"]+)" rel="bookmark"#', (string) $response->getBody(), $m);
            if (!$m[1]) {
                break;
            }
            foreach ($m[1] as $href) {
                $links[] = parse_url(html_entity_decode($href), PHP_URL_PATH);
            }
        }
        return $links;
    }

    /** Every dated <loc> in the sitemap index's child sitemaps. */
    private function sitemapPostPaths(): array
    {
        $index = $this->get('/sitemap.xml');
        $this->assertSame(200, $index->getStatusCode());
        preg_match_all('#<loc>([^<]+)</loc>#', (string) $index->getBody(), $children);
        $this->assertNotEmpty($children[1], 'sitemap index lists child sitemaps');
        $paths = [];
        foreach ($children[1] as $child) {
            $childPath = parse_url(html_entity_decode($child), PHP_URL_PATH);
            $response = $this->get($childPath);
            $this->assertSame(200, $response->getStatusCode(), "child sitemap {$childPath}");
            preg_match_all('#<loc>([^<]+)</loc>#', (string) $response->getBody(), $m);
            foreach ($m[1] as $loc) {
                $path = parse_url(html_entity_decode($loc), PHP_URL_PATH);
                if (preg_match('#^/\d{4}/\d{2}/\d{2}/#', (string) $path)) {
                    $paths[] = $path;
                }
            }
        }
        return $paths;
    }
}
