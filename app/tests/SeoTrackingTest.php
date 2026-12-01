<?php

namespace App\Tests;

use Page;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Image;
use SilverStripe\Control\Director;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Checklist step 8: Google Tag Manager in the page shell, the robots.txt sitemap line and the business schema
 * (SportsClub, with the name, logo and profiles WordPress's Yoast printed).
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter SeoTrackingTest
 */
class SeoTrackingTest extends FunctionalTest
{
    protected $usesDatabase = true;

    private const GTM = 'GTM-NMRHCD3';

    private const FACEBOOK = 'https://www.facebook.com/pages/LYNX-Triathlon/356916364370973';
    private const INSTAGRAM = 'https://www.instagram.com/lynxtriathlon/';
    private const YOUTUBE = 'https://www.youtube.com/@lynxtriathlon';

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('SeoTrackingTest');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testGoogleTagManagerLoadsOnceInTheHeadAndOnceAfterTheBodyTag(): void
    {
        $html = $this->get($this->makePage('About', 'about')->Link())->getBody();

        $head = strstr($html, '</head>', true);
        $this->assertNotFalse($head);
        $this->assertStringContainsString("})(window,document,'script','dataLayer','" . self::GTM . "');</script>", $head);
        $this->assertLessThan(strpos($head, '<meta charset="utf-8">'), strpos($head, 'gtm.js'), 'the container loads first in the head');
        $this->assertLessThan(1024, strpos($html, '<meta charset="utf-8">'), 'the charset stays within the first 1024 bytes');
        $this->assertMatchesRegularExpression('#<body [^>]*>\s*<!-- Google Tag Manager \(noscript\) -->\s*<noscript><iframe src="https://www\.googletagmanager\.com/ns\.html\?id='
            . self::GTM . '"\s+height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>#', $html);
        $this->assertSame(2, substr_count($html, self::GTM), 'one script, one noscript: never loaded twice');
        $this->assertStringNotContainsString('UA-143247872', $html, 'the dead Universal Analytics tag is not carried over');
        $this->assertStringNotContainsString('gtag/js', $html);
    }

    public function testRobotsTxtNamesTheSitemapOnTheApex(): void
    {
        $robots = (string) file_get_contents(PUBLIC_PATH . '/robots.txt');
        preg_match_all('/^Sitemap:.*$/mi', $robots, $lines);
        $this->assertSame(['Sitemap: https://lynxtriathlon.ca/sitemap.xml'], $lines[0], 'one sitemap line, on the canonical host (WordPress siteurl)');
        foreach (['Disallow: /admin/', 'Disallow: /Security/', 'Disallow: /dev/'] as $rule) {
            $this->assertStringContainsString($rule, $robots);
        }
    }

    public function testTheBusinessNodeIsTheClubAsYoastNamedIt(): void
    {
        $logo = Image::create();
        $logo->setFromString($this->png(295, 168), 'Uploads/2018/08/image001.png');
        $logo->write();
        $logo->publishSingle();
        $config = SiteConfig::current_site_config();
        $config->update([
            'Title' => 'LYNX TRIATHLON',
            'Tagline' => 'SWIM ● BIKE ● RUN ● CONNECT',
            'SEOSocialInstagram' => self::INSTAGRAM,
            'YouTubeURL' => self::YOUTUBE,
            'CompanyLogoID' => $logo->ID,
        ])->write();

        $html = $this->get($this->makePage('About', 'about')->Link())->getBody();
        $graph = $this->graph($html);
        $base = Director::absoluteBaseURL();

        $club = $graph['Organization'];
        $this->assertSame('SportsClub', $club['@type']);
        $this->assertSame('Lynx Triathlon', $club['name'], 'the organization name Yoast printed');
        $this->assertSame($base, $club['url']);
        $this->assertSame(['Calgary', 'Alberta'], $club['areaServed']);
        $this->assertSame([self::INSTAGRAM, self::YOUTUBE, self::FACEBOOK], $club['sameAs']);
        $this->assertSame('ImageObject', $club['logo']['@type']);
        $this->assertSame(Director::absoluteURL($logo->getURL()), $club['logo']['url'], 'an absolute logo URL');
        $this->assertStringStartsWith($base, $club['logo']['contentUrl']);
        $this->assertSame([295, 168], [$club['logo']['width'], $club['logo']['height']]);
        $this->assertSame('en-CA', $club['logo']['inLanguage']);
        $this->assertSame('Lynx Triathlon', $club['logo']['caption']);
        $this->assertSame(['@id' => $club['logo']['@id']], $club['image'], 'the club\'s image is its logo');
        $this->assertSame('LYNX TRIATHLON', $graph['WebSite']['name'], 'the site keeps the title it had');

        // The Facebook page is in the schema only: the header shows Instagram and YouTube, as WordPress did.
        $this->assertStringContainsString('genericon-instagram', $html);
        $this->assertStringContainsString('genericon-youtube', $html);
        $this->assertStringNotContainsString('genericon-facebook', $html);

        // Set in Settings as well, it is listed once.
        $config->SEOSocialFacebook = self::FACEBOOK;
        $config->write();
        $club = $this->graph($this->get('/about/')->getBody())['Organization'];
        $this->assertSame([self::FACEBOOK, self::INSTAGRAM, self::YOUTUBE], $club['sameAs']);
    }

    public function testWithNoLogoTheBusinessNodeHasNone(): void
    {
        $club = $this->graph($this->get($this->makePage('About', 'about')->Link())->getBody())['Organization'];
        $this->assertSame('Lynx Triathlon', $club['name']);
        $this->assertArrayNotHasKey('logo', $club);
        $this->assertArrayNotHasKey('image', $club);
    }

    /** @return array<string, array> the page's JSON-LD nodes by their first @type, the business node under 'Organization' */
    private function graph(string $html): array
    {
        $this->assertSame(1, preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m), 'one JSON-LD block');
        $nodes = [];
        foreach (json_decode($m[1][0], true, 512, JSON_THROW_ON_ERROR)['@graph'] as $node) {
            $type = (array) $node['@type'];
            $key = str_ends_with((string) ($node['@id'] ?? ''), '#organization') ? 'Organization' : $type[0];
            $nodes[$key] = $node;
        }
        return $nodes;
    }

    private function makePage(string $title, string $segment): Page
    {
        $page = Page::create(['Title' => $title, 'URLSegment' => $segment]);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
