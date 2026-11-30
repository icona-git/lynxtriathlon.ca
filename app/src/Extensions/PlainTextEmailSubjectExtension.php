<?php

namespace App\Extensions;

use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Extension;

/**
 * Keeps a form email's subject line plain text.
 *
 * userforms fills merge fields ($Subject in a recipient's Email subject) with HTML-escaped values, which suits the
 * HTML body but not a subject line: a visitor's subject "Mary's swim class" arrived as "Mary&#039;s swim class". This
 * turns the entities back into the characters they stand for and folds any line breaks or control characters into a
 * space. Applied to SilverStripe\UserForms\Control\UserDefinedFormController in app/_config/extensions.yml.
 *
 * @extends Extension<\SilverStripe\UserForms\Control\UserDefinedFormController>
 */
class PlainTextEmailSubjectExtension extends Extension
{
    /** userforms' hook, called once per recipient after the subject is set and before the email is sent. */
    protected function updateEmail(Email $email, $recipient, $emailData): void
    {
        $subject = $email->getSubject();
        if ($subject === null || $subject === '') {
            return;
        }
        $email->setSubject(self::plain($subject));
    }

    public static function plain(string $subject): string
    {
        $text = html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
    }
}
