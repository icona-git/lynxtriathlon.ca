<?php

namespace App\Control;

use App\Pages\CustomBlogPost;
use Override;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;

/**
 * The CMS's catch-all page router, taught the WordPress post address /YYYY/MM/DD/slug/.
 *
 * Swapped in for ModelAsController by app/_config/routes.yml, so it runs only where the framework's own
 * catch-all rule ('$URLSegment//$Action/$ID/$OtherID') would: every route registered before it (/admin,
 * /dev, /Security, /sitemap.xml, /graphql, ...) is untouched. Within the catch-all it acts only when the
 * first segment is a four-digit year AND no top-level page has that URL segment; everything else goes to
 * the stock router unchanged.
 *
 * A year path either resolves to a viewable post (CustomBlogPost::findByDatedPath(): exact zero-padded
 * date in America/Edmonton, exact slug) and is served there directly, with no redirect; or is a WordPress
 * date archive (/YYYY/, /YYYY/MM/, /YYYY/MM/DD/) and answers a 301 to the blog's archive of that period
 * (archiveLink()); or answers 404.
 */
class DatedPostModelAsController extends ModelAsController
{
    #[Override]
    public function getNestedController(): ContentController
    {
        $request = $this->getRequest();
        $year = (string) $request->param('URLSegment');
        if (!preg_match('/^\d{4}$/', $year) || $this->topLevelPageExists($year)) {
            return parent::getNestedController();
        }

        $post = CustomBlogPost::findByDatedPath(
            $year,
            (string) $request->param('Action'),
            (string) $request->param('ID'),
            (string) $request->param('OtherID')
        );
        if (!$post) {
            $archive = $this->archiveLink($year, $request);
            if ($archive !== null) {
                throw new HTTPResponse_Exception(HTTPResponse::create()->redirect(Director::absoluteURL($archive), 301));
            }
            $this->httpError(404, 'The requested page could not be found.');
        }

        // The catch-all rule consumed the year; month, day and slug are still on the request. Consume them
        // the way ContentController does when it descends into a child page, so the post controller sees
        // only what follows the slug (normally nothing: its index action).
        for ($i = 0; $i < 3; $i++) {
            $request->shiftAllParams();
            $request->shift();
        }
        return ModelAsController::controller_for($post);
    }

    /**
     * WordPress's date archives, /YYYY/, /YYYY/MM/ and /YYYY/MM/DD/, each optionally followed by page/N/: the
     * blog's archive of the same period (/blog/archive/YYYY/MM/DD/, ?start= for a later page), or null when that
     * archive lists no post, or not that many, which is when WordPress answered 404 too. The footer's Archives
     * list on the WordPress site linked the monthly ones from every page.
     */
    private function archiveLink(string $year, HTTPRequest $request): ?string
    {
        if ($request->getExtension()
            || !preg_match('#^(?:(\d{1,2})(?:/(\d{1,2}))?)?(?:(?:^|/)page/([1-9]\d{0,4}))?$#', $request->remaining(), $m)) {
            return null;
        }
        $month = (int) ($m[1] ?? 0);
        $day = (int) ($m[2] ?? 0);
        $page = (int) ($m[3] ?? 0);
        if ((($m[1] ?? '') !== '' && ($month < 1 || $month > 12)) || ($day && !checkdate($month, $day, (int) $year))) {
            return null;
        }
        $blog = WordPressRedirectController::blog();
        if (!$blog) {
            return null;
        }
        $start = $page > 1 ? ($page - 1) * (int) $blog->PostsPerPage : 0;
        if ($blog->getArchivedBlogPosts((int) $year, $month ?: null, $day ?: null)->count() <= $start) {
            return null;
        }
        $link = Controller::join_links($blog->Link('archive'), $year, $month ? sprintf('%02d', $month) : '', $day ? sprintf('%02d', $day) : '');
        return $start ? Controller::join_links($link, '?start=' . $start) : $link;
    }

    /** A real top-level page called "2018" keeps its address. Same lookup as ModelAsController. */
    private function topLevelPageExists(string $segment): bool
    {
        $conditions = ['URLSegment' => rawurlencode($segment)];
        if (SiteTree::config()->get('nested_urls')) {
            $conditions['ParentID'] = 0;
        }
        return SiteTree::get()->filter($conditions)->exists();
    }
}
