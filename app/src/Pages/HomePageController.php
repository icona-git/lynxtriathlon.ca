<?php

namespace App\Pages;

use Override;
use PageController;
use SilverStripe\Control\Controller;

/**
 * @extends PageController<HomePage>
 */
class HomePageController extends PageController
{
    /**
     * WordPress searched at /?s=term. A link or bookmark of that form still works: it is passed on to the
     * search page (App\Control\SearchController).
     */
    #[Override]
    protected function init()
    {
        parent::init();
        $term = $this->getRequest()->getVar('s');
        if (is_string($term) && trim($term) !== '' && !$this->getResponse()->isFinished()) {
            $this->redirect(Controller::join_links($this->SearchLink(), '?' . http_build_query(['s' => trim($term)])), 301);
        }
    }
}
