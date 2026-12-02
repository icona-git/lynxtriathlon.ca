<?php
namespace App\Pages;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use SilverStripe\Blog\Model\BlogPost;
use SilverStripe\Assets\File;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;
use SilverStripe\Forms\TextField;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\LinkField\Form\LinkField;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\View\Parsers\URLSegmentFilter;

/**
 * A blog post. Its address is the WordPress one, /YYYY/MM/DD/slug/, not the blog module's /blog/slug/:
 * ICONA ruled on 2026-11-30 that every post keeps its old address with no redirect.
 *
 * - RelativeLink() builds the dated address, so $Link, AbsoluteLink, the sitemap, RSS and the canonical tag
 *   all carry it.
 * - App\Control\DatedPostModelAsController answers that address (findByDatedPath()).
 * - CustomBlogPostController sends any other address of a post (/blog/slug/) to it with a 301.
 *
 * The date is the publish date in America/Edmonton, the WordPress site's timezone_string. PublishDate is
 * stored, like every SilverStripe datetime, in the PHP default timezone; the URL date converts it, so a
 * server running in UTC still prints the WordPress date. An importer writes PublishDate from WordPress's
 * post_date_gmt converted to the PHP default timezone (checked on the 2026-11-30 dump: for all 162
 * published posts, post_date equals post_date_gmt in America/Edmonton, and 33 of them carry a different
 * date in UTC).
 */
class CustomBlogPost extends BlogPost
{
    private static $db = [
        // The WordPress slug, set only when it holds characters a SilverStripe URL segment cannot (one post
        // in the 2026-11-30 inventory carries a percent-encoded emoji). While set, the address uses it.
        'LegacySlug' => 'Varchar(255)',
    ];

    private static $indexes = [
        'LegacySlug' => true,
    ];

    /** The timezone whose calendar date goes into a post's address. */
    private static $url_date_timezone = 'America/Edmonton';

    private static $class_description = 'Blog Post';
    private static $plural_name = 'Blog Posts';
    private static $singular_name = 'Blog Post';
    private static $table_name = 'CustomBlogPost';


    private static $has_one = [
        'DownloadableFile' => File::class,
        'ExternalLink' => Link::class,
    ];
    private static $owns = [
        'DownloadableFile'
    ];

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();


     $fields = parent::getCMSFields();
        $fields->removeByName(['Hero', 'ElementalArea']);

        // Don't clutter the admin for blog posts
        $fields->removeFieldFromTab('Root.Main', 'ExternalLink');
        // $fields->removeFieldFromTab('Root', 'ElementalArea');

        // Add Back the Content Field
        $fields->addFieldToTab('Root.Main', HtmlEditorField::create('Content'),'CustomSummary');

        if (!$fields->dataFieldByName('Content')) {
            $fields->addFieldToTab('Root.Main', HTMLEditorField::create('Content'), 'Metadata');
        }

        // Set Folder name and desc for Img
        $fields->dataFieldByName( 'FeaturedImage' )
            ->setFolderName( 'Blog' )
            ->setDescription('Recommended minimum size: 700 x 400');

        $fields->addFieldToTab('Root.Main', LinkField::create('ExternalLink', 'Link to External Site or Source'),'Content');

        $f = UploadField::create('DownloadableFile','Optional PDF or File for Download');
        $f->setFolderName('Blog');
        $fields->addFieldToTab('Root.Main',$f,'Content');

        // The featured image sits just above the post text, after the link and file fields, where it was while pages
        // had a blocks area (blocks are off since 2026-12-02; without this it moves up under the navigation label).
        $featured = $fields->dataFieldByName('FeaturedImage');
        if ($featured) {
            $fields->removeByName('FeaturedImage');
            $fields->addFieldToTab('Root.Main', $featured, 'Content');
        }

        // The URL segment field shows its parent's link as the prefix (/blog/); show the dated one instead.
        $parts = $this->getURLDateParts();
        $segmentField = $fields->dataFieldByName('URLSegment');
        if ($parts && $segmentField && $segmentField->hasMethod('setURLPrefix')) {
            $segmentField->setURLPrefix(Controller::join_links('/', implode('/', $parts)) . '/');
        }
        $fields->removeByName('LegacySlug');
        if ($this->LegacySlug) {
            $fields->addFieldToTab('Root.Main', TextField::create('LegacySlug', 'WordPress address slug')
                ->setDescription('Kept from WordPress because it holds characters a URL segment cannot. While this is '
                    . 'filled, the post\'s address uses it instead of the URL segment. Empty it to use the URL segment.'), 'Content');
        }

        return $fields;
    }

    // ─── Dated address ─────────────────────────────────────────────────────────

    /**
     * /YYYY/MM/DD/slug/ once the post has a publish date. Before that (an unpublished draft) it falls back
     * to the blog module's address, which only the CMS preview uses.
     */
    #[Override]
    public function RelativeLink($action = null)
    {
        $parts = $this->getURLDateParts();
        if (!$parts) {
            return parent::RelativeLink($action);
        }
        if ($action === true) {
            $action = null;
        }
        $base = Controller::join_links($parts[0], $parts[1], $parts[2], $this->getURLSlug());
        $link = Controller::join_links($base, $action);
        $this->extend('updateRelativeLink', $link, $base, $action);
        return $link;
    }

    /** ['YYYY', 'MM', 'DD'] of the publish date in url_date_timezone, or null when there is no publish date. */
    public function getURLDateParts(): ?array
    {
        $timestamp = $this->PublishDate ? $this->dbObject('PublishDate')->getTimestamp() : null;
        if (!$timestamp) {
            return null;
        }
        $local = (new DateTimeImmutable('@' . $timestamp))->setTimezone(self::urlTimezone());
        return [$local->format('Y'), $local->format('m'), $local->format('d')];
    }

    /** The last segment of the address: the WordPress slug when one is kept, else the URL segment. */
    public function getURLSlug(): string
    {
        $legacy = trim((string) $this->LegacySlug);
        return $legacy !== '' ? $legacy : (string) $this->URLSegment;
    }

    /**
     * Give the post a WordPress slug. URLSegment gets what SilverStripe can hold; when that differs from the
     * slug, LegacySlug keeps the slug so the address is unchanged. For the importer and the dev seed.
     */
    public function applyWordPressSlug(string $wpSlug): static
    {
        $wpSlug = trim($wpSlug, " /");
        $segment = URLSegmentFilter::create()->filter(rawurldecode($wpSlug));
        $this->URLSegment = $segment;
        $this->LegacySlug = self::normaliseSlug($segment) === self::normaliseSlug($wpSlug) ? null : $wpSlug;
        return $this;
    }

    /**
     * The post whose address is /$year/$month/$day/$slug/ in the current stage, or null. Strict: the date
     * parts must be zero-padded (as WordPress printed them) and the post must be viewable, so a draft, a
     * post dated in the future or a wrong date answers 404 rather than a login prompt.
     */
    public static function findByDatedPath(string $year, string $month, string $day, string $slug): ?self
    {
        if (!preg_match('/^\d{4}$/', $year) || !preg_match('/^\d{2}$/', $month) || !preg_match('/^\d{2}$/', $day)
            || !checkdate((int) $month, (int) $day, (int) $year) || $slug === '') {
            return null;
        }
        $start = new DateTimeImmutable("{$year}-{$month}-{$day} 00:00:00", self::urlTimezone());
        $end = $start->modify('+1 day');
        $serverZone = new DateTimeZone(date_default_timezone_get());
        $wanted = self::normaliseSlug($slug);
        $candidates = self::get()->filter([
            'PublishDate:GreaterThanOrEqual' => $start->setTimezone($serverZone)->format('Y-m-d H:i:s'),
            'PublishDate:LessThan' => $end->setTimezone($serverZone)->format('Y-m-d H:i:s'),
        ])->sort('ID');
        foreach ($candidates as $post) {
            if (self::normaliseSlug($post->getURLSlug()) === $wanted && $post->canView()) {
                return $post;
            }
        }
        return null;
    }

    /**
     * One spelling per slug. The hex digits of percent-encoding are case-insensitive (RFC 3986) and a browser
     * may send either case, so decode and re-encode; the slug's own letters stay case-sensitive.
     */
    public static function normaliseSlug(string $slug): string
    {
        return rawurlencode(rawurldecode($slug));
    }

    private static function urlTimezone(): DateTimeZone
    {
        return new DateTimeZone((string) (static::config()->get('url_date_timezone') ?: 'America/Edmonton'));
    }

    /** A kept WordPress slug is one path segment: no slash, query, fragment or space can enter the address. */
    #[Override]
    public function validate(): ValidationResult
    {
        $result = parent::validate();
        $legacy = (string) $this->LegacySlug;
        if ($legacy !== '' && !preg_match('/^[A-Za-z0-9%_.~-]+$/', $legacy)) {
            $result->addFieldError('LegacySlug', 'The WordPress address slug may hold only letters, digits, '
                . 'hyphens and percent-encoded characters.');
        }
        return $result;
    }

    // --- Display (the i-max theme's post list and single post) -----------------------------------

    /**
     * The publish time on the club's clock (url_date_timezone), for display. Templates print dates from
     * this, never from $PublishDate: PublishDate is stored in the server's zone, and on a server running in
     * UTC a late-evening post would show the next day's date while its address shows the right one.
     */
    public function LocalPublishDate(): ?DBDatetime
    {
        $timestamp = $this->PublishDate ? $this->dbObject('PublishDate')->getTimestamp() : null;
        if (!$timestamp) {
            return null;
        }
        $local = (new DateTimeImmutable('@' . $timestamp))->setTimezone(self::urlTimezone());
        return DBDatetime::create('LocalPublishDate')->setValue($local->format('Y-m-d H:i:s'));
    }

    /** How many words of a post the old theme showed in a list before "Read More..." (its excerpt_length). */
    private static $excerpt_words = 32;

    /**
     * The start of the post as plain text, for lists: the first excerpt_words words, as WordPress's
     * automatic excerpt cut them. ExcerptTruncated() says whether anything was left out.
     */
    public function ExcerptWords(): string
    {
        return $this->excerptParts()[0];
    }

    public function ExcerptTruncated(): bool
    {
        return $this->excerptParts()[1];
    }

    /** @return array{0: string, 1: bool} */
    private function excerptParts(): array
    {
        if ($this->excerptCache !== null) {
            return $this->excerptCache;
        }
        $limit = max(1, (int) static::config()->get('excerpt_words'));
        $plain = trim((string) preg_replace('/\s+/u', ' ', (string) $this->dbObject('Content')->Plain()));
        $words = $plain === '' ? [] : explode(' ', $plain);
        $truncated = count($words) > $limit;
        return $this->excerptCache = [implode(' ', array_slice($words, 0, $limit)), $truncated];
    }

    private ?array $excerptCache = null;

    #[Override]
    protected function bodyTypeClasses(): array
    {
        return ['single', 'single-post'];
    }

    public function HeroContent()
    {
        return $this->Parent()->HeroContent;
    }

    // Next / Prev Navigation (like wordpress)
    /**
     * @return DataObject
     */
    public function getNextPost()
    {
        return CustomBlogPost::get()
            ->filter([
                'ParentID' => $this->ParentID,
                'PublishDate:GreaterThanOrEqual' => $this->PublishDate
            ])
            ->exclude(['ID' => $this->ID])->sort(['PublishDate' => 'ASC'])
            ->first();
    }

    /**
     * @return DataObject
     */
    public function getPreviousPost()
    {
        return CustomBlogPost::get()
            ->filter([
                'ParentID' => $this->ParentID,
                'PublishDate:LessThanOrEqual' => $this->PublishDate
            ])
            ->exclude(['ID' => $this->ID])->sort(['PublishDate' => 'DESC'])
            ->first();
    }
}
