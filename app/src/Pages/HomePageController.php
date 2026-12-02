<?php

namespace App\Pages;

use PageController;

/**
 * The home page needs nothing beyond PageController. WordPress searched at /?s=term; the site has no search
 * (removed 2026-12-02), so that address is simply the home page and the term is ignored.
 *
 * @extends PageController<HomePage>
 */
class HomePageController extends PageController
{
}
