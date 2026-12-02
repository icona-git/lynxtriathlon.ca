<?php

namespace App\Tests;

use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ErrorPage\ErrorPage;

/**
 * The static error pages (public/assets/error-404.html, error-500.html) are written on the command line by
 * tasks:my-task, where the site's absolute base URL is http://. The header's home link printed that address, so
 * the copies on the live site linked to http://lynxtriathlon.ca/. The link is root-relative now.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter ErrorPageLinksTest
 */
class ErrorPageLinksTest extends FunctionalTest
{
    protected $usesDatabase = true;

    public function testTheHomeLinkIsRootRelative(): void
    {
        $page = ErrorPage::create(['Title' => 'Page not found', 'URLSegment' => 'page-not-found', 'ErrorCode' => 404]);
        $page->write();
        $page->publishSingle();

        $body = (string) ErrorPage::response_for(404)->getBody();
        $this->assertStringContainsString('class="home-link" href="/"', $body);
        $this->assertDoesNotMatchRegularExpression('#class="home-link" href="https?://#', $body);

        // Every other page prints the same header.
        $this->assertStringContainsString('class="home-link" href="/"', (string) $this->get('/page-not-found/')->getBody());
    }
}
