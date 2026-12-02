<?php

namespace App\Tests;

use SilverStripe\Control\Director;
use SilverStripe\Dev\SapphireTest;

/**
 * Follow-up 8 after launch: the SEO module's CMS script asks for client/lang/en-CA/ and en-US/translation.json, and
 * the module ships only en and de. public/.htaccess serves the en file at both. PHPUnit cannot run Apache, so this
 * checks the rule's place and its target; the runbook's probe checks the answer on the server.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter SeoTranslationRewriteTest
 */
class SeoTranslationRewriteTest extends SapphireTest
{
    public function testEnCaAndEnUsAreServedTheEnglishFile(): void
    {
        $htaccess = (string) file_get_contents(Director::publicFolder() . '/.htaccess');
        $rule = 'RewriteRule ^_resources/vendor/syntro/silverstripe-seo/client/lang/en-(CA|US)/translation\.json$ '
            . '_resources/vendor/syntro/silverstripe-seo/client/lang/en/translation.json [L]';
        $at = strpos($htaccess, $rule);
        $this->assertNotFalse($at, 'the rewrite is in public/.htaccess');
        $this->assertLessThan(strpos($htaccess, 'RewriteRule .* index.php'), $at, 'before the catch-all that hands missing files to SilverStripe');

        // The target is the module's own English file (vendor-expose copies client/ to public/_resources/).
        $english = Director::baseFolder() . '/vendor/syntro/silverstripe-seo/client/lang/en/translation.json';
        $this->assertFileExists($english);
        $this->assertIsArray(json_decode((string) file_get_contents($english), true));
        $this->assertFileDoesNotExist(Director::baseFolder() . '/vendor/syntro/silverstripe-seo/client/lang/en-CA/translation.json', 'if the module ever ships en-CA, drop the rule');
    }
}
