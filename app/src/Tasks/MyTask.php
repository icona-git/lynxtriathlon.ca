<?php

namespace App\Tasks;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Config\Collections\MutableConfigCollectionInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use App\Models\BlockStyle;

/**
 * Kitchen sink, run on every new site after the first db:build and again once its Settings are filled
 * and its theme is built; safe to re-run at any time:
 * - registers every block variant (BlockStyle rows) so the CMS dropdown and CustomRender() find them;
 * - makes sure the 404 and 500 error pages exist and are published;
 * - rewrites the static copy of every published error page, which staging and live serve on a PHP error.
 * Page and block CONTENT is seeded by a separate task written for each site (SeedTask); this task
 * never carries a firm's copy.
 */
class MyTask extends BuildTask
{
    // Setup, not a page to browse: this task writes. It runs from the CLI only, so no CMS user can
    // trigger it from /dev/tasks on a live site.
    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'my-task';
    protected string $title = 'Kitchen Sink';
    protected static string $description = 'Seed the BlockStyle registry (block variants) and the 404/500 error pages, and rewrite the static error-page copies. Idempotent.';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $this->seedBlockStyles($output);
        $missing = $this->ensureErrorPages($output);
        $failed = $this->writeStaticErrorPages($output);
        // A task that reports [missing] or [failed] and still exits 0 is a task nobody notices failing.
        return $missing + $failed === 0 ? 0 : 1;
    }

    /**
     * app/_config/mysite.yml turns create_default_pages off so db:build never invents Home, About and
     * Contact pages. That switch ALSO stops ErrorPage creating its 404 and 500 pages, and without them a
     * missing URL gets a bare one-line response and no static error file is written. This runs the
     * module's own error-page setup with the switch on for that call only; SiteTree's default pages
     * are made only when the class being set up is SiteTree itself, so none are created here.
     * The module's setup also publishes any unpublished edit to those two pages, so it runs only while
     * one of them is not published: re-running this task never publishes an editor's draft.
     *
     * @return int how many of the two pages are still not published
     */
    private function ensureErrorPages(PolyOutput $output): int
    {
        $output->writeln('--- Ensuring the 404 and 500 error pages ---');
        $published = fn (int $code) => Versioned::get_by_stage(ErrorPage::class, Versioned::LIVE)
            ->filter('ErrorCode', $code)
            ->first();
        if (!$published(404) || !$published(500)) {
            Config::withConfig(function (MutableConfigCollectionInterface $config) {
                $config->set(SiteTree::class, 'create_default_pages', true);
                ErrorPage::singleton()->requireDefaultRecords();
            });
        }
        $missing = 0;
        foreach ([404, 500] as $code) {
            $page = $published($code);
            $output->writeln($page ? "  [ok] {$code}: {$page->Title}" : "  [missing] {$code}");
            $missing += $page ? 0 : 1;
        }
        return $missing;
    }

    /**
     * SilverStripe keeps a static copy of each published error page (public/assets/error-404.html,
     * error-500.html), and outside dev mode ErrorPageErrorFormatter answers every uncaught PHP error with
     * the 500 copy. A copy is the page as it rendered when it was written. On a new site that is before
     * Settings are filled and often before the theme is built, so the copy says "Your Site Name".
     * Rewriting every copy on each run is what lets a re-run bring them up to date.
     *
     * @return int how many copies could not be written
     */
    private function writeStaticErrorPages(PolyOutput $output): int
    {
        $output->writeln('--- Rewriting the static error-page copies ---');
        if (!ErrorPage::config()->get('enable_static_file')) {
            $output->writeln('  [skip] static copies are switched off (ErrorPage.enable_static_file)');
            return 0;
        }
        $failed = 0;
        foreach (Versioned::get_by_stage(ErrorPage::class, Versioned::LIVE)->sort('ErrorCode') as $page) {
            // Renders the published page as a visitor sees it. An empty render returns false; a file
            // that cannot be written throws, which stops the task with a non-zero exit as well.
            $written = $page->writeStaticPage();
            $output->writeln(($written ? '  [written] ' : '  [failed] ') . "{$page->ErrorCode}: {$page->Title}");
            $failed += $written ? 0 : 1;
        }
        return $failed;
    }

    private function seedBlockStyles(PolyOutput $output): void
    {
        $output->writeln('--- Seeding BlockStyle records ---');
        $defs = [
            ['Section Content - Split',            'App\\Elements\\SectionContentBlock', 'Split'],
            ['Section Content - Banner CTA',       'App\\Elements\\SectionContentBlock', 'BannerCta'],
            ['Section Content - Banner CTA Right', 'App\\Elements\\SectionContentBlock', 'BannerCtaRight'],
            ['Section Content - Centered',         'App\\Elements\\SectionContentBlock', 'Centered'],
            ['Section Content - Why Choose Us',    'App\\Elements\\SectionContentBlock', 'WhyChoose'],
            ['Section Content - Approach',         'App\\Elements\\SectionContentBlock', 'Approach'],
            ['Section Content - Dark Split',       'App\\Elements\\SectionContentBlock', 'DarkSplit'],
            ['Section Content - Offset Text',      'App\\Elements\\SectionContentBlock', 'OffsetText'],
            ['Section Content - Dark Body',        'App\\Elements\\SectionContentBlock', 'DarkBody'],
            ['Section Content - Dark CTA',         'App\\Elements\\SectionContentBlock', 'DarkCta'],
            ['Section Content - Photo Box',        'App\\Elements\\SectionContentBlock', 'PhotoBox'],
            ['Section Content - Right Text',       'App\\Elements\\SectionContentBlock', 'RightText'],
            ['Buckets - Columns',                  'App\\Elements\\BucketsBlock', 'Columns'],
            ['Buckets - Columns 2',                'App\\Elements\\BucketsBlock', 'Columns2'],
            ['Buckets - Checkerboard',             'App\\Elements\\BucketsBlock', 'Checkerboard'],
            ['Buckets - Text Cards',               'App\\Elements\\BucketsBlock', 'TextCards'],
            ['Buckets - Experience',               'App\\Elements\\BucketsBlock', 'Experience'],
            ['Buckets - Intro',                    'App\\Elements\\BucketsBlock', 'Intro'],
            ['Buckets - Intro With Bullets',       'App\\Elements\\BucketsBlock', 'IntroWithBullets'],
            ['Buckets - Our Approach',             'App\\Elements\\BucketsBlock', 'OurApproach'],
            ['Buckets - Payment Panels',           'App\\Elements\\BucketsBlock', 'PaymentPanels'],
            ['Buckets - Dark Columns',             'App\\Elements\\BucketsBlock', 'DarkColumns'],
            ['Buckets - FAQ',                      'App\\Elements\\BucketsBlock', 'Faq'],
            ['Blog Posts',                         'App\\Elements\\SpecialListBlock', 'BlogPosts'],
            ['Services',                           'App\\Elements\\SpecialListBlock', 'Services'],
            ['Team Grid',                          'App\\Elements\\PersonBlock', 'Grid'],
            ['Person List',                        'App\\Elements\\PersonBlock', 'List'],
            ['Our Counsel',                        'App\\Elements\\PersonBlock', 'OurCounsel'],
        ];
        foreach ($defs as [$title, $blockType, $templateName]) {
            $style = BlockStyle::get()->filter(['BlockType' => $blockType, 'TemplateName' => $templateName])->first();
            if ($style) {
                $output->writeln("  [skip] {$title}");
                continue;
            }
            $style = BlockStyle::create();
            $style->Title = $title;
            $style->BlockType = $blockType;
            $style->TemplateName = $templateName;
            $style->write();
            $output->writeln("  [ok] {$title}");
        }
    }
}
