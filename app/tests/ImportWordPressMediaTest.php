<?php

namespace App\Tests;

use App\Models\HomeSlide;
use App\Models\WordPressUpload;
use App\Pages\CustomBlogPost;
use App\Tasks\ImportWordPressMediaTask;
use App\Tasks\ImportWordPressTask;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;

/**
 * The media import (App\Tasks\ImportWordPressMediaTask) after the content import, against a small dump and a
 * folder of generated files laid out like the backup's wp-content/uploads.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter ImportWordPressMediaTest
 */
class ImportWordPressMediaTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const BADGE = "Screenshot-2025-04-01-at-12.30.22\u{202F}PM";

    private string $dump = '';

    private string $uploads = '';

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('ImportWordPressMediaTest');
        $this->uploads = sys_get_temp_dir() . '/wp-uploads-' . bin2hex(random_bytes(4));
        $this->makeUploads();
        $this->dump = $this->writeDump($this->site());
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        if ($this->dump !== '' && is_file($this->dump)) {
            unlink($this->dump);
        }
        if ($this->uploads !== '' && is_dir($this->uploads)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->uploads);
        }
        parent::tearDown();
    }

    public function testTheMediaImportBuildsTheLibraryAndRewritesContent(): void
    {
        ImportWordPressTask::create()->importInDraft($this->dump, false, true);
        $task = ImportWordPressMediaTask::create();
        $result = $task->importInDraft($this->dump, $this->uploads, false, true);
        $notes = implode("\n", array_keys($task->getNotes()));

        // The library: the served file of each attachment, in Uploads/<year>/<month>/.
        $swim = $this->file('wp-attachment-7');
        $this->assertInstanceOf(Image::class, $swim);
        $this->assertSame('Uploads/2019/07/swim.jpg', $swim->getFilename());
        $this->assertSame('swim', $swim->Title);
        $this->assertSame('Uploads/2024/02/IMG_1016.jpg', $this->file('wp-attachment-18')->getFilename());
        $this->assertNull($this->file('wp-attachment-16'), 'an old HEIC upload shares the JPEG uploaded beside it, keyed to the JPEG\'s attachment');
        $this->assertStringContainsString('attachment 16 uses the same file as wp-attachment-18 (2024/02/IMG_1016.jpg); imported once', $notes);
        $this->assertInstanceOf(File::class, $this->file('wp-attachment-12'));
        $this->assertNull($this->file('wp-attachment-17'), 'over 20 MB');
        $this->assertStringContainsString('2026/08/volunteer.zip is 21 MB, over the 20 MB limit; not imported', $notes);
        $original = $this->file('wp-upload-' . substr(sha1('2026/06/IMG_2888.jpeg'), 0, 12));
        $this->assertNotNull($original, 'the unedited original a post still shows is imported when the content needs it');
        $this->assertStringContainsString('files imported', $result);

        // Content: draft and live.
        $about = fn (string $stage) => Versioned::get_by_stage(SiteTree::class, $stage)->filter('SeedKey', 'wp-page-12')->first();
        $content = (string) $about(Versioned::DRAFT)->Content;
        $this->assertStringContainsString('<a href="[file_link,id=' . $swim->ID . ']">[image src="/assets/Uploads/2019/07/swim.jpg" id="'
            . $swim->ID . '" width="300" height="225" class="alignright size-medium wp-image-7" alt="Swim start"]</a>', $content);
        $badge = $this->file('wp-attachment-9');
        $this->assertSame('Uploads/2025/04/Screenshot-2025-04-01-at-12.30.22PM.png', $badge->getFilename(), 'the name SilverStripe allows');
        $this->assertStringContainsString('id="' . $badge->ID . '" width="175" height="248" class="alignnone size-medium wp-image-9"', $content,
            'the Swim Smooth badge: its original, at the size the page showed it');
        $this->assertStringContainsString('href="[file_link,id=' . $this->file('wp-attachment-12')->ID . ']"', $content, 'a PDF link');
        $this->assertStringContainsString('id="' . $this->file('wp-attachment-18')->ID . '" width="300" height="400"', $content, 'the HEIC image shows its JPEG');
        $this->assertStringContainsString('src="/wp-content/uploads/2019/08/IMG_1205-768x1024.jpg"', $content, 'not in the backup: left as it was');
        $this->assertStringContainsString('upload reference left as it was (not in the backup): /wp-content/uploads/2019/08/IMG_1205-768x1024.jpg in "About"', $notes);
        $this->assertSame($content, (string) $about(Versioned::LIVE)->Content, 'a cleanly published page is published again');

        // It renders: the shortcode becomes an <img> of the resized file, lazy loaded.
        $html = (string) $about(Versioned::LIVE)->dbObject('Content')->forTemplate();
        // (The test asset store adds a folder of its own after /assets/.)
        $this->assertMatchesRegularExpression('#<img width="300" height="225" alt="Swim start" src="/assets/[^"]*Uploads/2019/07/swim__[^"]+\.jpg" loading="lazy" class="alignright size-medium wp-image-7">#', $html);
        $this->assertMatchesRegularExpression('#<a href="/assets/[^"]*Uploads/2019/07/swim\.jpg">#', $html);
        $this->assertStringNotContainsString('/wp-content/uploads/2019/07/', $html);

        // Posts: the featured image, the edited photo's original; a draft stays a draft.
        $post = fn (int $id, string $stage) => Versioned::get_by_stage(CustomBlogPost::class, $stage)->filter('SeedKey', "wp-post-{$id}")->first();
        $published = $post(500, Versioned::LIVE);
        $this->assertSame($this->file('wp-attachment-13')->ID, (int) $published->FeaturedImageID);
        $this->assertStringContainsString('id="' . $original->ID . '" width="442" height="317"', (string) $published->Content);
        $draft = $post(502, Versioned::DRAFT);
        $this->assertStringContainsString('[image src="/assets/Uploads/2019/07/swim.jpg"', (string) $draft->Content);
        $this->assertFalse($draft->isPublished(), 'a WordPress draft is never published');

        // Slides: slide 2 gets its photo and goes live; slide 1's photo is not in the backup.
        $slide = fn (int $n, string $stage) => Versioned::get_by_stage(HomeSlide::class, $stage)->filter('SeedKey', "wp-slide-{$n}")->first();
        $this->assertSame($this->file('wp-attachment-15')->ID, (int) $slide(2, Versioned::LIVE)->ImageID);
        $this->assertSame(0, (int) $slide(1, Versioned::DRAFT)->ImageID);
        $this->assertStringContainsString('slide 1: its photo', $notes);

        // The logo: Yoast's company_logo becomes Settings > Logo, and is published though no page shows it.
        $this->assertSame($this->file('wp-attachment-20')->ID, (int) SiteConfig::current_site_config()->CompanyLogoID);
        $this->assertStringContainsString('1 slide photos, 1 featured images, 1 logo;', $result);

        // Published: the files published pages, posts, slides and the logo use (swim is in a draft too).
        // Unpublished: a PDF only the draft uses, and the edited photo's own file, which nothing shows.
        foreach (['wp-attachment-7', 'wp-attachment-9', 'wp-attachment-12', 'wp-attachment-13', 'wp-attachment-15', 'wp-attachment-18', 'wp-attachment-20'] as $key) {
            $this->assertTrue($this->file($key)->isPublished(), "{$key} is used by a published page, post or slide, or is the logo");
        }
        $this->assertTrue($original->isPublished());
        $this->assertFalse($this->file('wp-attachment-19')->isPublished(), 'a file only a draft uses stays unpublished');
        $this->assertFalse($this->file('wp-attachment-14')->isPublished(), 'a file nothing uses stays unpublished');
        $this->assertStringContainsString('8 of the 10 files are published, 2 unpublished', $result);
        $protected = array_map('basename', glob(TestAssetStore::base_path() . '/.protected/Uploads/*/*/*/*') ?: []);
        sort($protected);
        $this->assertSame(['IMG_2888-e1781807725800.jpeg', 'workout.pdf'], $protected,
            'only the unpublished files are in the protected store: published ones leave no copy behind (the badge\'s name once did)');

        // Old file addresses: every file in the uploads folder, to the imported file that stands for it.
        $map = static fn (string $path) => WordPressUpload::forPath($path)?->FileID;
        $this->assertSame($swim->ID, $map('2019/07/swim.jpg'));
        $this->assertSame($swim->ID, $map('2019/07/swim-150x150.jpg'), 'a crop that was not imported: its attachment\'s file');
        $this->assertSame($badge->ID, $map('2025/04/' . self::BADGE . '.png'), 'a renamed file, by its WordPress name');
        $this->assertSame($this->file('wp-attachment-18')->ID, $map('2024/02/IMG_1016.heic'), 'a HEIC: its JPEG');
        $this->assertSame($original->ID, $map('2026/06/IMG_2888-1024x734.jpeg'), 'a size from before an edit: the unedited original');
        $this->assertSame($original->ID, $map('2026/06/IMG_2888.jpeg'));
        $this->assertSame($this->file('wp-attachment-14')->ID, $map('2026/06/IMG_2888-e1781807725800.jpeg'));
        $this->assertSame($this->file('wp-attachment-19')->ID, $map('2019/01/workout.pdf'));
        $this->assertNull($map('2026/08/volunteer.zip'), 'not imported');
        $this->assertStringContainsString('13 old file addresses recorded (13 new or changed), 1 with no imported file', $result);
        $this->assertStringContainsString('old address /wp-content/uploads/2026/08/volunteer.zip has no imported file; it answers 404', $notes);
        // ... and over HTTP: a published file's old addresses redirect, an unpublished one's answer 404.
        $crop = $this->request('/wp-content/uploads/2019/07/swim-150x150.jpg');
        $this->assertSame(301, $crop->getStatusCode());
        $this->assertSame(Director::absoluteURL($swim->getURL()), $crop->getHeader('Location'));
        $this->assertSame(404, $this->request('/wp-content/uploads/2019/01/workout.pdf')->getStatusCode(), 'only a draft uses it');
        $this->assertSame(404, $this->request('/wp-content/uploads/2026/06/IMG_2888-e1781807725800.jpeg')->getStatusCode(), 'nothing uses it');

        // Publishing the draft later publishes the files it uses.
        $post(502, Versioned::DRAFT)->publishRecursive();
        $this->assertTrue($this->file('wp-attachment-19')->isPublished());
        $this->assertSame(301, $this->request('/wp-content/uploads/2019/01/workout.pdf')->getStatusCode(), 'and opens their old addresses');

        // --update replaces a published file's contents and publishes the new version.
        imagejpeg($this->image(800, 600, [0, 0, 255]), $this->uploads . '/2019/07/swim.jpg');
        ImportWordPressMediaTask::create()->importInDraft($this->dump, $this->uploads, true, true);
        $this->assertSame(sha1_file($this->uploads . '/2019/07/swim.jpg'),
            Versioned::get_by_stage(File::class, Versioned::LIVE)->filter('SeedKey', 'wp-attachment-7')->first()->getHash());
    }

    public function testAReRunSkipsAndUpdateReplacesChangedFiles(): void
    {
        ImportWordPressTask::create()->importInDraft($this->dump, false, false);
        ImportWordPressMediaTask::create()->importInDraft($this->dump, $this->uploads, false, false);
        $count = File::get()->filter('SeedKey:StartsWith', 'wp-')->count();
        $post = Versioned::get_by_stage(CustomBlogPost::class, Versioned::DRAFT)->filter('SeedKey', 'wp-post-500')->first();
        $post->FeaturedImageID = 0;
        $post->write();

        $result = ImportWordPressMediaTask::create()->importInDraft($this->dump, $this->uploads, false, false);
        $this->assertStringContainsString('0 files imported, 0 replaced', $result);
        $this->assertStringContainsString('0 upload references rewritten in 0 pages and posts', $result);
        $this->assertSame($count, File::get()->filter('SeedKey:StartsWith', 'wp-')->count(), 'no duplicates');
        $this->assertStringContainsString('1 featured images', $result, 'an empty featured image is filled again');
        $this->assertStringContainsString('0 logo;', $result, 'the logo set by the first run is kept');
        $this->assertStringContainsString('13 old file addresses recorded (0 new or changed)', $result);
        $this->assertSame(13, WordPressUpload::get()->count());

        imagejpeg($this->image(800, 600, [0, 0, 255]), $this->uploads . '/2019/07/swim.jpg');
        $result = ImportWordPressMediaTask::create()->importInDraft($this->dump, $this->uploads, true, false);
        $this->assertStringContainsString('1 replaced', $result);
        $this->assertSame(sha1_file($this->uploads . '/2019/07/swim.jpg'), $this->file('wp-attachment-7')->getHash());
        $this->assertSame('Uploads/2019/07/swim.jpg', $this->file('wp-attachment-7')->getFilename(), 'replaced in place');
    }

    public function testAPageWithUnpublishedChangesIsNotPublished(): void
    {
        ImportWordPressTask::create()->importInDraft($this->dump, false, true);
        $about = Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter('SeedKey', 'wp-page-12')->first();
        $about->Content .= '<p>An editor is still working on this.</p>';
        $about->write();

        $task = ImportWordPressMediaTask::create();
        $task->importInDraft($this->dump, $this->uploads, false, true);
        $live = Versioned::get_by_stage(SiteTree::class, Versioned::LIVE)->byID($about->ID);
        $this->assertStringContainsString('/wp-content/uploads/2019/07/swim-300x225.jpg', (string) $live->Content, 'live is untouched');
        $this->assertStringContainsString('[image ', (string) SiteTree::get()->byID($about->ID)->Content, 'the draft is rewritten');
        $this->assertArrayHasKey('left unpublished (it had unpublished changes before this run): About', $task->getNotes());
    }

    public function testItRefusesBeforeTheContentImport(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Run "vendor/bin/sake tasks:import-wordpress" first');
        ImportWordPressMediaTask::create()->importInDraft($this->dump, $this->uploads, false, false);
    }

    // --- Fixtures ----------------------------------------------------------------------------------

    /**
     * A request through the whole stack. Director::test() runs it with no one logged in and leaves it so; the blog
     * module then hides every post with no publish date (a draft) from later queries, so the user is put back.
     */
    private function request(string $url): HTTPResponse
    {
        $member = Security::getCurrentUser();
        try {
            return Director::test($url);
        } finally {
            Security::setCurrentUser($member);
        }
    }

    private function file(string $key): ?File
    {
        return Versioned::get_by_stage(File::class, Versioned::DRAFT)->filter('SeedKey', $key)->first();
    }

    private function image(int $width, int $height, array $rgb): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        return $image;
    }

    private function makeUploads(): void
    {
        $jpeg = function (string $path, int $w, int $h) {
            @mkdir(dirname($this->uploads . '/' . $path), 0777, true);
            imagejpeg($this->image($w, $h, [200, 40, 40]), $this->uploads . '/' . $path);
        };
        $jpeg('2019/07/swim.jpg', 800, 600);
        $jpeg('2019/07/swim-150x150.jpg', 150, 150); // a crop WordPress no longer lists: only its old address uses it
        $jpeg('2026/01/featured.jpg', 640, 480);
        $jpeg('2026/06/IMG_2888-e1781807725800.jpeg', 905, 838);
        $jpeg('2026/06/IMG_2888.jpeg', 1170, 839);
        $jpeg('2026/06/IMG_2888-1024x734.jpeg', 1024, 734);
        $jpeg('2018/08/IMG_0358.jpg', 1600, 900);
        $jpeg('2024/02/IMG_1016.jpg', 300, 400);
        imagepng($this->image(295, 168, [200, 0, 0]), $this->uploads . '/2018/08/image001.png'); // the club logo
        @mkdir($this->uploads . '/2025/04', 0777, true);
        imagepng($this->image(446, 632, [0, 120, 0]), $this->uploads . '/2025/04/' . self::BADGE . '.png');
        @mkdir($this->uploads . '/2025/12', 0777, true);
        file_put_contents($this->uploads . '/2025/12/plan.pdf', "%PDF-1.4\n%%EOF\n");
        @mkdir($this->uploads . '/2019/01', 0777, true);
        file_put_contents($this->uploads . '/2019/01/workout.pdf', "%PDF-1.4\n% workout\n%%EOF\n");
        file_put_contents($this->uploads . '/2024/02/IMG_1016.heic', 'not really a heic');
        @mkdir($this->uploads . '/2026/08', 0777, true);
        $zip = fopen($this->uploads . '/2026/08/volunteer.zip', 'w');
        ftruncate($zip, 21 * 1024 * 1024);
        fclose($zip);
    }

    /** @return array<string, array{0: list<string>, 1: list<list<string|int|null>>}> */
    private function site(): array
    {
        $post = static fn (int $id, string $type, string $status, string $name, string $title, string $content, int $parent = 0, int $order = 0, string $date = '2026-01-15 19:30:00', string $gmt = '2026-01-16 02:30:00') =>
            [$id, 4, $date, $gmt, $content, $title, $status, $name, $parent, $order, $type];
        $up = 'https://lynxtriathlon.ca/wp-content/uploads/';
        $about = "<a href=\"{$up}2019/07/swim.jpg\"><img class=\"alignright size-medium wp-image-7\" src=\"{$up}2019/07/swim-300x225.jpg\" alt=\"Swim start\" width=\"300\" height=\"225\" /></a>\n\n"
            . "<img class=\"alignnone size-medium wp-image-9\" src=\"{$up}2025/04/" . self::BADGE . "-212x300.png\" alt=\"\" width=\"175\" height=\"248\" />\n\n"
            . "<a href=\"{$up}2025/12/plan.pdf\">Plan</a>\n\n"
            . "<img src=\"{$up}2024/02/IMG_1016.heic\" alt=\"\" width=\"300\" height=\"400\" />\n\n"
            . "<img src=\"{$up}2019/08/IMG_1205-768x1024.jpg\" alt=\"\" width=\"300\" height=\"400\" />";
        $mods = ['itrans_slide1_image' => $up . '2025/12/LYNX-Team-Website.png', 'itrans_slide2_image' => $up . '2018/08/IMG_0358.jpg'];
        foreach ([1, 2, 3, 4] as $n) {
            $mods += ["itrans_slide{$n}_title" => "Slide {$n}", "itrans_slide{$n}_desc" => '', "itrans_slide{$n}_linktext" => '', "itrans_slide{$n}_linkurl" => ''];
        }
        $attachment = static fn (int $id, string $title) => $post($id, 'attachment', 'inherit', $title, $title, '');
        $meta = static fn (array $m) => serialize($m);
        return [
            'wp_posts' => [['ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_status', 'post_name', 'post_parent', 'menu_order', 'post_type'], [
                $post(119, 'page', 'publish', 'home', 'Home', '', 0, 1),
                $post(12, 'page', 'publish', 'about', 'About', $about, 0, 2),
                $post(104, 'page', 'publish', 'blog', 'Blog', '', 0, 3),
                $post(500, 'post', 'publish', 'first-post', 'First Post',
                    "<img class=\"aligncenter wp-image-14\" src=\"{$up}2026/06/IMG_2888-1024x734.jpeg\" alt=\"\" width=\"442\" height=\"317\" />"),
                $post(502, 'post', 'draft', 'draft-post', 'Draft Post', "<img src=\"{$up}2019/07/swim-300x225.jpg\" alt=\"\" width=\"300\" height=\"225\" />"
                    . "\n\n<a href=\"{$up}2019/01/workout.pdf\">Workout</a>",
                    0, 0, '2026-01-10 09:00:00', '0000-00-00 00:00:00'),
                $attachment(7, 'swim'), $attachment(9, 'badge'), $attachment(12, 'plan'), $attachment(13, 'featured'),
                $attachment(14, 'IMG_2888'), $attachment(15, 'IMG_0358'), $attachment(16, 'IMG_1016'), $attachment(17, 'volunteer'), $attachment(18, 'IMG_1016 JPEG'),
                $attachment(19, 'workout'), $attachment(20, 'image001'),
            ]],
            'wp_postmeta' => [['meta_id', 'post_id', 'meta_key', 'meta_value'], [
                [1, 119, '_wp_page_template', 'page_full-width.php'],
                [2, 7, '_wp_attached_file', '2019/07/swim.jpg'],
                [3, 7, '_wp_attachment_metadata', $meta(['width' => 800, 'height' => 600, 'file' => '2019/07/swim.jpg',
                    'sizes' => ['medium' => ['file' => 'swim-300x225.jpg', 'width' => 300, 'height' => 225, 'mime-type' => 'image/jpeg']]])],
                [4, 9, '_wp_attached_file', '2025/04/' . self::BADGE . '.png'],
                [5, 9, '_wp_attachment_metadata', $meta(['width' => 446, 'height' => 632,
                    'sizes' => ['medium' => ['file' => self::BADGE . '-212x300.png', 'width' => 212, 'height' => 300]]])],
                [6, 12, '_wp_attached_file', '2025/12/plan.pdf'],
                [7, 13, '_wp_attached_file', '2026/01/featured.jpg'],
                [8, 13, '_wp_attachment_metadata', $meta(['width' => 640, 'height' => 480, 'sizes' => []])],
                [9, 14, '_wp_attached_file', '2026/06/IMG_2888-e1781807725800.jpeg'],
                // Edited in WordPress; its old "large" is still listed (as in the backup), cut from the unedited original.
                [10, 14, '_wp_attachment_metadata', $meta(['width' => 905, 'height' => 838,
                    'sizes' => ['large' => ['file' => 'IMG_2888-1024x734.jpeg', 'width' => 1024, 'height' => 734]]])],
                [11, 14, '_wp_attachment_backup_sizes', $meta(['full-orig' => ['file' => 'IMG_2888.jpeg', 'width' => 1170, 'height' => 839],
                    'large-orig' => ['file' => 'IMG_2888-1024x734.jpeg', 'width' => 1024, 'height' => 734]])],
                [12, 15, '_wp_attached_file', '2018/08/IMG_0358.jpg'],
                [13, 16, '_wp_attached_file', '2024/02/IMG_1016.heic'],
                [14, 17, '_wp_attached_file', '2026/08/volunteer.zip'],
                [15, 500, '_thumbnail_id', '13'],
                [16, 7, '_wp_attachment_image_alt', 'never printed'],
                [17, 18, '_wp_attached_file', '2024/02/IMG_1016.jpg'],
                [18, 19, '_wp_attached_file', '2019/01/workout.pdf'],
                [19, 20, '_wp_attached_file', '2018/08/image001.png'],
            ]],
            'wp_options' => [['option_id', 'option_name', 'option_value', 'autoload'], [
                [1, 'blogname', 'LYNX TRIATHLON', 'yes'],
                [2, 'blogdescription', 'SWIM ● BIKE ● RUN ● CONNECT', 'yes'],
                [3, 'page_on_front', '119', 'yes'],
                [4, 'page_for_posts', '104', 'yes'],
                [5, 'theme_mods_i-max', serialize($mods), 'yes'],
                [6, 'wpseo_titles', serialize(['separator' => 'sc-dash', 'company_name' => 'Lynx Triathlon', 'company_logo' => $up . '2018/08/image001.png']), 'yes'],
            ]],
            'wp_users' => [['ID', 'user_login', 'user_pass', 'display_name'], [[4, 'mary', '$P$hash-never-read', 'Coach Mary']]],
            'wp_terms' => [['term_id', 'name', 'slug', 'term_group'], []],
            'wp_term_taxonomy' => [['term_taxonomy_id', 'term_id', 'taxonomy', 'description', 'parent', 'count'], []],
            'wp_term_relationships' => [['object_id', 'term_taxonomy_id', 'term_order'], []],
        ];
    }

    /** The same mysqldump shape as WordPressImportTest writes. */
    private function writeDump(array $tables): string
    {
        $sql = "-- MySQL dump (test)\n";
        foreach ($tables as $name => [$columns, $rows]) {
            $sql .= "CREATE TABLE `{$name}` (\n";
            foreach ($columns as $column) {
                $sql .= "  `{$column}` text,\n";
            }
            $sql .= "  PRIMARY KEY (`{$columns[0]}`)\n) ENGINE=InnoDB;\n";
            if (!$rows) {
                continue;
            }
            $tuples = array_map(static fn ($row) => '(' . implode(',', array_map(
                static fn ($v) => $v === null ? 'NULL' : (is_int($v) ? (string) $v : "'" . addcslashes((string) $v, "\\'\"\n\r\0") . "'"),
                $row
            )) . ')', $rows);
            $sql .= "INSERT INTO `{$name}` VALUES " . implode(',', $tuples) . ";\n";
        }
        $path = tempnam(sys_get_temp_dir(), 'wpdump');
        file_put_contents($path, $sql);
        return $path;
    }
}
