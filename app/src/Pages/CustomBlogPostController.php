<?php

namespace App\Pages;

use Override;
use SilverStripe\Blog\Model\BlogPostController;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;

/**
 * @extends BlogPostController<CustomBlogPost>
 */
class CustomBlogPostController extends BlogPostController
{
    /**
     * A post is still reachable under its blog (/blog/slug/), because the page tree nests it there. That
     * address was never public on the WordPress site, and serving the post there as well would be a second
     * copy of every post, so it answers a 301 to the dated address. The dated address itself arrives
     * through App\Control\DatedPostModelAsController, which has already checked the date and the slug, so
     * a request whose first segment is a four-digit year is left alone.
     */
    #[Override]
    protected function init()
    {
        parent::init();
        if ($this->getResponse()->isFinished()) {
            return;
        }
        $post = $this->data();
        if (!$post instanceof CustomBlogPost || !$post->getURLDateParts()) {
            return;
        }
        $first = explode('/', trim((string) $this->getRequest()->getURL(), '/'), 2)[0];
        if (preg_match('/^\d{4}$/', $first)) {
            return;
        }
        $target = Director::absoluteURL($post->Link());
        $vars = $this->getRequest()->getVars();
        unset($vars['url']);
        if ($vars) {
            $target = Controller::join_links($target, '?' . http_build_query($vars));
        }
        $this->redirect($target, 301);
    }
}
