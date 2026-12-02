<?php

namespace App\Tests;

use App\Forms\SpamProtectionFieldValidator;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use UndefinedOffset\NoCaptcha\Forms\NocaptchaField;

/**
 * Follow-up 8 after launch: the spam check's line for each submission goes to spam-protection.log in the project
 * root, not to PHP's error_log() (which showed on the server as "proxy_fcgi:error"). A field that already holds
 * Google's verdict stands in for the real one, so the test never calls Google.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter SpamProtectionLogTest
 */
class SpamProtectionLogTest extends SapphireTest
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = TEMP_PATH . '/spam-log-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testTheLogFileIsInTheProjectRootByDefault(): void
    {
        $this->assertSame('spam-protection.log', Config::inst()->get(SpamProtectionFieldValidator::class, 'log_file'));
    }

    public function testEachCheckWritesOneLineToItsOwnFile(): void
    {
        $file = $this->dir . '/spam-protection.log';
        Config::modify()->set(SpamProtectionFieldValidator::class, 'log_file', $file);
        $errorLog = $this->dir . '/php-error.log';
        $previous = ini_set('error_log', $errorLog);
        try {
            $this->assertTrue($this->check(['success' => true, 'score' => 0.9, 'error-codes' => []]));
            $this->assertFalse($this->check(['success' => false, 'score' => 0.1, 'error-codes' => ['low-score']]));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $this->assertCount(2, $lines);
        $this->assertMatchesRegularExpression('#^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC\] spam-protection: captcha check fields=1 names=Captcha mechanism=reused-existing-verdict ok=true token_len=0 google=\{"success":true,"score":0\.9,"error-codes":\[\]\}$#', $lines[0]);
        $this->assertStringContainsString('ok=false', $lines[1]);
        $this->assertFileDoesNotExist($errorLog, 'nothing goes to PHP\'s error log');
    }

    public function testALogThatCannotBeWrittenFallsBackToTheErrorLog(): void
    {
        Config::modify()->set(SpamProtectionFieldValidator::class, 'log_file', $this->dir . '/no-such-folder/spam-protection.log');
        $errorLog = $this->dir . '/php-error.log';
        $previous = ini_set('error_log', $errorLog);
        try {
            $this->assertTrue($this->check(['success' => true, 'score' => 0.7]));
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $this->assertStringContainsString('spam-protection: captcha check fields=1', (string) file_get_contents($errorLog));
    }

    /** Runs the validator over a form whose reCAPTCHA field already holds Google's answer. */
    private function check(array $verdict): bool
    {
        $field = new class ('Captcha') extends NocaptchaField {
            public function setVerdict(array $verdict): void
            {
                $this->verifyResponse = $verdict;
            }
        };
        $field->setVerdict($verdict);
        $form = Form::create(null, 'Form', FieldList::create($field), FieldList::create());
        $validator = SpamProtectionFieldValidator::create();
        $validator->setForm($form);
        return $validator->php([]);
    }
}
