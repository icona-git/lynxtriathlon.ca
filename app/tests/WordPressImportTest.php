<?php

namespace App\Tests;

use App\Import\WordPressDump;
use App\Import\YoastTitle;
use App\Models\HomeSlide;
use App\Models\Race;
use App\Pages\ContactPage;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Pages\HomePage;
use App\Pages\RaceListPage;
use App\Tasks\ImportWordPressTask;
use Page;
use RuntimeException;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\LinkField\Models\SiteTreeLink;
use SilverStripe\Versioned\Versioned;

/**
 * The WordPress import (App\Tasks\ImportWordPressTask) run against a small dump written by the test: the same
 * tables and quirks as the site's real mysql.sql, a few rows each.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter WordPressImportTest
 */
class WordPressImportTest extends SapphireTest
{
    protected $usesDatabase = true;

    private string $dump = '';

    protected function tearDown(): void
    {
        if ($this->dump !== '' && is_file($this->dump)) {
            unlink($this->dump);
        }
        parent::tearDown();
    }

    public function testTheDumpReaderHandlesMysqldumpEscapesAndKeepsOnlyWhatIsAsked(): void
    {
        $rows = WordPressDump::parseValues("(1,'it\\'s','a\\nb','say \\\"hi\\\"','back\\\\slash','x''y',NULL,-3),(2,'',' ','','','',NULL,0);");
        $this->assertSame([
            ['1', "it's", "a\nb", 'say "hi"', 'back\\slash', "x'y", null, '-3'],
            ['2', '', ' ', '', '', '', null, '0'],
        ], $rows);

        $this->dump = $this->writeDump($this->site());
        $read = WordPressDump::read($this->dump, ['wp_users' => ['ID', 'display_name']]);
        $this->assertSame([['ID' => '4', 'display_name' => 'Coach Mary']], $read['wp_users'], 'only the columns asked for, no hashes');
        $filtered = WordPressDump::read($this->dump, ['wp_options' => null], ['wp_options' => fn ($r) => $r['option_name'] === 'blogname']);
        $this->assertCount(1, $filtered['wp_options']);
    }

    public function testYoastTemplatesRenderAsYoastPrintedThem(): void
    {
        $vars = ['title' => 'Race Listings', 'sitename' => 'LYNX TRIATHLON', 'sep' => '|', 'page' => '', 'primary_category' => ''];
        $this->assertSame('Race Listings LYNX TRIATHLON |', YoastTitle::render('%%title%% %%page%% %%sitename%% %%primary_category%% %%sep%%', $vars));
        $this->assertSame('Partners | LYNX TRIATHLON Calgary', YoastTitle::render('%%title%% %%page%% %%sep%% %%sitename%% Calgary', ['title' => 'Partners'] + $vars));
        $this->assertSame('A | B', YoastTitle::render('A %%sep%% %%unknown%% %%sep%% B', $vars), 'separators left next to each other merge');
        $this->assertSame('Plain title', YoastTitle::render('  Plain   <b>title</b> ', $vars));
        $this->assertSame('|', YoastTitle::separator('sc-pipe'));
    }

    public function testTheImportBuildsTheSiteFromTheDump(): void
    {
        $this->dump = $this->writeDump($this->site());
        $task = ImportWordPressTask::create();
        $result = $task->importInDraft($this->dump, false, true);
        $this->assertStringContainsString('6 pages and 3 posts written', $result);

        $page = fn (int $wpId) => Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter('SeedKey', "wp-page-{$wpId}")->first();
        $post = fn (int $wpId) => Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter('SeedKey', "wp-post-{$wpId}")->first();

        // Page types, the tree and the order.
        $this->assertInstanceOf(HomePage::class, $page(119));
        $this->assertInstanceOf(CustomBlog::class, $page(104));
        $this->assertInstanceOf(ContactPage::class, $page(232));
        $this->assertInstanceOf(RaceListPage::class, $page(4542));
        $this->assertInstanceOf(Page::class, $page(12));
        $this->assertSame('home', $page(119)->URLSegment);
        $this->assertSame(1, (int) $page(119)->FullWidth);
        $this->assertSame([3, 119, 12, 104, 4542, 232], array_map(
            static fn ($p) => (int) substr($p->SeedKey, 8),
            Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter(['ParentID' => 0, 'SeedKey:StartsWith' => 'wp-page-'])->sort('Sort')->toArray()
        ), 'top-level pages in WordPress page order');
        $this->assertSame(1, (int) $page(12)->ShowInTopMenu);
        $this->assertSame('Welcome to the LYNX Triathlon Blog', $page(104)->HeroTitle);

        // Yoast.
        $this->assertSame('Calgary Triathlon Club | LYNX TRIATHLON', $page(12)->MetaTitle);
        $this->assertSame('About the club.', $page(12)->MetaDescription);
        $this->assertSame('', (string) $post(500)->MetaTitle, 'no custom title: the site default applies');

        // Content: paragraphs, curly quotes, page links, upload paths, captions, the contact form.
        $about = (string) $page(12)->Content;
        $this->assertStringContainsString('<p>We’re a club.</p>', $about);
        $this->assertStringContainsString('href="[sitetree_link,id=' . $page(232)->ID . ']"', $about);
        $this->assertStringContainsString('href="[sitetree_link,id=' . $post(500)->ID . ']#top"', $about);
        $this->assertStringContainsString('src="/wp-content/uploads/2019/07/swim-300x200.jpg"', $about);
        $this->assertStringContainsString('<div id="attachment_7" style="width: 310px" class="wp-caption alignright">', $about);
        $this->assertStringContainsString('<p id="caption-attachment-7" class="wp-caption-text">Swim start</p>', $about);
        $this->assertStringContainsString('href="https://example.com/x"', $about, 'other hosts untouched');
        $contact = (string) $page(232)->Content;
        $this->assertStringContainsString('$UserDefinedForm', $contact);
        $this->assertStringNotContainsString('contact-form-7', $contact);
        $this->assertStringNotContainsString('<p>$UserDefinedForm', $contact);

        // Posts: dated address, publish time, author, categories, tags; drafts stay drafts.
        $published = $post(500);
        $this->assertInstanceOf(CustomBlogPost::class, $published);
        $this->assertSame('/2026/01/15/first-post/', strtok($published->Link(), '?'));
        $this->assertSame('2026-01-16 02:30:00', (string) $published->PublishDate, 'post_date_gmt, in UTC');
        $this->assertSame('Coach Mary', $published->AuthorNames);
        $this->assertSame(['Strength & Functional Movement'], $published->Categories()->column('Title'));
        $this->assertSame(['strength-and-functional-movement'], $published->Categories()->column('URLSegment'),
            'the blog module rebuilds the segment from the name; step 7 redirects the WordPress slug');
        $this->assertSame(['Recipes'], $published->Tags()->column('Title'));
        $this->assertSame('It’s a Big Lake!', $post(501)->Title, 'titles as WordPress showed them');
        $draft = $post(502);
        $this->assertNull($draft->PublishDate);
        $this->assertFalse($draft->isPublished(), 'a WordPress draft is never published');
        $this->assertFalse($page(3)->isPublished());
        $this->assertTrue($published->isPublished());
        $this->assertTrue($page(12)->isPublished());
        $this->assertSame('first-post-2', $draft->URLSegment, 'a draft copy with the same slug yields to the published post');

        // Races, the closing sentence, slides and settings.
        $races = Race::get()->filter('PageID', $page(4542)->ID)->sort('Sort');
        $this->assertSame(['Spring Run'], $races->column('Title'));
        $this->assertStringContainsString('At LYNX we celebrate', (string) $page(4542)->Content);
        $this->assertStringContainsString('href="[sitetree_link,id=' . $page(232)->ID . ']"', (string) $page(4542)->ClosingContent);
        $slides = HomeSlide::get()->filter('HomePageID', $page(119)->ID)->sort('Sort');
        $this->assertCount(4, $slides);
        $first = $slides->first();
        $this->assertSame('', (string) $first->Title, 'the theme stored an empty span as slide 1\'s heading');
        $this->assertInstanceOf(SiteTreeLink::class, $first->Link());
        $this->assertSame($page(12)->ID, (int) $first->Link()->PageID);
        $this->assertSame('About LYNX Triathlon', $first->Link()->LinkText);
    }

    public function testAReRunSkipsWhatItMadeAndUpdateReimports(): void
    {
        $this->dump = $this->writeDump($this->site());
        ImportWordPressTask::create()->importInDraft($this->dump, false, false);
        $about = Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter('SeedKey', 'wp-page-12')->first();
        $about->Content = '<p>An editor changed this.</p>';
        $about->write();

        $result = ImportWordPressTask::create()->importInDraft($this->dump, false, false);
        $this->assertStringContainsString('0 pages and 0 posts written, 9 skipped', $result);
        $this->assertSame('<p>An editor changed this.</p>', (string) SiteTree::get()->byID($about->ID)->Content);
        $this->assertSame(1, BlogCategory::get()->filter('Title', 'Strength & Functional Movement')->count(), 'no duplicate terms');

        ImportWordPressTask::create()->importInDraft($this->dump, true, false);
        $this->assertStringContainsString('We’re a club.', (string) SiteTree::get()->byID($about->ID)->Content);
        $this->assertSame(1, Race::get()->count(), 'races are found again, not duplicated');
    }

    public function testItRefusesWhileThePlaceholderRecordsExist(): void
    {
        Page::create(['Title' => 'Placeholder', 'SeedKey' => 'dev-seed-page-about'])->write();
        $this->dump = $this->writeDump($this->site());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dev-only placeholder records');
        ImportWordPressTask::create()->importInDraft($this->dump, false, false);
    }

    // --- The test dump -----------------------------------------------------------------------------

    /** @return array<string, array{0: list<string>, 1: list<list<string|int|null>>}> table => [columns, rows] */
    private function site(): array
    {
        $post = static fn (int $id, string $type, string $status, string $name, string $title, string $content, int $parent = 0, int $order = 0, string $date = '2018-08-30 12:00:00', string $gmt = '2018-08-30 18:00:00', int $author = 4) =>
            [$id, $author, $date, $gmt, $content, $title, $status, $name, $parent, $order, $type];
        $about = "We're a club.\n\n<a href=\"https://lynxtriathlon.ca/contact-us/\">Contact</a> and "
            . "<a href=\"https://www.lynxtriathlon.ca/2026/01/15/first-post/#top\">a post</a> and <a href=\"https://example.com/x\">elsewhere</a>.\n\n"
            . "[caption id=\"attachment_7\" align=\"alignright\" width=\"300\"]<img class=\"wp-image-7\" src=\"https://lynxtriathlon.ca/wp-content/uploads/2019/07/swim-300x200.jpg\" alt=\"\" width=\"300\" height=\"200\" /> Swim start[/caption]";
        $races = "<img src=\"https://lynxtriathlon.ca/wp-content/uploads/2026/08/2.png\" />\n\nAt LYNX we celebrate all athletes.\n"
            . "<h1>2027 Race Schedule</h1>\n<h2>May</h2>\n<strong>Spring Run</strong>\n<strong>Date:</strong> May 2, 2027\n"
            . "<strong>Type:</strong> Running\n<strong>Distances:</strong> 5 km\n<strong>Location:</strong> Calgary, AB\n"
            . "<strong>Organizer:</strong> Club\n<em><a href=\"https://example.com/run\">Race Link</a></em>\n\n"
            . "**Missing a race? Use the contact form <a href=\"https://lynxtriathlon.ca/contact-us/\">here</a>.";
        $mods = ['banner_text' => 'Welcome to the LYNX Triathlon Blog', 'itrans_social_instagram' => 'https://www.instagram.com/lynxtriathlon/'];
        foreach ([1 => ['<span class="themecolor"></span> ', '', 'About LYNX Triathlon', 'https://lynxtriathlon.ca/about/'],
            2 => ['Classes', 'Sessions', 'Learn More', 'https://lynxtriathlon.ca/classes/'],
            3 => ['Swim Services', '', 'Learn More', 'https://lynxtriathlon.ca/swim-services/'],
            4 => ['Race Listings', 'Find your Next Race!', 'Learn More', 'https://lynxtriathlon.ca/race-listings/']] as $n => [$t, $d, $lt, $lu]) {
            $mods += ["itrans_slide{$n}_title" => $t, "itrans_slide{$n}_desc" => $d, "itrans_slide{$n}_linktext" => $lt, "itrans_slide{$n}_linkurl" => $lu];
        }
        return [
            'wp_posts' => [['ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_status', 'post_name', 'post_parent', 'menu_order', 'post_type'], [
                $post(119, 'page', 'publish', 'home', 'Home', '', 0, 1),
                $post(12, 'page', 'publish', 'about', 'About', $about, 0, 2),
                $post(104, 'page', 'publish', 'blog', 'Blog', '', 0, 6),
                $post(4542, 'page', 'publish', 'race-listings', 'Race Listings', $races, 0, 8),
                $post(232, 'page', 'publish', 'contact-us', 'Contact Us', "Reach out.\n\n<hr />\n\n[contact-form-7 id=\"1265\" title=\"Contact\"]", 0, 9),
                $post(3, 'page', 'draft', 'privacy-policy', 'Privacy Policy', 'Draft policy.', 0, 0),
                $post(500, 'post', 'publish', 'first-post', 'First Post', 'Hello.', 0, 0, '2026-01-15 19:30:00', '2026-01-16 02:30:00'),
                $post(501, 'post', 'publish', 'big-lake', "It's a Big Lake!", 'Water.', 0, 0, '2019-06-01 10:00:00', '2019-06-01 16:00:00', 7),
                $post(502, 'post', 'draft', 'first-post', 'First Post (copy)', 'Copy.', 0, 0, '2026-01-10 09:00:00', '0000-00-00 00:00:00'),
                $post(900, 'attachment', 'inherit', 'swim', 'swim', ''),
                $post(901, 'post', 'trash', 'gone', 'Gone', 'Trashed.'),
            ]],
            'wp_postmeta' => [['meta_id', 'post_id', 'meta_key', 'meta_value'], [
                [1, 119, '_wp_page_template', 'page_full-width.php'],
                [2, 12, '_yoast_wpseo_title', 'Calgary Triathlon Club %%sep%% %%sitename%%'],
                [3, 12, '_yoast_wpseo_metadesc', 'About the club.'],
            ]],
            'wp_options' => [['option_id', 'option_name', 'option_value', 'autoload'], [
                [1, 'blogname', 'LYNX TRIATHLON', 'yes'],
                [2, 'blogdescription', 'SWIM ● BIKE ● RUN ● CONNECT', 'yes'],
                [3, 'page_on_front', '119', 'yes'],
                [4, 'page_for_posts', '104', 'yes'],
                [5, 'theme_mods_i-max', serialize($mods), 'yes'],
                [6, 'wpseo_titles', serialize(['separator' => 'sc-pipe']), 'yes'],
                [7, 'some_plugin_secret', 'never-read', 'yes'],
            ]],
            'wp_users' => [['ID', 'user_login', 'user_pass', 'display_name'], [
                [4, 'mary', '$P$hash-never-read', 'Coach Mary'],
            ]],
            'wp_terms' => [['term_id', 'name', 'slug', 'term_group'], [
                [10, 'Strength &amp; Functional Movement', 'strength-functional-movement', 0],
                [11, 'Recipes', 'recipes', 0],
            ]],
            'wp_term_taxonomy' => [['term_taxonomy_id', 'term_id', 'taxonomy', 'description', 'parent', 'count'], [
                [20, 10, 'category', '', 0, 1],
                [21, 11, 'post_tag', '', 0, 1],
            ]],
            'wp_term_relationships' => [['object_id', 'term_taxonomy_id', 'term_order'], [
                [500, 20, 0],
                [500, 21, 0],
            ]],
        ];
    }

    private function writeDump(array $tables): string
    {
        $sql = "-- MySQL dump (test)\n";
        foreach ($tables as $name => [$columns, $rows]) {
            $sql .= "CREATE TABLE `{$name}` (\n";
            foreach ($columns as $column) {
                $sql .= "  `{$column}` text,\n";
            }
            $sql .= "  PRIMARY KEY (`{$columns[0]}`)\n) ENGINE=InnoDB;\n";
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
