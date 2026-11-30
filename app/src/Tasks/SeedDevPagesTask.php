<?php

namespace App\Tasks;

use App\Models\HomeSlide;
use App\Models\Race;
use App\Pages\ContactPage;
use App\Pages\CustomBlog;
use App\Pages\HomePage;
use App\Pages\RaceListPage;
use Page;
use RuntimeException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Dev\BuildTask;
use SilverStripe\LinkField\Models\SiteTreeLink;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * DEV ONLY. Builds the WordPress site's page tree with placeholder bodies, the four home page slides and a
 * few sample races, so the templates can be looked at before the real import exists. Companion to
 * SeedDevBlogPostsTask, with the same rules: every record it makes carries a SeedKey starting "dev-seed-",
 * `--remove` takes them all out again, it refuses to run outside dev mode, and a re-run updates the same
 * records.
 *
 * Titles, addresses, order and nesting are the published pages of the 2026-11-30 backup. The bodies are
 * placeholders: the import brings the real content.
 *
 * Slide photos are read from silverstripe-cache/dev-seed/slides/ (slide1 to slide4, .jpg or .png), a
 * folder git ignores. Copy the four photos there from the backup first; a slide with no photo is created
 * but the slider leaves it out.
 *
 *   ddev exec vendor/bin/sake tasks:seed-dev-pages
 *   ddev exec vendor/bin/sake tasks:seed-dev-pages --remove
 */
class SeedDevPagesTask extends BuildTask
{
    public const KEY_PREFIX = 'dev-seed-';

    public const SLIDE_DIR = 'silverstripe-cache/dev-seed/slides';

    private const PLACEHOLDER = '<p>Placeholder body for the local template check. The WordPress import replaces this page.</p>'
        . '<h2>A second-level heading</h2><p>Body text with a <a href="/contact-us/">link</a>, <strong>bold</strong> and <em>italic</em>.</p>'
        . '<ul><li>First list item</li><li>Second list item</li></ul><hr><h3>A third-level heading</h3><p>A closing paragraph.</p>';

    /** [key, class, title, segment, parent key, sort, extra fields] in WordPress page order. */
    private const PAGES = [
        ['home', HomePage::class, 'Home', 'home', null, 1, ['FullWidth' => 1, 'Content' => '']],
        ['about', Page::class, 'About', 'about', null, 2, []],
        ['coach-mary', Page::class, 'Coach Mary', 'coach-mary', 'about', 2, []],
        ['classes', Page::class, 'Classes', 'classes', null, 3, []],
        ['swim-classes', Page::class, 'Swim Classes', 'swim-classes', 'classes', 1, []],
        ['bike-classes', Page::class, 'Bike Classes', 'bike-classes', 'classes', 2, []],
        ['strength-training', Page::class, 'Strength Training', 'strength-training', 'classes', 3, []],
        ['running', Page::class, 'Running', 'running', 'classes', 4, []],
        ['swim-services', Page::class, 'Swim Services', 'swim-services', null, 4, []],
        ['training-camp', Page::class, 'Training Camp', 'training-camp', null, 5, []],
        ['partners', Page::class, 'Partners', 'partners', null, 7, []],
        ['race-listings', RaceListPage::class, 'Race Listings', 'race-listings', null, 8,
            ['Content' => '<p>At LYNX we celebrate all athletes in the events they choose. Our aim is to cheer, support and volunteer within our community.</p>']],
        ['contact-us', ContactPage::class, 'Contact Us', 'contact-us', null, 9, ['Content' => '<p>Placeholder. The form below comes from tasks:seed-contact-form.</p>']],
    ];

    /** [heading, text, button text, target page key] as the theme's Customizer held them on 2026-11-30. */
    private const SLIDES = [
        ['', '', 'About LYNX Triathlon', 'about'],
        ['Classes', 'We Have A Variety Of Sessions To Meet Your Needs', 'Learn More', 'classes'],
        ['Swim Services', '', 'Learn More', 'swim-services'],
        ['Race Listings', 'Find your Next Race!', 'Learn More', 'race-listings'],
    ];

    /** A handful of races from the backup's page, one of them already past, to exercise the list. */
    private const RACES = [
        ['Cochrane Wild Rose Women’s Indoor Fall Triathlon', '2026-11-08', null, '', 'Indoor Triathlon', 'Details', '10 min swim | 20 min spin | 15 min run', 'Cochrane, AB', 'RNR Premier Events', 'https://www.wildrosewomensevents.com/fall-indoor-triathlon'],
        ['12 Days of Christmas (Virtual)', '2026-12-01', '2026-12-12', '', 'Virtual Running Challenge', 'Distance', '12 km total', 'Calgary, AB', 'Dynamic Race Events', 'https://runyyc.ca/races/12ks-of-christmas/'],
        ['Nose Hill Park Run', '2027-01-01', '2027-01-31', 'Every Saturday', 'Trail Running', 'Distances', '5 km', 'Calgary, AB', 'Park Run', 'https://www.parkrun.ca/'],
        ['Edmonton Wild Rose Women’s Indoor Triathlon', '2027-02-14', null, 'February 14', 'Indoor Triathlon', 'Distances', '15 min swim / 15 min bike / 15 min run', 'Edmonton, AB', 'Wild Rose events', 'https://rnrpremierevents.com/'],
        ['Cochrane Wild Rose Women’s Indoor Triathlon', '2027-02-28', null, 'February 28', 'Indoor Triathlon', 'Distances', '15 min swim / 15 min bike / 15 min run', 'Cochrane, AB', 'Wild Rose events', 'https://rnrpremierevents.com/'],
        ['Sinister 7 Ultra', '2027-07-10', '2027-07-11', '', 'Ultra Trail Running', 'Distances', 'Half marathon / 50 km / 50-mile / 100-mile / 100-mile relay', 'Crowsnest Pass, AB', 'Sinister Sports', 'https://www.sinister7.com/'],
    ];

    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'seed-dev-pages';
    protected string $title = 'Seed dev pages (template check data)';
    protected static string $description = 'DEV ONLY. Create (or with --remove, take out) the WordPress page tree as placeholders, the four home slides and sample races, all keyed "dev-seed-".';

    public function getOptions(): array
    {
        return [
            new InputOption('remove', null, InputOption::VALUE_NONE, 'Remove everything this task created instead of seeding'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!Director::isDev()) {
            $output->writeln('[STOP] dev mode only (SS_ENVIRONMENT_TYPE=dev). Nothing changed.');
            return 1;
        }
        try {
            $result = Versioned::withVersionedMode(function () use ($input, $output) {
                Versioned::set_stage(Versioned::DRAFT);
                return $input->getOption('remove') ? $this->remove($output) : $this->seed($output);
            });
            $output->writeln('RESULT: ' . $result);
            return 0;
        } catch (RuntimeException $e) {
            $output->writeln('[STOP] ' . $e->getMessage());
            return 1;
        }
    }

    private function seed(PolyOutput $output): string
    {
        $pages = [];
        foreach (self::PAGES as [$key, $class, $title, $segment, $parentKey, $sort, $extra]) {
            $seedKey = self::KEY_PREFIX . 'page-' . $key;
            $parentId = $parentKey ? $pages[$parentKey]->ID : 0;
            $page = SiteTree::get()->filter('SeedKey', $seedKey)->first();
            if (!$page) {
                $clash = SiteTree::get()->filter(['ParentID' => $parentId, 'URLSegment' => $segment])->first();
                if ($clash) {
                    throw new RuntimeException("a page already answers at /{$segment}/ that this task did not make. Nothing more was changed.");
                }
                $page = $class::create(['SeedKey' => $seedKey]);
                $output->writeln("  [create] {$title}");
            } else {
                $output->writeln("  [update] {$title}");
            }
            $page->update(array_merge(['Title' => $title, 'URLSegment' => $segment, 'ParentID' => $parentId,
                'Sort' => $sort, 'ShowInTopMenu' => 1, 'Content' => self::PLACEHOLDER], $extra));
            $page->write();
            $pages[$key] = $page;
        }

        // The blog page the post seed made sits between Training Camp and Partners, with the old banner text.
        $blog = CustomBlog::get()->filter(['ParentID' => 0, 'URLSegment' => 'blog'])->first();
        if ($blog) {
            $blog->Sort = 6;
            $blog->ShowInTopMenu = 1;
            if (!$blog->HeroTitle) {
                $blog->HeroTitle = 'Welcome to the LYNX Triathlon Blog';
            }
            $blog->write();
            $blog->publishRecursive();
        }

        $withPhoto = $this->seedSlides($pages['home'], $pages, $output);
        $this->seedRaces($pages['race-listings'], $output);

        foreach ($pages as $page) {
            $page->publishRecursive();
        }

        // The header's social icons come from Settings. Filled only when empty, never overwritten.
        $config = SiteConfig::current_site_config();
        $changed = false;
        foreach (['SEOSocialInstagram' => 'https://www.instagram.com/lynxtriathlon/', 'YouTubeURL' => 'https://www.youtube.com/@lynxtriathlon'] as $field => $url) {
            if ($config->hasField($field) && !$config->$field) {
                $config->$field = $url;
                $changed = true;
            }
        }
        // A fresh database still carries SilverStripe's placeholder site name. Only that placeholder is replaced.
        if ($config->Title === 'Your Site Name') {
            $config->Title = 'LYNX TRIATHLON';
            $config->Tagline = 'SWIM ● BIKE ● RUN ● CONNECT';
            $changed = true;
        }
        if ($changed) {
            $config->write();
        }

        return sprintf('%d pages, %d slides (%d with a photo), %d races', count($pages), count(self::SLIDES), $withPhoto, count(self::RACES));
    }

    private function seedSlides(HomePage $home, array $pages, PolyOutput $output): int
    {
        $withPhoto = 0;
        foreach (self::SLIDES as $i => [$heading, $text, $button, $targetKey]) {
            $n = $i + 1;
            $seedKey = self::KEY_PREFIX . 'slide-' . $n;
            $slide = HomeSlide::get()->filter('SeedKey', $seedKey)->first() ?? HomeSlide::create(['SeedKey' => $seedKey]);
            $slide->update(['HomePageID' => $home->ID, 'Title' => $heading, 'Text' => $text, 'Sort' => $n]);

            $link = $slide->Link();
            if (!$link || !$link->exists() || !$link instanceof SiteTreeLink) {
                $link = SiteTreeLink::create();
            }
            $link->update(['PageID' => $pages[$targetKey]->ID, 'LinkText' => $button]);
            $link->write();
            $slide->LinkID = $link->ID;

            if (!$slide->ImageID || !$slide->Image()->exists()) {
                $image = $this->importSlidePhoto($n, $output);
                $slide->ImageID = $image ? $image->ID : 0;
            }
            $withPhoto += $slide->ImageID ? 1 : 0;
            $slide->write();
        }
        return $withPhoto;
    }

    private function importSlidePhoto(int $n, PolyOutput $output): ?Image
    {
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $source = BASE_PATH . '/' . self::SLIDE_DIR . "/slide{$n}.{$ext}";
            if (is_file($source)) {
                $image = Image::create();
                $image->setFromLocalFile($source, "Slides/dev-seed-slide{$n}.{$ext}");
                $image->Title = "Slide {$n}";
                $image->write();
                $image->publishSingle();
                return $image;
            }
        }
        $output->writeln("  [note] no photo for slide {$n} in " . self::SLIDE_DIR . ' (the slider leaves the slide out)');
        return null;
    }

    private function seedRaces(RaceListPage $page, PolyOutput $output): void
    {
        foreach (self::RACES as $i => [$title, $start, $end, $dateText, $type, $label, $details, $location, $organizer, $url]) {
            $seedKey = self::KEY_PREFIX . 'race-' . ($i + 1);
            $race = Race::get()->filter('SeedKey', $seedKey)->first() ?? Race::create(['SeedKey' => $seedKey]);
            $race->update(['PageID' => $page->ID, 'Title' => $title, 'StartDate' => $start, 'EndDate' => $end,
                'DateText' => $dateText, 'RaceType' => $type, 'DetailsLabel' => $label, 'Details' => $details,
                'Location' => $location, 'Organizer' => $organizer, 'LinkURL' => $url, 'LinkText' => 'Race Link', 'Sort' => $i + 1]);
            $race->write();
        }
    }

    private function remove(PolyOutput $output): string
    {
        $races = 0;
        foreach (Race::get()->filter('SeedKey:StartsWith', self::KEY_PREFIX) as $race) {
            $race->delete();
            $races++;
        }
        $slides = 0;
        foreach (HomeSlide::get()->filter('SeedKey:StartsWith', self::KEY_PREFIX) as $slide) {
            $slide->doArchive();
            $slides++;
        }
        $files = 0;
        foreach (File::get()->filter('Name:StartsWith', 'dev-seed-slide') as $file) {
            $file->doArchive();
            $files++;
        }
        // Children before parents; a page that holds pages this task did not make (the blog's posts) stays.
        $pages = 0;
        $keys = array_reverse(array_column(self::PAGES, 0));
        foreach ($keys as $key) {
            $page = SiteTree::get()->filter('SeedKey', self::KEY_PREFIX . 'page-' . $key)->first();
            if (!$page) {
                continue;
            }
            if (SiteTree::get()->filter('ParentID', $page->ID)->exists()) {
                $output->writeln('  [keep] ' . $page->Title . ' (holds pages this task did not make)');
                continue;
            }
            $page->doArchive();
            $pages++;
        }
        return "removed {$pages} pages, {$slides} slides, {$files} photos, {$races} races";
    }
}
