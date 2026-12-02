<?php

namespace App\Tests;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Settings shows only fields that print somewhere on this site.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter SiteConfigFieldsTest
 */
class SiteConfigFieldsTest extends SapphireTest
{
    protected $usesDatabase = true;

    /**
     * The starter's contact banner prints only on law-firm page types this site never uses, so its tab is gone
     * (Dave, 2026-12-02). Contact Info and the SEO fields, which do print, stay.
     */
    public function testNoContactBannerTab(): void
    {
        $fields = SiteConfig::current_site_config()->getCMSFields();

        $this->assertNull($fields->findTab('Root.ContactBanner'));
        foreach (['BookingBannerTitle', 'BookingBannerBody', 'BookingBannerButtonText', 'BookingBannerDisclaimer'] as $name) {
            $this->assertNull($fields->dataFieldByName($name), $name);
        }

        foreach (['StreetAddress', 'City', 'Email', 'Phone', 'ShareImage', 'YouTubeURL'] as $name) {
            $this->assertNotNull($fields->dataFieldByName($name), $name);
        }
    }
}
