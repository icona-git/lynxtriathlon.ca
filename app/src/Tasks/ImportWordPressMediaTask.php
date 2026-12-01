<?php

namespace App\Tasks;

use App\Import\WordPressDump;
use App\Import\WordPressMedia;
use App\Models\HomeSlide;
use App\Models\WordPressUpload;
use App\Pages\CustomBlogPost;
use App\Pages\RaceListPage;
use RuntimeException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\FileNameFilter;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The WordPress media import (checklist step 6), run after tasks:import-wordpress. Reads the same backup
 * database and the backup's wp-content/uploads folder, and:
 *
 * - imports the media library into Files > Uploads/<year>/<month>/: one file per attachment, the file
 *   WordPress served as its full size, never its -WxH copies (App\Import\WordPressMedia says which file and
 *   why: -scaled copies, HEIC photos, edited images, files over 20 MB);
 * - rewrites every /wp-content/uploads/ reference the step 5 import left in the pages and posts it made:
 *   images become [image] shortcodes at the size the content showed them, links and video sources become
 *   [file_link] shortcodes. A referenced file the library import did not cover (an image's unedited original,
 *   an upload whose attachment was deleted) is imported when first met;
 * - gives the four home slides their photos (`itrans_slideN_image` in the theme settings) and each post its
 *   featured image (`_thumbnail_id`);
 * - sets Settings > Logo (the SEO module's CompanyLogo) to Yoast's organization logo (`company_logo` in
 *   `wpseo_titles`): the schema's logo, as WordPress printed it on every page. The header draws no logo;
 *   pages with no image of their own also share it (og:image);
 * - records, for every file in the backup's uploads folder, the imported file its old address
 *   /wp-content/uploads/<path> now stands for (App\Models\WordPressUpload, read by
 *   App\Control\WordPressUploadsController). A re-run records new paths and corrects changed ones.
 *
 * Rules, as the step 5 import:
 * - Everything is written to the draft stage. Every file it makes carries a SeedKey: wp-attachment-<id> for
 *   an attachment's file, wp-upload-<hash> for any other file. A re-run SKIPS files it made before and
 *   slides or posts that already have a photo; content holds no old reference once rewritten, so a re-run
 *   finds nothing to change. --update replaces files whose contents differ and sets the slide photos,
 *   featured images and logo again: for development, before anyone edits.
 * - With --publish, a page, post or slide this run changed is published again only if it was published with
 *   no unpublished changes before this run touched it, and publishing it publishes the files it uses (pages own
 *   the files in their text, posts their featured image, slides their photo). A draft is never published, and
 *   a file only drafts use, or nothing uses, stays unpublished: it goes live when a page that uses it is
 *   published (Dave, 2026-11-30: files not on the live site stay unpublished). The logo file is published too
 *   (Settings are not versioned, so nothing publishes it with them). A file already published whose contents
 *   --update replaced is published again.
 * - It never deletes a file, page or post.
 *
 * The dump holds the WordPress user table and plugin settings: only attachment rows, five attachment meta
 * keys, the theme settings and Yoast's title settings (for company_logo) are read; nothing from the dump is
 * printed except file paths and titles.
 *
 *   ddev exec vendor/bin/sake tasks:import-wordpress-media --dump=/tmp/wp-import/mysql.sql --uploads=/tmp/wp-import/wp-content/uploads --publish
 */
class ImportWordPressMediaTask extends BuildTask
{
    /** The top folder under Files; WordPress's year/month folders sit inside it. */
    public const FOLDER = 'Uploads';

    public const ATTACHMENT_KEY = 'wp-attachment-';
    public const UPLOAD_KEY = 'wp-upload-';

    private const META = ['_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt', '_wp_attachment_backup_sizes', '_thumbnail_id'];

    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'import-wordpress-media';
    protected string $title = 'Import the WordPress media';
    protected static string $description = 'One-off, after import-wordpress: media library into Files, upload references in content to shortcodes, slide photos and featured images (--dump=path --uploads=dir). Re-runs skip what exists unless --update.';

    /** @var array<string, int> note => how many times */
    private array $notes = [];

    private string $uploads = '';

    private bool $update = false;

    /** @var array<string, string> source path => the SeedKey of the file that stands for it */
    private array $keyBySource = [];

    /** @var array<int, ?string> attachment ID => the file that stands for it (WordPressMedia::librarySource()) */
    private array $library = [];

    /** @var array<string, File> SeedKey => file, for this run */
    private array $files = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function getOptions(): array
    {
        return [
            new InputOption('dump', null, InputOption::VALUE_REQUIRED, 'Path to the WordPress mysql.sql (inside the web container)'),
            new InputOption('uploads', null, InputOption::VALUE_REQUIRED, 'Path to the backup\'s wp-content/uploads folder (inside the web container)'),
            new InputOption('update', null, InputOption::VALUE_NONE, 'Replace files that differ and set slide photos and featured images again (development only)'),
            new InputOption('publish', null, InputOption::VALUE_NONE, 'Publish the files, and the pages, posts and slides that were cleanly published before'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $dump = (string) $input->getOption('dump');
        $uploads = rtrim((string) $input->getOption('uploads'), '/');
        if ($dump === '' || !is_readable($dump)) {
            $output->writeln('[STOP] --dump must name the readable WordPress mysql.sql. Nothing changed.');
            return 1;
        }
        if ($uploads === '' || !is_dir($uploads) || !glob($uploads . '/[12][0-9][0-9][0-9]', GLOB_ONLYDIR)) {
            $output->writeln('[STOP] --uploads must name the backup\'s wp-content/uploads folder (the one holding the year folders). Nothing changed.');
            return 1;
        }
        try {
            $summary = ImportWordPressTask::inDraft(fn () => $this->import($dump, $uploads, (bool) $input->getOption('update'),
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
     * The whole media import. Public for the tests, which call it (through importInDraft()) with a small dump
     * and a folder of generated images.
     *
     * @return string a one-line summary
     */
    public function import(string $dumpPath, string $uploads, bool $update, bool $publish, ?callable $log = null): string
    {
        $log ??= static function (string $line) {
        };
        $this->notes = [];
        $this->files = [];
        $this->keyBySource = [];
        $this->library = [];
        $this->uploads = $uploads;
        $this->update = $update;
        $this->counts = ['created' => 0, 'replaced' => 0, 'kept' => 0, 'records' => 0, 'references' => 0, 'slides' => 0, 'featured' => 0, 'logo' => 0, 'published' => 0,
            'addresses' => 0, 'addressesWritten' => 0, 'addressesUnmatched' => 0];

        if (!SiteTree::get()->filter('SeedKey:StartsWith', ImportWordPressTask::KEY_PREFIX . 'page-')->exists()) {
            throw new RuntimeException('no pages from the WordPress import are here. Run "vendor/bin/sake tasks:import-wordpress" first. Nothing changed.');
        }
        $wp = $this->readDump($dumpPath);
        $media = new WordPressMedia($wp['attachments'], fn (string $path) => $this->fileSize($path));

        // 1. The media library. Attachments whose own file is their source go first, so a file two attachments
        // share (an old HEIC upload and the JPEG uploaded beside it) is keyed to the one it belongs to.
        $own = $others = [];
        foreach ($media->attachmentIds() as $id) {
            $this->library[$id] = $media->librarySource($id);
            if ($this->library[$id] === $media->attachment($id)['file']) {
                $own[] = $id;
            } else {
                $others[] = $id;
            }
        }
        foreach (array_merge($own, $others) as $id) {
            $source = $this->library[$id];
            if ($source === null) {
                continue;
            }
            if (isset($this->keyBySource[$source])) {
                $this->note("attachment {$id} uses the same file as {$this->keyBySource[$source]} ({$source}); imported once");
                continue;
            }
            $this->keyBySource[$source] = self::ATTACHMENT_KEY . $id;
            $this->file($source, self::ATTACHMENT_KEY . $id, $media->attachment($id)['title'], $log);
        }

        // 2. Upload references in the pages and posts the step 5 import made.
        $changed = []; // record ID => [record, published with no unpublished changes before this run]
        $fileFor = function (array $resolved) use ($media, $log): ?array {
            $source = $resolved['source'];
            $key = $this->keyFor($source);
            $title = $resolved['attachment'] !== null && $source === ($this->library[$resolved['attachment']] ?? null)
                ? $media->attachment($resolved['attachment'])['title'] : '';
            $file = $this->file($source, $key, $title, $log);
            return $file ? self::info($file) : null;
        };
        foreach (SiteTree::get()->filter('SeedKey:StartsWith', ImportWordPressTask::KEY_PREFIX)->sort('ID') as $record) {
            $fields = $record instanceof RaceListPage ? ['Content', 'ClosingContent'] : ['Content'];
            $rewritten = false;
            foreach ($fields as $field) {
                $old = (string) $record->$field;
                $new = $media->rewrite($old, $fileFor, (string) $record->Title);
                if ($new !== $old) {
                    $rewritten = true;
                    $this->counts['references'] += substr_count($new, '[image ') - substr_count($old, '[image ')
                        + substr_count($new, '[file_link') - substr_count($old, '[file_link');
                    $record->$field = $new;
                }
            }
            if ($rewritten) {
                $changed[$record->ID] ??= [$record, self::cleanlyPublished($record)];
                $record->write();
                $this->counts['records']++;
                $log("  [rewrite] {$record->Link()}");
            }
        }

        // 3. Slide photos, featured images and the logo.
        $slides = $this->importSlides($wp['mods'], $media, $fileFor, $log);
        foreach ($this->importFeaturedImages($wp['thumbnails'], $log) as [$post, $wasClean]) {
            $changed[$post->ID] ??= [$post, $wasClean];
        }
        $logo = $this->importCompanyLogo($wp['logo'], $media, $fileFor, $log);
        foreach (array_unique($media->notes) as $note) {
            $this->note($note);
        }

        // 4. Old file addresses: every file in the backup's uploads folder, and the imported file that now stands
        // for it, so /wp-content/uploads/<path> can answer (App\Control\WordPressUploadsController).
        $this->recordOldAddresses($media);

        $files = File::get()->filter('SeedKey:StartsWith', [self::ATTACHMENT_KEY, self::UPLOAD_KEY]);
        if ($publish) {
            foreach ($files as $file) {
                if ($file->isPublished() && $file->stagesDiffer()) { // live already; --update replaced it
                    $file->publishSingle();
                }
            }
            if ($logo && (!$logo->isPublished() || $logo->stagesDiffer())) {
                $logo->publishSingle();
            }
            foreach (array_merge(array_values($changed), $slides) as [$record, $wasClean]) {
                $record = $record::get()->byID($record->ID) ?? $record; // what is in the database now
                if ($wasClean) {
                    $record->publishRecursive();
                    $this->counts['published']++;
                } elseif ($record->isPublished()) {
                    $this->note('left unpublished (it had unpublished changes before this run): ' . ($record->Title ?: $record->ClassName . ' ' . $record->ID));
                }
            }
        }

        $total = $files->count();
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)
            ->filter('SeedKey:StartsWith', [self::ATTACHMENT_KEY, self::UPLOAD_KEY])->count();
        return sprintf('%d files imported, %d replaced, %d already there (skipped; --update replaces changed ones); '
            . '%d upload references rewritten in %d pages and posts; %d slide photos, %d featured images, %d logo; '
            . '%d pages, posts and slides published%s; %d of the %d files are published, %d unpublished '
            . '(used only by drafts, or by nothing); %d old file addresses recorded (%d new or changed), %d with no '
            . 'imported file',
            $this->counts['created'], $this->counts['replaced'], $this->counts['kept'], $this->counts['references'],
            $this->counts['records'], $this->counts['slides'], $this->counts['featured'], $this->counts['logo'], $this->counts['published'],
            $publish ? '' : ' (run with --publish to publish)', $live, $total, $total - $live,
            $this->counts['addresses'], $this->counts['addressesWritten'], $this->counts['addressesUnmatched']);
    }

    // --- Old file addresses ------------------------------------------------------------------------

    /**
     * Records, for every file in the backup's year folders, the imported file its old address now stands for
     * (App\Models\WordPressUpload). Only looks files up, never imports one:
     * - the file WordPressMedia::resolve() names for the path (its attachment's file for a -WxH copy, a -scaled
     *   original or a HEIC; an edited image's unedited original where that was imported);
     * - else the file of the attachment the path belongs to (a crop, or an unedited original nothing showed);
     * - else nothing, and the address answers 404: a file that was not imported (over 20 MB, a HEIC with no JPEG
     *   copy, an upload no attachment owns and no page used).
     * A path recorded before is updated only when it now stands for another file; nothing is deleted.
     * Whether the old address redirects is decided at request time by the file: only a published file does.
     */
    private function recordOldAddresses(WordPressMedia $media): void
    {
        $notesBefore = count($media->notes);
        $existing = [];
        foreach (WordPressUpload::get() as $row) {
            $existing[$row->PathHash] = $row;
        }
        $unmatched = [];
        foreach ($this->uploadPaths() as $path) {
            $resolved = $media->resolve($path);
            $file = $resolved ? $this->existingFile($this->keyFor($resolved['source'])) : null;
            if (!$file && $resolved && $resolved['attachment'] !== null) {
                $library = $this->library[$resolved['attachment']] ?? null;
                $file = $library !== null ? $this->existingFile($this->keyFor($library)) : null;
            }
            if (!$file) {
                $unmatched[] = $path;
                continue;
            }
            $this->counts['addresses']++;
            $hash = WordPressUpload::hashPath($path);
            $row = $existing[$hash] ?? null;
            if ($row && $row->Path === $path && (int) $row->FileID === (int) $file->ID) {
                continue;
            }
            $row ??= WordPressUpload::create();
            $row->Path = $path;
            $row->PathHash = $hash;
            $row->FileID = $file->ID;
            $row->write();
            $this->counts['addressesWritten']++;
        }
        // resolve() notes why a file cannot be imported; the library and content steps already said so.
        array_splice($media->notes, $notesBefore);
        $this->counts['addressesUnmatched'] = count($unmatched);
        foreach (array_slice($unmatched, 0, 20) as $path) {
            $this->note("old address /wp-content/uploads/{$path} has no imported file; it answers 404");
        }
        if (count($unmatched) > 20) {
            $this->note(sprintf('... and %d more old addresses with no imported file', count($unmatched) - 20));
        }
    }

    /** @return list<string> every file under the uploads folder's year folders, as a path under it, sorted */
    private function uploadPaths(): array
    {
        $paths = [];
        foreach (glob($this->uploads . '/[12][0-9][0-9][0-9]', GLOB_ONLYDIR) ?: [] as $year) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($year, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $item) {
                $path = substr($item->getPathname(), strlen($this->uploads) + 1);
                if ($item->isFile() && !$item->isLink() && !preg_match('#(^|/)\.#', $path)) {
                    $paths[] = $path;
                }
            }
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** The SeedKey of the file that stands for a source path. */
    private function keyFor(string $source): string
    {
        return $this->keyBySource[$source] ?? self::UPLOAD_KEY . substr(sha1($source), 0, 12);
    }

    /** The file with this key, if this or an earlier run imported it. */
    private function existingFile(string $key): ?File
    {
        return $this->files[$key] ?? File::get()->filter('SeedKey', $key)->first();
    }

    // --- Reading -----------------------------------------------------------------------------------

    /** @return array{attachments: array<int, array>, thumbnails: array<int, int>, mods: array<string, mixed>, logo: string} */
    private function readDump(string $path): array
    {
        $tables = WordPressDump::read($path, [
            'wp_posts' => ['ID', 'post_title', 'post_type'],
            'wp_postmeta' => ['post_id', 'meta_key', 'meta_value'],
            'wp_options' => ['option_name', 'option_value'],
        ], [
            'wp_posts' => static fn ($r) => $r['post_type'] === 'attachment',
            'wp_postmeta' => static fn ($r) => in_array($r['meta_key'], self::META, true),
            'wp_options' => static fn ($r) => in_array($r['option_name'], ['theme_mods_i-max', 'wpseo_titles'], true),
        ]);
        $options = array_column($tables['wp_options'], 'option_value', 'option_name');
        $meta = [];
        foreach ($tables['wp_postmeta'] as $row) {
            $meta[(int) $row['post_id']][$row['meta_key']] ??= (string) $row['meta_value'];
        }
        $unserialize = static fn (?string $v) => is_string($v) && preg_match('/^a:\d+:/', $v) ? @unserialize($v, ['allowed_classes' => false]) : null;
        $attachments = [];
        foreach ($tables['wp_posts'] as $row) {
            $id = (int) $row['ID'];
            if (empty($meta[$id]['_wp_attached_file'])) {
                $this->note("attachment {$id} (\"{$row['post_title']}\") has no file in WordPress; skipped");
                continue;
            }
            $attachments[$id] = [
                'file' => $meta[$id]['_wp_attached_file'],
                'title' => html_entity_decode((string) $row['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'alt' => (string) ($meta[$id]['_wp_attachment_image_alt'] ?? ''),
                'metadata' => $unserialize($meta[$id]['_wp_attachment_metadata'] ?? null),
                'backup_sizes' => $unserialize($meta[$id]['_wp_attachment_backup_sizes'] ?? null),
            ];
        }
        $thumbnails = [];
        foreach ($meta as $postId => $values) {
            if (!empty($values['_thumbnail_id']) && !isset($attachments[$postId])) {
                $thumbnails[$postId] = (int) $values['_thumbnail_id'];
            }
        }
        $mods = $unserialize($options['theme_mods_i-max'] ?? null);
        $titles = $unserialize($options['wpseo_titles'] ?? null);
        $logo = is_array($titles) && is_string($titles['company_logo'] ?? null) ? $titles['company_logo'] : '';
        return ['attachments' => $attachments, 'thumbnails' => $thumbnails, 'mods' => is_array($mods) ? $mods : [], 'logo' => $logo];
    }

    /** Bytes of a file under the uploads folder, or null. Paths come from the dump: nothing outside it is read. */
    private function fileSize(string $path): ?int
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) || str_starts_with($path, '/')) {
            return null;
        }
        $full = $this->uploads . '/' . $path;
        return is_file($full) ? (int) filesize($full) : null;
    }

    // --- Files -------------------------------------------------------------------------------------

    /** The file with this key: made before (skipped, or replaced with --update when it differs) or made now. */
    private function file(string $source, string $key, string $title, callable $log): ?File
    {
        if (isset($this->files[$key])) {
            return $this->files[$key];
        }
        $path = $this->uploads . '/' . $source;
        if ($this->fileSize($source) === null) {
            return null;
        }
        $file = File::get()->filter('SeedKey', $key)->first();
        if ($file && (!$this->update || $file->getHash() === sha1_file($path))) {
            $this->counts['kept']++;
            return $this->files[$key] = $file;
        }
        $class = File::get_class_for_file_extension(pathinfo($source, PATHINFO_EXTENSION));
        if ($file) {
            $file = $file->ClassName === $class ? $file : $file->newClassInstance($class);
            $file->setFromLocalFile($path, $file->getFilename(), null, null, ['conflict' => AssetStore::CONFLICT_OVERWRITE]);
            $this->counts['replaced']++;
            $verb = 'replace';
        } else {
            $file = $class::create();
            $dir = dirname($source);
            // Stored under the name SilverStripe allows from the start. Left to File::write() to clean, a name with
            // a narrow no-break space (the Swim Smooth badge) is renamed after storing, and publishing then leaves
            // the first copy behind in the protected store.
            $name = FileNameFilter::create()->filter(basename($source));
            $file->setFromLocalFile($path, self::FOLDER . '/' . ($dir === '.' ? '' : $dir . '/') . $name, null, null,
                ['conflict' => AssetStore::CONFLICT_RENAME]);
            $file->SeedKey = $key;
            $this->counts['created']++;
            $verb = 'create';
        }
        $file->Title = trim($title) !== '' ? trim($title) : pathinfo($source, PATHINFO_FILENAME);
        $file->write();
        $log("  [{$verb}] file {$file->getFilename()}");
        return $this->files[$key] = $file;
    }

    /** @return array{id: int, url: string, image: bool, width: int, height: int, name: string} */
    private static function info(File $file): array
    {
        $image = $file instanceof Image && $file->getIsImage();
        return [
            'id' => (int) $file->ID,
            'url' => '/' . ASSETS_DIR . '/' . $file->getFilename(),
            'image' => $image,
            'width' => $image ? (int) $file->getWidth() : 0,
            'height' => $image ? (int) $file->getHeight() : 0,
            'name' => (string) $file->Name,
        ];
    }

    // --- Slides and featured images ----------------------------------------------------------------

    /** @return list<array{0: HomeSlide, 1: bool}> the slides this run changed, and whether each was cleanly published */
    private function importSlides(array $mods, WordPressMedia $media, callable $fileFor, callable $log): array
    {
        $changed = [];
        for ($i = 1; $i <= 4; $i++) {
            $slide = HomeSlide::get()->filter('SeedKey', ImportWordPressTask::KEY_PREFIX . 'slide-' . $i)->first();
            $url = trim((string) ($mods["itrans_slide{$i}_image"] ?? ''));
            if (!$slide || $url === '' || ($slide->ImageID && !$this->update)) {
                continue;
            }
            $ref = WordPressMedia::uploadsPath($url);
            $resolved = $ref ? $media->resolve($ref[0]) : null;
            $info = $resolved ? $fileFor($resolved) : null;
            if ($info === null || !$info['image']) {
                $this->note("slide {$i}: its photo {$url} is not in the backup; the slide stays hidden until an editor adds one");
                continue;
            }
            if ((int) $slide->ImageID === $info['id']) {
                continue;
            }
            $wasClean = self::cleanlyPublished($slide);
            $slide->ImageID = $info['id'];
            $slide->write();
            $changed[] = [$slide, $wasClean];
            $this->counts['slides']++;
            $log("  [slide] {$i}: {$info['name']}");
        }
        return $changed;
    }

    /** @return list<array{0: CustomBlogPost, 1: bool}> the posts this run changed, and whether each was cleanly published */
    private function importFeaturedImages(array $thumbnails, callable $log): array
    {
        $changed = [];
        foreach ($thumbnails as $postId => $attachmentId) {
            $post = CustomBlogPost::get()->filter('SeedKey', ImportWordPressTask::KEY_PREFIX . 'post-' . $postId)->first();
            if (!$post || ($post->FeaturedImageID && !$this->update)) {
                continue; // not a post the import made (trashed, or a page), or it has one already
            }
            $source = $this->library[$attachmentId] ?? null;
            $file = $source !== null && isset($this->keyBySource[$source]) ? ($this->files[$this->keyBySource[$source]] ?? null) : null;
            if (!$file instanceof Image) {
                $this->note("post \"{$post->Title}\": its featured image (attachment {$attachmentId}) is not in the backup or not an image; none set");
                continue;
            }
            if ((int) $post->FeaturedImageID === (int) $file->ID) {
                continue;
            }
            $wasClean = self::cleanlyPublished($post);
            $post->FeaturedImageID = $file->ID;
            $post->write();
            $changed[] = [$post, $wasClean];
            $this->counts['featured']++;
            $log("  [featured] {$post->Link()}: {$file->Name}");
        }
        return $changed;
    }

    /**
     * Settings > Logo from Yoast's organization logo. Kept if Settings already has one, unless --update.
     *
     * @return File|null the logo file when this run set it or found it already set to the same file
     */
    private function importCompanyLogo(string $url, WordPressMedia $media, callable $fileFor, callable $log): ?File
    {
        $url = trim($url);
        $siteConfig = SiteConfig::current_site_config();
        if ($url === '' || ($siteConfig->CompanyLogoID && !$this->update)) {
            return null;
        }
        $ref = WordPressMedia::uploadsPath($url);
        $resolved = $ref ? $media->resolve($ref[0]) : null;
        $info = $resolved ? $fileFor($resolved) : null;
        if ($info === null || !$info['image']) {
            $this->note("logo: {$url} is not in the backup; Settings > Logo left empty");
            return null;
        }
        if ((int) $siteConfig->CompanyLogoID !== $info['id']) {
            $siteConfig->CompanyLogoID = $info['id'];
            $siteConfig->write();
            $this->counts['logo']++;
            $log("  [logo] {$info['name']}");
        }
        return File::get()->byID($info['id']);
    }

    // --- Helpers -----------------------------------------------------------------------------------

    /** Published, and the draft is the live version: safe to publish again after this run's change. */
    private static function cleanlyPublished(DataObject $record): bool
    {
        return $record->isPublished() && !$record->stagesDiffer();
    }

    private function note(string $note): void
    {
        $this->notes[$note] = ($this->notes[$note] ?? 0) + 1;
    }

    /** For the tests: the notes the last run collected. @return array<string, int> */
    public function getNotes(): array
    {
        return $this->notes;
    }

    /** The tests run import() directly; it must run in the draft stage like execute() does. */
    public function importInDraft(string $dumpPath, string $uploads, bool $update, bool $publish): string
    {
        return ImportWordPressTask::inDraft(fn () => $this->import($dumpPath, $uploads, $update, $publish));
    }
}
