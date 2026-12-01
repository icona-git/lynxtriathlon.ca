<?php

namespace App\Tests;

use App\Import\WordPressSlug;
use App\Models\WordPressUpload;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Pages\HomePage;
use App\Tasks\SeedRedirectsTask;
use Page;
use RuntimeException;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\Blog\Model\BlogTag;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\RedirectedURLs\Model\RedirectedURL;
use Symfony\Component\Yaml\Yaml;

/**
 * Old WordPress addresses keep working (checklist step 7): file addresses, category and tag archives, feeds, date
 * archives, later blog pages, /home/ and the old page addresses in CMS > Redirects.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter WordPressRedirectsTest
 */
class WordPressRedirectsTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    private const BADGE = "Screenshot-2025-04-01-at-12.30.22\u{202F}PM";

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('WordPressRedirectsTest');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    // --- /wp-content/uploads/ ----------------------------------------------------------------------

    public function testOldFileAddressesRedirectToPublishedFilesOnly(): void
    {
        $swim = $this->makeFile('Uploads/2019/07/swim.jpg', true);
        $badge = $this->makeFile('Uploads/2025/04/Screenshot-2025-04-01-at-12.30.22PM.png', true);
        $workout = $this->makeFile('Uploads/2019/01/workout.pdf', false);
        $this->record('2019/07/swim-300x225.jpg', $swim);
        $this->record('2025/04/' . self::BADGE . '-212x300.png', $badge);
        $this->record('2019/01/workout.pdf', $workout);

        // A recorded copy, a renamed file (the narrow no-break space arrives percent-encoded), and a file at
        // WordPress's own path with no row at all.
        $this->assertRedirect('/wp-content/uploads/2019/07/swim-300x225.jpg', $swim->getURL());
        $this->assertRedirect('/wp-content/uploads/2025/04/' . rawurlencode(self::BADGE) . '-212x300.png', $badge->getURL());
        $this->assertRedirect('/wp-content/uploads/2019/07/swim.jpg', $swim->getURL());

        // An unpublished file answers 404 like its own address, recorded or not; so does anything unknown.
        foreach ([
            '/wp-content/uploads/2019/01/workout.pdf',
            '/wp-content/uploads/2019/07/swim-1024x768.jpg', // a copy no row records
            '/wp-content/uploads/2019/07/SWIM.jpg',          // file names are case-sensitive, as on WordPress
            '/wp-content/uploads/2019/07/../07/swim.jpg',
            '/wp-content/uploads/2019/07/%2E%2E/07/swim.jpg',
            '/wp-content/uploads/2019/07/.htaccess',
            '/wp-content/uploads/',
            '/wp-content/plugins/akismet/readme.txt',
        ] as $path) {
            $this->assertSame(404, $this->get($path)->getStatusCode(), $path);
        }

        // Publishing the file (as publishing a draft page that uses it does) opens its old address; unpublishing
        // closes it again.
        $workout->publishSingle();
        $this->assertRedirect('/wp-content/uploads/2019/01/workout.pdf', $workout->getURL());
        $swim->doUnpublish();
        $this->assertSame(404, $this->get('/wp-content/uploads/2019/07/swim-300x225.jpg')->getStatusCode());
        $this->assertSame(404, $this->get('/wp-content/uploads/2019/07/swim.jpg')->getStatusCode());
    }

    // --- /category/, /tag/, /feed/ -----------------------------------------------------------------

    public function testCategoryAndTagAddressesRedirectByName(): void
    {
        $blog = $this->makeBlog();
        $swim = $this->term(BlogCategory::class, $blog, 'Swim');
        $strength = $this->term(BlogCategory::class, $blog, 'Strength & Functional Movement');
        $stPatricks = $this->term(BlogTag::class, $blog, "The Original St. Patrick's Day Road Race");
        $this->assertSame('strength-and-functional-movement', $strength->URLSegment, 'the blog\'s segment differs from WordPress\'s slug');

        $this->assertRedirect('/category/swim/', '/blog/category/swim/');
        $this->assertRedirect('/category/strength-functional-movement/', '/blog/category/strength-and-functional-movement/');
        $this->assertRedirect('/tag/the-original-st-patricks-day-road-race/', $stPatricks->getLink());
        $this->assertRedirect('/category/Swim/', $swim->getLink(), 'any letter case');
        $this->assertRedirect('/category/swim/page/2/', '/blog/category/swim/?start=10', 'ten posts a page on both sites');
        $this->assertRedirect('/category/swim/page/1/', '/blog/category/swim/');
        $this->assertRedirect('/category/swim/feed/', '/blog/category/swim/rss/');

        // A term made later, with no WordPress past, answers at its own segment too.
        $this->term(BlogTag::class, $blog, 'Gravel 2027');
        $this->assertRedirect('/tag/gravel-2027/', '/blog/tag/gravel-2027/');

        foreach (['/category/no-such-term/', '/category/', '/tag/swim/', '/category/swim/page/0/', '/category/swim/page/two/',
            '/category/swim/extra/', '/category/swim/page/2/extra/', '/category/swim.html'] as $path) {
            $this->assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
    }

    public function testFeedRedirectsToTheBlogFeed(): void
    {
        $this->makeBlog();
        $this->assertRedirect('/feed/', '/blog/rss/');
        $this->assertSame(404, $this->get('/feed/atom/')->getStatusCode());
    }

    /** The port of WordPress's sanitize_title() makes the slug of every term the live site linked. */
    public function testTheSlugOfEveryInventoryTermComesFromItsName(): void
    {
        $handle = fopen(__DIR__ . '/fixtures/wp-url-inventory-2026-11-30.csv', 'r');
        $header = fgetcsv($handle, null, ',', '"', '');
        $checked = 0;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine($header, $row);
            if (!in_array($row['type'], ['category', 'post_tag'], true)) {
                continue;
            }
            // The import stored names decoded, as the CMS shows them.
            $name = html_entity_decode($row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $slug = basename($row['old_path']);
            $this->assertSame($slug, WordPressSlug::fromName($name), $row['old_path']);
            $checked++;
        }
        fclose($handle);
        $this->assertSame(63, $checked, '39 categories and 24 tags');

        $this->assertSame('cafe-racer', WordPressSlug::fromName('Café Racer'), 'accents are stripped');
        $this->assertSame('5k-10k', WordPressSlug::fromName('5K / 10K'));
        $this->assertSame('caf%c3%a9', WordPressSlug::normalise('caf%C3%A9'));
        $this->assertSame('caf%c3%a9', WordPressSlug::normalise('café'));
    }

    // --- Date archives, later blog pages, /home/ ---------------------------------------------------

    public function testDateArchivesAndLaterBlogPagesRedirect(): void
    {
        $blog = $this->makeBlog();
        for ($i = 1; $i <= 12; $i++) {
            $this->makePost($blog, "August {$i}", "august-{$i}", sprintf('2019-08-%02d 18:00:00', $i));
        }
        // 03:00 UTC on 1 September is 21:00 on 31 August on the club's clock: an August post.
        $evening = $this->makePost($blog, 'Late August', 'late-august', '2019-09-01 03:00:00');
        $this->assertSame('/2019/08/31/late-august/', $evening->Link());

        $this->assertRedirect('/2019/', '/blog/archive/2019/');
        $this->assertRedirect('/2019/08/', '/blog/archive/2019/08/');
        $this->assertRedirect('/2019/8/', '/blog/archive/2019/08/', 'WordPress took a one-digit month too');
        $this->assertRedirect('/2019/08/31/', '/blog/archive/2019/08/31/');
        $this->assertRedirect('/2019/08/page/2/', '/blog/archive/2019/08/?start=10');
        foreach (['/2019/09/', '/2019/09/01/', '/2019/08/page/3/', '/2019/13/', '/2019/02/30/', '/2018/', '/2019/08/31/page/2/',
            '/2019/08.html'] as $path) {
            $this->assertSame(404, $this->get($path)->getStatusCode(), $path);
        }

        // The archive views count on the club's clock, like WordPress: the evening post is August's.
        $this->assertStringContainsString('/2019/08/31/late-august/', $this->mainContent($this->get('/blog/archive/2019/08/31/')));
        $this->assertStringNotContainsString('/2019/08/31/late-august/', $this->mainContent($this->get('/blog/archive/2019/09/')));
        $this->assertSame(13, $blog->getArchivedBlogPosts(2019, 8)->count());
        $this->assertSame(0, $blog->getArchivedBlogPosts(2019, 9)->count());
        $this->assertSame(1, $blog->getArchivedBlogPosts(2019, 8, 31)->count());
        $this->assertSame(13, $blog->getArchivedBlogPosts(2019)->count());
        $this->assertSame(0, $blog->getArchivedBlogPosts(2019, 2, 30)->count());

        // WordPress's /blog/page/N/.
        $this->assertRedirect('/blog/page/2/', '/blog/?start=10');
        $this->assertRedirect('/blog/page/1/', '/blog/');
        foreach (['/blog/page/3/', '/blog/page/0/', '/blog/page/two/', '/blog/page/2/extra/'] as $path) {
            $this->assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
    }

    public function testHomeRedirectsToTheRoot(): void
    {
        $home = HomePage::create(['Title' => 'Home', 'URLSegment' => 'home']);
        $home->write();
        $home->publishRecursive();
        // RootURLController sets a protected static once any request in the process is served at the root (an
        // earlier test asked for /), and nothing resets it; a server answers each request in a fresh process.
        (new \ReflectionProperty(RootURLController::class, 'is_at_root'))->setValue(null, false);
        $this->assertRedirect('/home/', '/');
        $this->assertSame(200, $this->get('/')->getStatusCode());
    }

    // --- Old page addresses: CMS > Redirects ---------------------------------------------------------

    public function testTheSeededRedirectsPointAtPages(): void
    {
        $pages = [];
        foreach (['training-camp', 'race-listings', 'partners', 'swim-services'] as $segment) {
            $pages[$segment] = Page::create(['Title' => $segment, 'URLSegment' => $segment]);
            $pages[$segment]->write();
            $pages[$segment]->publishRecursive();
        }
        $entries = Yaml::parseFile(BASE_PATH . '/' . SeedRedirectsTask::FILE)['redirects'];
        $lines = SeedRedirectsTask::create()->seed($entries);
        $this->assertCount(5, array_filter($lines, fn ($l) => str_contains($l, '[create]')), implode("\n", $lines));

        $this->assertRedirect('/events/camps/', '/training-camp/');
        $this->assertRedirect('/events/join-us/', '/race-listings/');
        $this->assertRedirect('/events/races/', '/race-listings/');
        $this->assertRedirect('/community/', '/partners/');
        $this->assertRedirect('/consultations/', '/swim-services/');

        // It follows the page when the page is renamed.
        $pages['training-camp']->URLSegment = 'camp';
        $pages['training-camp']->write();
        $pages['training-camp']->publishRecursive();
        $this->assertRedirect('/events/camps/', '/camp/');

        // A re-run changes nothing: it keeps an editor's change, and a redirect whose page was renamed.
        $joinUs = RedirectedURL::get()->filter('FromBase', '/events/join-us')->first();
        $joinUs->LinkToID = $pages['partners']->ID;
        $joinUs->write();
        $lines = SeedRedirectsTask::create()->seed($entries);
        $this->assertSame(5, RedirectedURL::get()->count());
        $this->assertCount(3, array_filter($lines, fn ($l) => str_contains($l, '[ok]')), implode("\n", $lines));
        $this->assertContains('  [keep] /events/join-us/ already has a redirect, to /partners/; left as it is', $lines);
        $this->assertContains('  [keep] /events/camps/ already has a redirect, to /camp/; left as it is', $lines);
        $this->assertRedirect('/events/join-us/', '/partners/');

        // A redirect still to be made needs a published page at its target, or the task stops before writing anything
        // (here: the camp page was renamed, and the partners page is unpublished).
        $pages['partners']->doUnpublish();
        RedirectedURL::get()->removeAll();
        try {
            SeedRedirectsTask::create()->seed($entries);
            $this->fail('expected the task to stop');
        } catch (RuntimeException $e) {
            $this->assertSame('entry 0: no published page answers at /training-camp/.', $e->getMessage());
        }
        $this->assertSame(0, RedirectedURL::get()->count());
    }

    // --- Helpers -----------------------------------------------------------------------------------

    private function assertRedirect(string $from, string $toPath, string $message = ''): void
    {
        $response = $this->get($from);
        $this->assertSame(301, $response->getStatusCode(), trim("{$from} {$message}"));
        $location = (string) $response->getHeader('Location');
        $this->assertSame(Director::absoluteURL($toPath), $location, trim("{$from} {$message}"));
    }

    private function makeFile(string $filename, bool $publish): File
    {
        if (str_ends_with($filename, '.pdf')) {
            $file = File::create();
            $file->setFromString("%PDF-1.4\n%%EOF\n", $filename);
        } else {
            $image = imagecreatetruecolor(40, 30);
            ob_start();
            str_ends_with($filename, '.png') ? imagepng($image) : imagejpeg($image);
            $file = Image::create();
            $file->setFromString((string) ob_get_clean(), $filename);
        }
        $file->write();
        if ($publish) {
            $file->publishSingle();
        }
        return $file;
    }

    private function record(string $path, File $file): void
    {
        WordPressUpload::create(['Path' => $path, 'PathHash' => WordPressUpload::hashPath($path), 'FileID' => $file->ID])->write();
    }

    private function makeBlog(): CustomBlog
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();
        return $blog;
    }

    private function makePost(CustomBlog $blog, string $title, string $wpSlug, string $publishDate): CustomBlogPost
    {
        $post = CustomBlogPost::create(['Title' => $title, 'ParentID' => $blog->ID, 'PublishDate' => $publishDate]);
        $post->applyWordPressSlug($wpSlug);
        $post->write();
        $post->publishRecursive();
        return $post;
    }

    /** @param class-string<BlogCategory|BlogTag> $class */
    private function term(string $class, CustomBlog $blog, string $title): BlogCategory|BlogTag
    {
        $term = $class::create(['Title' => $title, 'BlogID' => $blog->ID]);
        $term->write();
        return $term;
    }

    /** The page's list, without the footer (whose Archives and Recent Posts lists are on every page). */
    private function mainContent(HTTPResponse $response): string
    {
        $body = (string) $response->getBody();
        $start = strpos($body, '<div id="content"');
        $end = strpos($body, '<footer id="colophon"');
        return $start !== false && $end !== false ? substr($body, $start, $end - $start) : $body;
    }
}
