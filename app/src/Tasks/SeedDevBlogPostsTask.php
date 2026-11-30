<?php

namespace App\Tasks;

use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * DEV ONLY. Creates the 162 published WordPress posts (title, slug, publish time; placeholder body) so the
 * dated addresses can be tested before the real import exists. Reads
 * app/tests/fixtures/wp-published-posts-2026-11-30.csv: the post rows of the URL inventory plus each
 * post's post_date_gmt from the 2026-11-30 WordPress backup.
 *
 * Every page it makes carries a SeedKey starting "dev-seed-", so `--remove` takes them all out again and
 * the WordPress import can tell them apart. It refuses to run outside dev mode, and refuses to seed once
 * any post without a dev-seed key exists (the real import has run; seeding would only add duplicates).
 * Idempotent: a re-run updates the same posts.
 *
 *   ddev exec vendor/bin/sake tasks:seed-dev-blog-posts
 *   ddev exec vendor/bin/sake tasks:seed-dev-blog-posts --remove
 */
class SeedDevBlogPostsTask extends BuildTask
{
    public const KEY_PREFIX = 'dev-seed-';

    public const FIXTURE = 'app/tests/fixtures/wp-published-posts-2026-11-30.csv';

    private const PLACEHOLDER = '<p>Placeholder body for the local dated-address test. The WordPress import replaces this post.</p>';

    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'seed-dev-blog-posts';
    protected string $title = 'Seed dev blog posts (dated-address test data)';
    protected static string $description = 'DEV ONLY. Create (or with --remove, archive) the 162 WordPress posts as published placeholders keyed "dev-seed-", to test the /YYYY/MM/DD/slug/ addresses.';

    public function getOptions(): array
    {
        return [
            new InputOption('remove', null, InputOption::VALUE_NONE, 'Archive every page this task created instead of seeding'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!Director::isDev()) {
            $output->writeln('[STOP] dev mode only (SS_ENVIRONMENT_TYPE=dev). Nothing changed.');
            return 1;
        }
        $log = static fn (string $line) => $output->writeln($line);
        try {
            if ($input->getOption('remove')) {
                $n = self::removeSeeded($log);
                $output->writeln("RESULT: archived {$n} seeded pages");
                return 0;
            }
            $counts = self::seedFromFixture($log);
            $output->writeln(sprintf('RESULT: %d posts (%d created, %d updated) under %s', $counts['total'], $counts['created'], $counts['updated'], $counts['blog']));
            return 0;
        } catch (RuntimeException $e) {
            $output->writeln('[STOP] ' . $e->getMessage());
            return 1;
        }
    }

    /** @return array<int, array{path: string, title: string, gmt: string, year: string, month: string, day: string, slug: string}> */
    public static function fixtureRows(): array
    {
        $file = BASE_PATH . '/' . self::FIXTURE;
        $handle = @fopen($file, 'r');
        if (!$handle) {
            throw new RuntimeException('cannot read ' . self::FIXTURE);
        }
        $rows = [];
        $header = fgetcsv($handle, null, ',', '"', '');
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $r = array_combine($header, $row);
            if (!preg_match('#^/(\d{4})/(\d{2})/(\d{2})/([^/]+)/$#', $r['old_path'], $m)) {
                throw new RuntimeException('not a dated post path: ' . $r['old_path']);
            }
            $rows[] = ['path' => $r['old_path'], 'title' => $r['title'], 'gmt' => $r['published_gmt'],
                'year' => $m[1], 'month' => $m[2], 'day' => $m[3], 'slug' => $m[4]];
        }
        fclose($handle);
        return $rows;
    }

    /** @return array{total: int, created: int, updated: int, blog: string} */
    public static function seedFromFixture(?callable $log = null): array
    {
        $log ??= static function (string $line) {
        };
        return self::inDraft(function () use ($log) {
            $foreign = CustomBlogPost::get()->filterAny(['SeedKey' => null, 'SeedKey:StartsWith:not' => self::KEY_PREFIX]);
            if ($foreign->exists()) {
                throw new RuntimeException($foreign->count() . ' blog posts already exist that this task did not make (the real import has run?). Nothing changed.');
            }
            $blog = self::ensureBlog($log);
            $serverZone = new DateTimeZone(date_default_timezone_get());
            $counts = ['total' => 0, 'created' => 0, 'updated' => 0, 'blog' => $blog->Link()];
            foreach (self::fixtureRows() as $row) {
                $key = self::KEY_PREFIX . 'post-' . substr(sha1($row['path']), 0, 12);
                $post = CustomBlogPost::get()->filter('SeedKey', $key)->first();
                $isNew = !$post;
                $post ??= CustomBlogPost::create(['SeedKey' => $key]);
                $post->ParentID = $blog->ID;
                $post->Title = $row['title'];
                $post->applyWordPressSlug($row['slug']);
                $post->PublishDate = (new DateTimeImmutable($row['gmt'], new DateTimeZone('UTC')))
                    ->setTimezone($serverZone)->format('Y-m-d H:i:s');
                $post->Content = self::PLACEHOLDER;
                $post->write();
                $post->publishRecursive();
                $counts['total']++;
                $counts[$isNew ? 'created' : 'updated']++;
                $log(($isNew ? '  [create] ' : '  [update] ') . $post->Link());
            }
            return $counts;
        });
    }

    /** Archive every page whose SeedKey starts "dev-seed-": posts first, then the blog if nothing else is in it. */
    public static function removeSeeded(?callable $log = null): int
    {
        $log ??= static function (string $line) {
        };
        return self::inDraft(function () use ($log) {
            $n = 0;
            foreach (CustomBlogPost::get()->filter('SeedKey:StartsWith', self::KEY_PREFIX) as $post) {
                $log('  [archive] ' . $post->Link());
                $post->doArchive();
                $n++;
            }
            foreach (SiteTree::get()->filter('SeedKey:StartsWith', self::KEY_PREFIX) as $page) {
                if (SiteTree::get()->filter('ParentID', $page->ID)->exists()) {
                    $log('  [keep] ' . $page->Link() . ' (holds pages this task did not make)');
                    continue;
                }
                $log('  [archive] ' . $page->Link());
                $page->doArchive();
                $n++;
            }
            return $n;
        });
    }

    /** The top-level /blog/ page: an existing one is used as it is; otherwise a keyed one is made. */
    private static function ensureBlog(callable $log): CustomBlog
    {
        $blog = CustomBlog::get()->filter(['ParentID' => 0, 'URLSegment' => 'blog'])->first();
        if ($blog) {
            $log('  [skip] blog page exists: ' . $blog->Link());
        } else {
            $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog', 'SeedKey' => self::KEY_PREFIX . 'blog']);
            $blog->write();
            $log('  [create] blog page ' . $blog->Link());
        }
        if (!$blog->isPublished()) {
            $blog->publishRecursive();
        }
        return $blog;
    }

    /**
     * Read and write the draft stage, with the blog module's "PublishDate < now" filter off: a CLI task has
     * no user, and that filter would hide drafts from the idempotency lookups. Both are restored after.
     */
    private static function inDraft(callable $work): mixed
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
}
