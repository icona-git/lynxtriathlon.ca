<?php

namespace App\Tasks;

use App\Import\RaceListingParser;
use App\Import\WordPressContent;
use App\Import\WordPressDump;
use App\Import\YoastTitle;
use App\Models\HomeSlide;
use App\Models\Race;
use App\Pages\ContactPage;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Pages\HomePage;
use App\Pages\RaceListPage;
use DateTimeImmutable;
use DateTimeZone;
use Page;
use RuntimeException;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\Blog\Model\BlogTag;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\BuildTask;
use SilverStripe\LinkField\Models\ExternalLink;
use SilverStripe\LinkField\Models\SiteTreeLink;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Parsers\URLSegmentFilter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The one-off WordPress import (checklist step 5). Reads the WP Engine backup's `wp-content/mysql.sql` and
 * builds the site's content from it:
 *
 * - every published and draft page, with its parent, its place in the page order and "Show in Main Menu"
 *   ticked (the old menu was the page list), the home page's full-width template, and the page type each one
 *   needs (home, blog, Race Listings, Contact Us);
 * - every published and draft post under the blog, with its WordPress address (slug and date), author name,
 *   categories and tags;
 * - Yoast's SEO titles and meta descriptions, rendered as the live pages printed them;
 * - the races on the Race Listings page as Race records (App\Import\RaceListingParser), the page's intro as
 *   its content and its closing sentence as "Text after the list";
 * - the four home page slides from the theme settings (heading, text, button; the photos come with the media
 *   import, step 6);
 * - the site name, tagline and social links in Settings, only where they are still empty or the default.
 *
 * Content is rendered the way WordPress displayed it (App\Import\WordPressContent): paragraphs, curly quotes,
 * [caption] and [video] markup, the cached Vimeo/YouTube players, links to pages and posts as SilverStripe
 * page links, and upload files as root-relative /wp-content/uploads/ paths for the media import to map.
 * The contact page's form shortcode becomes $UserDefinedForm; run tasks:seed-contact-form afterwards.
 *
 * Rules:
 * - Everything is written to the draft stage. With --publish, what was published in WordPress is published;
 *   a WordPress draft is never published.
 * - Every record it makes carries a SeedKey (wp-page-<id>, wp-post-<id>, wp-slide-<n>, wp-race-<hash>). A
 *   re-run SKIPS records it made before, so it never overwrites an editor's change. --update re-imports them
 *   from the dump instead, overwriting their fields with WordPress's: for development, before anyone edits.
 * - It refuses to start while the dev-only placeholder records ("dev-seed-...") exist, or when a page it would
 *   create already answers at the same address.
 * - It never deletes a page or post. With --update, races it made that the dump no longer has are removed.
 *
 * The dump holds the WordPress user table and plugin settings. Only display names, and only the options
 * listed in OPTIONS, are kept in memory; nothing from the dump is printed except titles and addresses.
 *
 *   ddev exec vendor/bin/sake tasks:import-wordpress --dump=/tmp/wp-import/mysql.sql
 *   ddev exec vendor/bin/sake tasks:import-wordpress --dump=/tmp/wp-import/mysql.sql --publish
 */
class ImportWordPressTask extends BuildTask
{
    public const KEY_PREFIX = 'wp-';

    /** The wp_options rows the import reads. Every other option (plugin settings, keys) is dropped on read. */
    private const OPTIONS = ['blogname', 'blogdescription', 'page_on_front', 'page_for_posts', 'theme_mods_i-max', 'wpseo_titles'];

    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'import-wordpress';
    protected string $title = 'Import the WordPress site';
    protected static string $description = 'One-off: build pages, posts, races and slides from the WordPress backup database (--dump=path). Re-runs skip what exists unless --update.';

    /** @var array<string, int> note => how many times */
    private array $notes = [];

    public function getOptions(): array
    {
        return [
            new InputOption('dump', null, InputOption::VALUE_REQUIRED, 'Path to the WordPress mysql.sql (inside the web container)'),
            new InputOption('update', null, InputOption::VALUE_NONE, 'Re-import records this task made before, overwriting them (development only)'),
            new InputOption('publish', null, InputOption::VALUE_NONE, 'Publish what was published in WordPress (drafts stay drafts)'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $dump = (string) $input->getOption('dump');
        if ($dump === '' || !is_readable($dump)) {
            $output->writeln('[STOP] --dump must name the readable WordPress mysql.sql. Nothing changed.');
            return 1;
        }
        try {
            $summary = self::inDraft(fn () => $this->import($dump, (bool) $input->getOption('update'),
                (bool) $input->getOption('publish'), static fn (string $line) => $output->writeln($line)));
        } catch (RuntimeException $e) {
            $output->writeln('[STOP] ' . $e->getMessage());
            return 1;
        }
        if ($this->notes) {
            $output->writeln('NOTES (for the review):');
            foreach ($this->notes as $note => $count) {
                $output->writeln('  ' . ($count > 1 ? "{$count} x " : '') . $note);
            }
        }
        $output->writeln('RESULT: ' . $summary);
        return 0;
    }

    /**
     * The whole import. Public for the tests, which call it with a small dump.
     *
     * @return string a one-line summary
     */
    public function import(string $dumpPath, bool $update, bool $publish, ?callable $log = null): string
    {
        $log ??= static function (string $line) {
        };
        $this->notes = [];
        $this->refuseWhileDevSeedExists();

        $wp = $this->readDump($dumpPath);
        $counts = ['pages' => 0, 'posts' => 0, 'skipped' => 0, 'races' => 0, 'slides' => 0, 'published' => 0];

        // Pass 1: the pages and posts themselves, so every link target has an ID before any content is written.
        $touched = []; // SilverStripe ID => [record, WordPress row, its raw content renderer]
        $records = []; // WordPress ID => record
        foreach ($this->pagesParentFirst($wp) as $row) {
            [$page, $written] = $this->importPage($row, $wp, $records, $update, $log);
            $records[(int) $row['ID']] = $page;
            if ($written) {
                $touched[$page->ID] = [$page, $row];
                $counts['pages']++;
            } else {
                $counts['skipped']++;
            }
        }
        $blog = $records[(int) $wp['options']['page_for_posts']] ?? null;
        if (!$blog instanceof CustomBlog) {
            throw new RuntimeException('the WordPress posts page (page_for_posts) did not import as the blog.');
        }
        $terms = $this->importTerms($wp, $blog, $log);
        foreach ($wp['posts'] as $row) {
            [$post, $written] = $this->importPost($row, $wp, $blog, $terms, $update, $log);
            $records[(int) $row['ID']] = $post;
            if ($written) {
                $touched[$post->ID] = [$post, $row];
                $counts['posts']++;
            } else {
                $counts['skipped']++;
            }
        }

        // Pass 2: content, now that links can be resolved.
        $renderer = new WordPressContent($this->linkResolver($wp, $records));
        foreach ($touched as [$record, $row]) {
            $this->writeContent($record, $row, $wp, $renderer, $counts);
        }
        foreach ($renderer->notes as $note) {
            $this->note($note);
        }

        $home = $records[(int) $wp['options']['page_on_front']] ?? null;
        if ($home instanceof HomePage && isset($touched[$home->ID])) {
            $counts['slides'] = $this->importSlides($home, $wp, $records, $update);
        }
        $this->fillSiteConfig($wp);

        if ($publish) {
            foreach ($touched as [$record, $row]) {
                if ($row['post_status'] === 'publish') {
                    $record->publishRecursive();
                    $counts['published']++;
                }
            }
        }

        return sprintf('%d pages and %d posts written, %d skipped (made before; --update re-imports them), %d races, '
            . '%d slides, %d published%s', $counts['pages'], $counts['posts'], $counts['skipped'], $counts['races'],
            $counts['slides'], $counts['published'], $publish ? '' : ' (run with --publish to publish)');
    }

    // --- Reading -----------------------------------------------------------------------------------

    /** @return array{pages: list<array>, posts: list<array>, meta: array<int, array<string, list<string>>>, options: array<string, mixed>, users: array<int, string>, terms: array<int, array>, relations: array<int, list<int>>} */
    private function readDump(string $path): array
    {
        $tables = WordPressDump::read($path, [
            'wp_posts' => ['ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_status', 'post_name', 'post_parent', 'menu_order', 'post_type'],
            'wp_postmeta' => ['post_id', 'meta_key', 'meta_value'],
            'wp_options' => ['option_name', 'option_value'],
            'wp_users' => ['ID', 'display_name'],
            'wp_terms' => ['term_id', 'name', 'slug'],
            'wp_term_taxonomy' => ['term_taxonomy_id', 'term_id', 'taxonomy'],
            'wp_term_relationships' => ['object_id', 'term_taxonomy_id'],
        ], [
            'wp_posts' => static fn ($r) => in_array($r['post_type'], ['page', 'post'], true) && in_array($r['post_status'], ['publish', 'draft'], true),
            'wp_options' => static fn ($r) => in_array($r['option_name'], self::OPTIONS, true),
            'wp_postmeta' => static fn ($r) => in_array($r['meta_key'], ['_wp_page_template', '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_primary_category', '_wp_old_slug'], true)
                || (str_starts_with((string) $r['meta_key'], '_oembed_') && !str_starts_with((string) $r['meta_key'], '_oembed_time_')),
        ]);

        $options = [];
        foreach ($tables['wp_options'] as $row) {
            $value = $row['option_value'];
            $options[$row['option_name']] = is_string($value) && preg_match('/^[aOs]:\d+:/', $value)
                ? @unserialize($value, ['allowed_classes' => false]) : $value;
        }
        foreach (['blogname', 'page_on_front', 'page_for_posts'] as $required) {
            if (empty($options[$required])) {
                throw new RuntimeException("the dump has no {$required} option: is it this site's WordPress database?");
            }
        }
        $meta = [];
        foreach ($tables['wp_postmeta'] as $row) {
            $meta[(int) $row['post_id']][$row['meta_key']][] = (string) $row['meta_value'];
        }
        $taxonomy = [];
        foreach ($tables['wp_term_taxonomy'] as $row) {
            $taxonomy[(int) $row['term_taxonomy_id']] = $row;
        }
        $terms = [];
        foreach ($tables['wp_terms'] as $row) {
            $terms[(int) $row['term_id']] = $row;
        }
        $byTaxonomyId = [];
        foreach ($taxonomy as $ttId => $row) {
            if (isset($terms[(int) $row['term_id']]) && in_array($row['taxonomy'], ['category', 'post_tag'], true)) {
                $byTaxonomyId[$ttId] = $terms[(int) $row['term_id']] + ['taxonomy' => $row['taxonomy']];
            }
        }
        $relations = [];
        foreach ($tables['wp_term_relationships'] as $row) {
            if (isset($byTaxonomyId[(int) $row['term_taxonomy_id']])) {
                $relations[(int) $row['object_id']][] = (int) $row['term_taxonomy_id'];
            }
        }
        $users = [];
        foreach ($tables['wp_users'] as $row) {
            $users[(int) $row['ID']] = (string) $row['display_name'];
        }
        $pages = array_values(array_filter($tables['wp_posts'], static fn ($r) => $r['post_type'] === 'page'));
        $posts = array_values(array_filter($tables['wp_posts'], static fn ($r) => $r['post_type'] === 'post'));
        // Published posts first: a draft copy can carry the same slug (the HYROX recap has one), and the published
        // post must get its WordPress address; the draft's segment then gets a -2.
        usort($posts, static fn ($a, $b) => [$a['post_status'] !== 'publish', $a['post_date'], (int) $a['ID']]
            <=> [$b['post_status'] !== 'publish', $b['post_date'], (int) $b['ID']]);

        return ['pages' => $pages, 'posts' => $posts, 'meta' => $meta, 'options' => $options, 'users' => $users,
            'terms' => $byTaxonomyId, 'relations' => $relations];
    }

    /** Pages ordered so every parent comes before its children. */
    private function pagesParentFirst(array $wp): array
    {
        $byId = [];
        foreach ($wp['pages'] as $row) {
            $byId[(int) $row['ID']] = $row;
        }
        $ordered = [];
        $visit = function (int $id) use (&$visit, &$ordered, $byId) {
            if (isset($ordered[$id]) || !isset($byId[$id])) {
                return;
            }
            $parent = (int) $byId[$id]['post_parent'];
            if ($parent && isset($byId[$parent])) {
                $visit($parent);
            }
            $ordered[$id] = $byId[$id];
        };
        foreach (array_keys($byId) as $id) {
            $visit($id);
        }
        return array_values($ordered);
    }

    // --- Pages and posts ---------------------------------------------------------------------------

    /** @return array{0: SiteTree, 1: bool} the page, and whether this run wrote it */
    private function importPage(array $row, array $wp, array $records, bool $update, callable $log): array
    {
        $id = (int) $row['ID'];
        $key = self::KEY_PREFIX . 'page-' . $id;
        $class = $this->pageClass($row, $wp);
        $parentWpId = (int) $row['post_parent'];
        $parentId = $parentWpId && isset($records[$parentWpId]) ? $records[$parentWpId]->ID : 0;
        if ($parentWpId && !$parentId) {
            $this->note("page \"{$row['post_title']}\" has a parent that is not a published or draft page; imported at the top level");
        }
        $segment = $this->segment($row);

        $page = SiteTree::get()->filter('SeedKey', $key)->first();
        if ($page && !$update) {
            $log("  [skip] page {$page->Link()} (made before)");
            return [$page, false];
        }
        $isNew = !$page;
        if (!$page) {
            if ($segment !== '' && SiteTree::get()->filter(['ParentID' => $parentId, 'URLSegment' => $segment])->exclude('SeedKey:StartsWith', self::KEY_PREFIX)->exists()) {
                throw new RuntimeException("a page this task did not make already answers at \"{$segment}\" (parent {$parentId}). Nothing more was changed.");
            }
            $page = $class::create(['SeedKey' => $key]);
        } elseif ($page->ClassName !== $class) {
            $page = $page->newClassInstance($class);
        }

        $template = $this->meta($wp, $id, '_wp_page_template');
        $page->update([
            'Title' => WordPressContent::title((string) $row['post_title']),
            'URLSegment' => $segment,
            'ParentID' => $parentId,
            'Sort' => $this->pageSort($row, $wp),
            'ShowInMenus' => 1,
            'ShowInTopMenu' => 1,
            'FullWidth' => $template === 'page_full-width.php' ? 1 : 0,
            'MetaTitle' => $this->yoast($wp, $row, '_yoast_wpseo_title'),
            'MetaDescription' => $this->yoast($wp, $row, '_yoast_wpseo_metadesc'),
        ]);
        if ($page instanceof CustomBlog && !$page->HeroTitle) {
            $page->HeroTitle = trim((string) ($wp['options']['theme_mods_i-max']['banner_text'] ?? ''));
        }
        $page->write();
        $log(sprintf('  [%s] page %s%s', $isNew ? 'create' : 'write', $page->Link(), $row['post_status'] === 'draft' ? ' (draft)' : ''));
        return [$page, true];
    }

    private function pageClass(array $row, array $wp): string
    {
        $id = (int) $row['ID'];
        return match (true) {
            $id === (int) $wp['options']['page_on_front'] => HomePage::class,
            $id === (int) $wp['options']['page_for_posts'] => CustomBlog::class,
            str_contains((string) $row['post_content'], '[contact-form-7') => ContactPage::class,
            $row['post_name'] === 'race-listings' && (int) $row['post_parent'] === 0 => RaceListPage::class,
            default => Page::class,
        };
    }

    /** The page's place among its siblings: WordPress's page list sorted by menu_order, then title. */
    private function pageSort(array $row, array $wp): int
    {
        $siblings = array_values(array_filter($wp['pages'], static fn ($r) => (int) $r['post_parent'] === (int) $row['post_parent']));
        usort($siblings, static fn ($a, $b) => [(int) $a['menu_order'], strtolower((string) $a['post_title']), (int) $a['ID']]
            <=> [(int) $b['menu_order'], strtolower((string) $b['post_title']), (int) $b['ID']]);
        foreach ($siblings as $i => $sibling) {
            if ($sibling['ID'] === $row['ID']) {
                return $i + 1;
            }
        }
        return 0;
    }

    /** The URL segment: WordPress's slug, or (a draft that never had one) one made from the title. */
    private function segment(array $row): string
    {
        $slug = rawurldecode(trim((string) $row['post_name']));
        $source = $slug !== '' ? $slug : html_entity_decode((string) $row['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return URLSegmentFilter::create()->filter($source);
    }

    /** @return array{0: CustomBlogPost, 1: bool} */
    private function importPost(array $row, array $wp, CustomBlog $blog, array $terms, bool $update, callable $log): array
    {
        $id = (int) $row['ID'];
        $key = self::KEY_PREFIX . 'post-' . $id;
        $post = CustomBlogPost::get()->filter('SeedKey', $key)->first();
        if ($post && !$update) {
            $log("  [skip] post {$post->Link()} (made before)");
            return [$post, false];
        }
        $isNew = !$post;
        $post ??= CustomBlogPost::create(['SeedKey' => $key]);
        $post->ParentID = $blog->ID;
        $post->Title = WordPressContent::title((string) $row['post_title']);
        if (trim((string) $row['post_name']) !== '') {
            $post->applyWordPressSlug((string) $row['post_name']);
        } else {
            $post->URLSegment = $this->segment($row);
            $post->LegacySlug = null;
        }
        // A published post keeps its WordPress time (post_date_gmt, in the server's zone: UTC). A draft gets
        // none, so the blog module stamps it on the day someone publishes it, as WordPress would have.
        $gmt = (string) $row['post_date_gmt'];
        $post->PublishDate = $row['post_status'] === 'publish' && $gmt !== '0000-00-00 00:00:00'
            ? (new DateTimeImmutable($gmt, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s')
            : null;
        if ($row['post_status'] === 'publish' && !$post->PublishDate) {
            $this->note("published post \"{$row['post_title']}\" has no publish date in WordPress");
        }
        $post->AuthorNames = $wp['users'][(int) $row['post_author']] ?? '';
        $post->MetaTitle = $this->yoast($wp, $row, '_yoast_wpseo_title');
        $post->MetaDescription = $this->yoast($wp, $row, '_yoast_wpseo_metadesc');
        $post->write();

        $categories = [];
        $tags = [];
        foreach ($wp['relations'][$id] ?? [] as $ttId) {
            $term = $wp['terms'][$ttId] ?? null;
            if ($term && isset($terms[$ttId])) {
                if ($term['taxonomy'] === 'category') {
                    $categories[] = $terms[$ttId];
                } else {
                    $tags[] = $terms[$ttId];
                }
            }
        }
        $post->Categories()->setByIDList($categories);
        $post->Tags()->setByIDList($tags);

        $log(sprintf('  [%s] post %s%s', $isNew ? 'create' : 'write', $post->Link(), $row['post_status'] === 'draft' ? ' (draft)' : ''));
        return [$post, true];
    }

    /**
     * Every category and tag, under the blog, with its WordPress name. Found again by name.
     *
     * @return array<int, int> WordPress term_taxonomy_id => BlogCategory / BlogTag ID
     */
    private function importTerms(array $wp, CustomBlog $blog, callable $log): array
    {
        $map = [];
        foreach ($wp['terms'] as $ttId => $term) {
            $class = $term['taxonomy'] === 'category' ? BlogCategory::class : BlogTag::class;
            $title = html_entity_decode((string) $term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $slug = rawurldecode((string) $term['slug']);
            // Found again by name: the blog module allows one of each name per blog, and it rebuilds the URL segment
            // from the name whenever any post using it is saved, so the segment cannot be kept equal to WordPress's
            // slug ("Strength & Functional Movement" becomes strength-and-functional-movement). The old
            // /category/<slug>/ and /tag/<slug>/ addresses are redirected by name (checklist step 7).
            $record = $class::get()->filter(['BlogID' => $blog->ID, 'Title' => $title])->first();
            if (!$record) {
                $record = $class::create(['BlogID' => $blog->ID, 'Title' => $title, 'URLSegment' => $slug]);
                $record->write();
            }
            $expected = URLSegmentFilter::create()->filter($title);
            if ($expected !== $slug) {
                $this->note("{$term['taxonomy']} \"{$title}\": WordPress slug \"{$slug}\", SilverStripe segment \"{$expected}\" (step 7 redirects by name)");
            }
            $map[$ttId] = $record->ID;
        }
        $log('  [terms] ' . count($map) . ' categories and tags');
        return $map;
    }

    /** A rendered Yoast title or description for this page or post, or '' when Yoast had none. */
    private function yoast(array $wp, array $row, string $metaKey): string
    {
        $template = $this->meta($wp, (int) $row['ID'], $metaKey);
        if ($template === null || trim($template) === '') {
            return '';
        }
        $titles = is_array($wp['options']['wpseo_titles'] ?? null) ? $wp['options']['wpseo_titles'] : [];
        $primary = '';
        $primaryId = (int) $this->meta($wp, (int) $row['ID'], '_yoast_wpseo_primary_category');
        foreach ($wp['terms'] as $term) {
            if ($primaryId && (int) $term['term_id'] === $primaryId && $term['taxonomy'] === 'category') {
                $primary = html_entity_decode((string) $term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return YoastTitle::render($template, [
            'title' => html_entity_decode((string) $row['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'sitename' => (string) $wp['options']['blogname'],
            'sitedesc' => (string) ($wp['options']['blogdescription'] ?? ''),
            'sep' => YoastTitle::separator((string) ($titles['separator'] ?? 'sc-dash')),
            'page' => '',
            'primary_category' => $primary,
        ]);
    }

    private function meta(array $wp, int $id, string $key): ?string
    {
        return $wp['meta'][$id][$key][0] ?? null;
    }

    // --- Content -----------------------------------------------------------------------------------

    private function writeContent(SiteTree $record, array $row, array $wp, WordPressContent $renderer, array &$counts): void
    {
        $id = (int) $row['ID'];
        $oembeds = [];
        foreach ($wp['meta'][$id] ?? [] as $key => $values) {
            if (str_starts_with($key, '_oembed_')) {
                array_push($oembeds, ...$values);
            }
        }
        $raw = (string) $row['post_content'];
        if ($record instanceof RaceListPage) {
            $parsed = RaceListingParser::parse($raw);
            foreach ($parsed['warnings'] as $warning) {
                $this->note('Race Listings: ' . $warning);
            }
            $record->Content = $renderer->render($parsed['intro'], $id, $oembeds);
            $record->ClosingContent = $parsed['outro'] !== '' ? $renderer->render($parsed['outro'], $id, $oembeds) : null;
            $record->write();
            $counts['races'] = $this->importRaces($record, $parsed['races']);
            return;
        }
        if (str_contains($raw, '<script')) {
            $raw = (string) preg_replace_callback('#<script\b[^>]*>.*?</script>#is', function ($m) use ($row) {
                $this->note("a <script> was left out of \"{$row['post_title']}\" (scripts do not belong in page content): " . trim(preg_replace('/\s+/', ' ', $m[0])));
                return '';
            }, $raw);
        }
        $record->Content = $renderer->render($raw, $id, $oembeds);
        $record->write();
    }

    /** One Race per race on the old page; keyed by name and first day, so a re-run finds the same records. */
    private function importRaces(RaceListPage $page, array $races): int
    {
        $keep = [];
        foreach ($races as $i => $data) {
            $key = self::KEY_PREFIX . 'race-' . substr(sha1($data['title'] . '|' . $data['start']), 0, 12);
            if (isset($keep[$key])) {
                $key .= '-' . ($i + 1);
            }
            $race = Race::get()->filter('SeedKey', $key)->first() ?? Race::create(['SeedKey' => $key]);
            $race->update([
                'PageID' => $page->ID,
                'Title' => $data['title'],
                'StartDate' => $data['start'] ?: null,
                'EndDate' => $data['end'],
                'DateText' => $data['dateText'],
                'RaceType' => $data['type'],
                'DetailsLabel' => $data['detailsLabel'] ?: 'Distances',
                'Details' => $data['details'],
                'Location' => $data['location'],
                'Organizer' => $data['organizer'],
                'LinkURL' => $data['linkUrl'],
                'LinkText' => $data['linkText'] ?: 'Race Link',
                'Sort' => $i + 1,
            ]);
            $race->write();
            $keep[$key] = true;
        }
        foreach (Race::get()->filter(['PageID' => $page->ID, 'SeedKey:StartsWith' => self::KEY_PREFIX . 'race-']) as $race) {
            if (!isset($keep[$race->SeedKey])) {
                $race->delete();
            }
        }
        return count($keep);
    }

    /**
     * The href for a path on the old site: a [sitetree_link] to the page or post that answers it, or null.
     * The same rules WordPress used to find a page: the exact address, ?p= / ?page_id=, then (as WordPress's
     * old-slug and 404 guessing did) a post or page with that slug, now or before, when only one has it.
     */
    private function linkResolver(array $wp, array $records): callable
    {
        $paths = ['/' => (int) $wp['options']['page_on_front']];
        $pageRows = [];
        foreach ($wp['pages'] as $row) {
            $pageRows[(int) $row['ID']] = $row;
        }
        $pagePath = function (int $id) use (&$pagePath, $pageRows): string {
            $row = $pageRows[$id];
            $parent = (int) $row['post_parent'];
            $prefix = $parent && isset($pageRows[$parent]) ? $pagePath($parent) : '/';
            return $prefix . self::norm((string) $row['post_name']) . '/';
        };
        $slugs = [];
        foreach ($pageRows as $id => $row) {
            if (trim((string) $row['post_name']) !== '') {
                $paths[$pagePath($id)] = $id;
                $slugs[self::norm((string) $row['post_name'])][$id] = true;
            }
        }
        foreach ($wp['posts'] as $row) {
            $id = (int) $row['ID'];
            if (trim((string) $row['post_name']) === '') {
                continue;
            }
            $slug = self::norm((string) $row['post_name']);
            if ($row['post_status'] === 'publish') {
                $paths['/' . substr((string) $row['post_date'], 0, 4) . '/' . substr((string) $row['post_date'], 5, 2) . '/'
                    . substr((string) $row['post_date'], 8, 2) . '/' . $slug . '/'] = $id;
            }
            if ($row['post_status'] === 'publish' || !isset($slugs[$slug])) {
                $slugs[$slug][$id] = true;
            }
            foreach ($wp['meta'][$id]['_wp_old_slug'] ?? [] as $old) {
                $slugs[self::norm($old)][$id] = true;
            }
        }
        $link = static fn (int $wpId) => isset($records[$wpId]) ? '[sitetree_link,id=' . $records[$wpId]->ID . ']' : null;

        return function (string $path, string $query) use ($paths, $slugs, $link): ?string {
            if (preg_match('/(?:^|&)(?:p|page_id)=(\d+)(?:&|$)/', $query, $m)) {
                return $link((int) $m[1]);
            }
            $segments = array_values(array_filter(explode('/', self::norm($path)), 'strlen'));
            $normal = '/' . implode('/', $segments) . ($segments ? '/' : '');
            $suffix = $query !== '' ? '?' . $query : '';
            if (isset($paths[$normal])) {
                $href = $link($paths[$normal]);
                return $href === null ? null : $href . $suffix;
            }
            $last = $segments ? end($segments) : '';
            if ($last !== '' && isset($slugs[$last]) && count($slugs[$last]) === 1) {
                $href = $link((int) array_key_first($slugs[$last]));
                if ($href !== null) {
                    $this->note("old address {$normal} linked to the page or post now called \"{$last}\" (WordPress redirected it there)");
                    return $href . $suffix;
                }
            }
            return null;
        };
    }

    /** One spelling of a slug or path for comparing: percent-decoded, lower case. */
    private static function norm(string $value): string
    {
        return mb_strtolower(rawurldecode($value), 'UTF-8');
    }

    // --- Slides and settings -----------------------------------------------------------------------

    /** The four slides from the i-max theme settings. Photos come with the media import. */
    private function importSlides(HomePage $home, array $wp, array $records, bool $update): int
    {
        $mods = is_array($wp['options']['theme_mods_i-max'] ?? null) ? $wp['options']['theme_mods_i-max'] : [];
        $resolve = $this->linkResolver($wp, $records);
        $n = 0;
        for ($i = 1; $i <= 4; $i++) {
            $buttonUrl = trim((string) ($mods["itrans_slide{$i}_linkurl"] ?? ''));
            $key = self::KEY_PREFIX . 'slide-' . $i;
            $slide = HomeSlide::get()->filter('SeedKey', $key)->first();
            if ($slide && !$update) {
                continue;
            }
            $slide ??= HomeSlide::create(['SeedKey' => $key]);
            $slide->update([
                'HomePageID' => $home->ID,
                'Title' => trim(html_entity_decode(strip_tags((string) ($mods["itrans_slide{$i}_title"] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'Text' => trim(html_entity_decode(strip_tags((string) ($mods["itrans_slide{$i}_desc"] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'Sort' => $i,
            ]);
            $buttonText = trim((string) ($mods["itrans_slide{$i}_linktext"] ?? ''));
            if ($buttonUrl !== '' || $buttonText !== '') {
                $pageId = 0;
                if (preg_match('#^https?://(?:www\.)?lynxtriathlon\.ca(/[^?\#]*)?#i', $buttonUrl, $m)
                    && ($href = $resolve($m[1] ?? '/', '')) && preg_match('/id=(\d+)/', $href, $id)) {
                    $pageId = (int) $id[1];
                }
                $link = $slide->Link();
                if ($pageId) {
                    $link = $link && $link->exists() && $link instanceof SiteTreeLink ? $link : SiteTreeLink::create();
                    $link->PageID = $pageId;
                } else {
                    $link = $link && $link->exists() && $link instanceof ExternalLink ? $link : ExternalLink::create();
                    $link->ExternalUrl = $buttonUrl;
                }
                $link->LinkText = $buttonText;
                $link->write();
                $slide->LinkID = $link->ID;
            }
            $slide->write();
            $n++;
        }
        if ($n) {
            $this->note('home page slides have no photos yet: the slider shows none until tasks:import-wordpress-media adds them');
        }
        return $n;
    }

    /** Site name, tagline and the social links, filled only where they are still empty or SilverStripe's default. */
    private function fillSiteConfig(array $wp): void
    {
        $config = SiteConfig::current_site_config();
        $mods = is_array($wp['options']['theme_mods_i-max'] ?? null) ? $wp['options']['theme_mods_i-max'] : [];
        $changed = false;
        if (in_array(trim((string) $config->Title), ['', 'Your Site Name'], true)) {
            $config->Title = (string) $wp['options']['blogname'];
            $changed = true;
        }
        if (in_array(trim((string) $config->Tagline), ['', 'your tagline here'], true)) {
            $config->Tagline = (string) ($wp['options']['blogdescription'] ?? '');
            $changed = true;
        }
        foreach (['SEOSocialInstagram' => 'itrans_social_instagram', 'YouTubeURL' => 'itrans_social_youtube'] as $field => $mod) {
            $url = trim((string) ($mods[$mod] ?? ''));
            if ($url !== '' && $config->hasField($field) && !$config->$field) {
                $config->$field = $url;
                $changed = true;
            }
        }
        if ($changed) {
            $config->write();
        }
    }

    // --- Guards and helpers ------------------------------------------------------------------------

    private function refuseWhileDevSeedExists(): void
    {
        $seed = SeedDevPagesTask::KEY_PREFIX;
        if (SiteTree::get()->filter('SeedKey:StartsWith', $seed)->exists()
            || HomeSlide::get()->filter('SeedKey:StartsWith', $seed)->exists()
            || Race::get()->filter('SeedKey:StartsWith', $seed)->exists()) {
            throw new RuntimeException('the dev-only placeholder records are still here. Remove them first: '
                . '"vendor/bin/sake tasks:seed-dev-pages --remove" then "vendor/bin/sake tasks:seed-dev-blog-posts --remove". Nothing changed.');
        }
    }

    private function note(string $note): void
    {
        $this->notes[$note] = ($this->notes[$note] ?? 0) + 1;
    }

    /**
     * Draft stage, with the blog's "published before now" filter off so drafts are found (as the seeds do).
     * Public for the media import (ImportWordPressMediaTask), which follows the same rules.
     */
    public static function inDraft(callable $work): mixed
    {
        $secured = Versioned::get_draft_site_secured();
        try {
            return Versioned::withVersionedMode(function () use ($work) {
                Versioned::set_stage(Versioned::DRAFT);
                Versioned::set_draft_site_secured(false);
                return $work();
            });
        } finally {
            Versioned::set_draft_site_secured($secured);
        }
    }

    /** For the tests: the notes the last run collected. @return array<string, int> */
    public function getNotes(): array
    {
        return $this->notes;
    }

    /** The tests run import() directly; it must run in the draft stage like execute() does. */
    public function importInDraft(string $dumpPath, bool $update, bool $publish): string
    {
        return self::inDraft(fn () => $this->import($dumpPath, $update, $publish));
    }
}
