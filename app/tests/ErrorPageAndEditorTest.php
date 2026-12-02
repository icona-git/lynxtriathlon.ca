<?php

namespace App\Tests;

use SilverStripe\Control\Director;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\TinyMCE\TinyMCEConfig;

/**
 * Follow-up 5 after launch: the 404 page in the old theme's design, and a CMS editor that looks like the site and
 * offers no stray styles.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter ErrorPageAndEditorTest
 */
class ErrorPageAndEditorTest extends FunctionalTest
{
    protected $usesDatabase = true;

    public function testThe404PageIsTheOldThemes(): void
    {
        $page = ErrorPage::create([
            'Title' => 'Page not found',
            'URLSegment' => 'page-not-found',
            'ErrorCode' => 404,
            'Content' => '<p>Text an editor typed in the CMS.</p>',
        ]);
        $page->write();
        $page->publishSingle();

        $response = $this->get('/no-such-page/');
        $this->assertSame(404, $response->getStatusCode());
        $body = (string) $response->getBody();

        $this->assertStringContainsString('<body class="error404 ', $body);
        // i-max 404.php, verbatim, less "Maybe try a search?" and the search box.
        $this->assertStringContainsString('<h1 class="page-title">Not found</h1>', $body);
        $this->assertStringContainsString('<h2>This is somewhat embarrassing, isn&rsquo;t it?</h2>', $body);
        $this->assertStringContainsString('<p>It looks like nothing was found at this location.</p>', $body);
        $this->assertStringNotContainsString('Maybe try a search', $body);
        // The red bar is there, empty, as WordPress printed it; the page's one h1 is "Not found".
        $this->assertStringContainsString('<div class="iheader nx-titlebar">' . "\n\t" . '<div class="titlebar"></div>', $body);
        $this->assertSame(1, substr_count($body, '<h1'));
        // Neither the CMS text nor the framework's dev-mode "Error detail" line is printed.
        $this->assertStringNotContainsString('Text an editor typed', $body);
        $this->assertStringNotContainsString('Error detail', $body);
    }

    public function testThe500PageKeepsTheDefaultLayout(): void
    {
        $page = ErrorPage::create(['Title' => 'Server error', 'URLSegment' => 'server-error', 'ErrorCode' => 500, 'Content' => '<p>Sorry, a problem.</p>']);
        $page->write();
        $page->publishSingle();

        $body = (string) ErrorPage::response_for(500)->getBody();
        $this->assertStringContainsString('<h1 class="entry-title">Server error</h1>', $body);
        $this->assertStringContainsString('<p>Sorry, a problem.</p>', $body);
        $this->assertStringNotContainsString('Not found', $body);
    }

    public function testTheEditorOffersNoStrayStylesAndAlignsAsTheSiteDoes(): void
    {
        $config = TinyMCEConfig::get('cms');
        $this->assertArrayNotHasKey('importcss', $config->getPlugins(), 'importcss put every stylesheet class in the Styles menu');
        $this->assertContains('themes/app-theme/css/dist/editor.css', $config->getContentCSS());

        $editor = (string) file_get_contents(Director::baseFolder() . '/themes/app-theme/css/dist/editor.css');
        $site = (string) file_get_contents(Director::baseFolder() . '/themes/app-theme/css/dist/site.css');
        // The starter's law-firm styles are gone; the site's text colour, link colour and font are in.
        $this->assertStringNotContainsString('.btn', $editor);
        $this->assertStringNotContainsString('#C3964B', strtoupper($editor));
        $this->assertStringContainsString('color:#575757', $editor);
        $this->assertStringContainsString('color:#d33', $editor);
        $this->assertStringContainsString('font-family:"Open Sans"', $editor);
        // The editor's alignment classes work on the site as in the editor.
        foreach (['.text-center{text-align:center', 'img.left', 'img.right', 'img.center', 'img.leftAlone', '.captionImage'] as $rule) {
            $this->assertStringContainsString($rule, $editor, $rule);
            $this->assertStringContainsString('.entry-content ' . $rule, $site, $rule);
        }
    }
}
