<?php

namespace App\Pages;

use DateTimeImmutable;
use IntlDateFormatter;
use Override;
use SilverStripe\Blog\Model\BlogController;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * The blog index and its filtered views (a category, a tag, a month), dressed as the i-max theme dressed
 * them: the title bar reads "Category Archives: ...", "Monthly Archives: ..." and so on, and <body>
 * carries "archive" in place of "blog" on a filtered view.
 *
 * @extends BlogController<CustomBlog>
 */
class CustomBlogController extends BlogController
{
    private static $url_handlers = [
        'page/$PageNumber!' => 'wordpressPage',
    ];

    private static $allowed_actions = [
        'wordpressPage',
    ];

    /**
     * How many posts a feed lists (/blog/rss/, and rss/ after a category or tag): the newest ones, as on the
     * WordPress site, whose 2026-11-30 backup has posts_per_rss = 10 and rss_use_excerpt = 0 (each item in full).
     */
    private static $rss_posts_limit = 10;

    /**
     * Every feed the blog module serves passes through here. Unlimited, the feed rendered all 162 posts in full:
     * on a cold image cache (after a flush or a deploy) that one request read the size of every image in them and
     * ran ImageMagick out of its per-process resources, so it answered 500 and the retry 200.
     */
    #[Override]
    protected function rssFeed($blogPosts, $link)
    {
        $limit = (int) static::config()->get('rss_posts_limit');
        return parent::rssFeed($limit > 0 ? $blogPosts->limit($limit) : $blogPosts, $link);
    }

    /**
     * WordPress's later pages of the blog, /blog/page/N/, answer a 301 to the same page of this list
     * (/blog/?start=...): WordPress and the blog both show ten posts a page. Past the last page, 404, as on
     * WordPress.
     */
    public function wordpressPage(HTTPRequest $request): HTTPResponse
    {
        $number = (string) $request->param('PageNumber');
        if ($request->remaining() !== '' || $request->getExtension() || !preg_match('/^[1-9]\d{0,4}$/', $number)) {
            return $this->httpError(404, 'The requested page could not be found.');
        }
        $start = ((int) $number - 1) * (int) $this->data()->PostsPerPage;
        if ($start > 0 && $this->data()->getBlogPosts()->count() <= $start) {
            return $this->httpError(404, 'The requested page could not be found.');
        }
        $link = $this->data()->Link();
        return $this->redirect(Director::absoluteURL($start ? Controller::join_links($link, '?start=' . $start) : $link), 301);
    }

    /** True on a category, tag, date or author view; false on the plain index. */
    public function IsArchiveView(): bool
    {
        return (bool) ($this->getCurrentCategory() || $this->getCurrentTag() || $this->getArchiveYear()
            || $this->getCurrentProfile());
    }

    /**
     * The title bar heading, with the old theme's wording. On the plain index it is the page's Hero Title
     * (on the WordPress site: "Welcome to the LYNX Triathlon Blog"), else the page title.
     */
    public function TitleBarText(): string
    {
        $category = $this->getCurrentCategory();
        if ($category) {
            return 'Category Archives: ' . $category->Title;
        }
        $year = (int) $this->getArchiveYear();
        if ($year) {
            $month = (int) $this->getArchiveMonth();
            $day = (int) $this->getArchiveDay();
            if ($month && $day) {
                return 'Daily Archives: ' . self::formatDate($year, $month, $day, 'MMMM d, y');
            }
            if ($month) {
                return 'Monthly Archives: ' . self::formatDate($year, $month, 1, 'MMMM y');
            }
            return 'Yearly Archives: ' . $year;
        }
        if ($this->getCurrentTag() || $this->getCurrentProfile()) {
            return 'Archives';
        }
        return $this->data()->TitleBarText();
    }

    public function BodyClasses(): string
    {
        $classes = $this->data()->BodyClasses();
        if ($this->IsArchiveView()) {
            $classes = preg_replace('/^blog\b/', 'archive', $classes);
        }
        return (string) $classes;
    }

    private static function formatDate(int $year, int $month, int $day, string $pattern): string
    {
        if (!checkdate($month, $day, $year)) {
            return (string) $year;
        }
        $formatter = new IntlDateFormatter('en_CA', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern);
        return (string) $formatter->format(new DateTimeImmutable(sprintf('%04d-%02d-%02d 12:00:00 UTC', $year, $month, $day)));
    }
}
