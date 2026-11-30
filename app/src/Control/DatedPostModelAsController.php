<?php

namespace App\Control;

use App\Pages\CustomBlogPost;
use Override;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Model\SiteTree;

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
 * date in America/Edmonton, exact slug) and is served there directly, with no redirect, or answers 404.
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
