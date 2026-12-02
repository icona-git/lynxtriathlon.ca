<?php

namespace App\Control;

use App\Import\WordPressSlug;
use App\Pages\CustomBlog;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\Blog\Model\BlogTag;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Old WordPress blog addresses outside the blog page itself (app/_config/routes.yml), each a 301:
 *
 * - /category/<slug>/ and /tag/<slug>/ to the blog's /blog/category/<segment>/ and /blog/tag/<segment>/. The term
 *   is matched by name (App\Import\WordPressSlug), because the blog rebuilds every segment from its name on each
 *   post save; a term whose own segment equals the slug also matches, so a term added later answers too.
 *   /page/N/ after it becomes ?start= (WordPress and the blog both show ten posts a page) and /feed/ the term's
 *   RSS feed.
 * - /feed/, WordPress's site feed, to the blog's RSS feed.
 * - /search/, with any term after it or in ?s=, to the home page: the site has no search (removed 2026-12-02).
 *
 * Anything else under these addresses answers 404 (and CMS > Redirects still gets its chance at it).
 * The rule's "Kind" option (category, tag, feed or search) says which address this is.
 */
class WordPressRedirectController extends Controller
{
    private static $url_handlers = [
        '$Slug/$Sub/$Number' => 'handleRedirect',
    ];

    private static $allowed_actions = [
        'handleRedirect',
    ];

    public function handleRedirect(HTTPRequest $request): HTTPResponse
    {
        $kind = (string) ($request->routeParams()['Kind'] ?? '');
        $target = null;
        if ($request->remaining() === '' && !$request->getExtension()) {
            $target = match ($kind) {
                'feed' => $this->feedTarget($request),
                'category', 'tag' => $this->termTarget($kind, $request),
                // The term is dropped: the home page has nothing to do with it.
                'search' => '/',
                default => null,
            };
        }
        if ($target === null) {
            return $this->httpError(404, 'The requested page could not be found.');
        }
        return $this->redirect(Director::absoluteURL($target), 301);
    }

    /** /feed/ only: WordPress's comment feeds and the rest have no counterpart. */
    private function feedTarget(HTTPRequest $request): ?string
    {
        if ((string) $request->param('Slug') !== '') {
            return null;
        }
        $blog = self::blog();
        return $blog ? $blog->Link('rss') : null;
    }

    private function termTarget(string $kind, HTTPRequest $request): ?string
    {
        $slug = (string) $request->param('Slug');
        $sub = (string) $request->param('Sub');
        $number = (string) $request->param('Number');
        $blog = self::blog();
        if ($slug === '' || !$blog) {
            return null;
        }
        $term = self::findTerm($blog, $kind, $slug);
        if (!$term) {
            return null;
        }
        $link = (string) $term->getLink();
        if ($sub === '' && $number === '') {
            return $link;
        }
        if ($sub === 'feed' && $number === '') {
            return Controller::join_links($link, 'rss');
        }
        if ($sub === 'page' && preg_match('/^[1-9]\d{0,4}$/', $number)) {
            $start = ((int) $number - 1) * (int) $blog->PostsPerPage;
            return $start > 0 ? Controller::join_links($link, '?start=' . $start) : $link;
        }
        return null;
    }

    /**
     * The blog category or tag an old WordPress slug names: the term whose name WordPress would have made that
     * slug from, else the term whose own URL segment is the slug.
     */
    public static function findTerm(CustomBlog $blog, string $kind, string $slug): BlogCategory|BlogTag|null
    {
        $slug = WordPressSlug::normalise($slug);
        $terms = $kind === 'category' ? $blog->Categories() : $blog->Tags();
        $bySegment = null;
        foreach ($terms as $term) {
            if (WordPressSlug::fromName((string) $term->Title) === $slug) {
                return $term;
            }
            if ($bySegment === null && strtolower((string) $term->URLSegment) === $slug) {
                $bySegment = $term;
            }
        }
        return $bySegment;
    }

    /** The site's blog page (there is one), in the stage of the request. */
    public static function blog(): ?CustomBlog
    {
        return CustomBlog::get()->sort('ID')->first();
    }
}
