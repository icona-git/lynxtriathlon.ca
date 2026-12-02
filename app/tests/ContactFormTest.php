<?php

namespace App\Tests;

use App\Extensions\PlainTextEmailSubjectExtension;
use App\Pages\ContactPage;
use App\Tasks\SeedContactFormTask;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SpamProtection\EditableSpamProtectionField;
use SilverStripe\UserForms\Model\EditableFormField;
use SilverStripe\UserForms\Model\EditableFormField\EditableFormStep;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The contact form, as app/seed/contact-form.yml builds it: the WordPress form's fields and wording, the recipient,
 * the subject line, and a task that never touches a form someone has already built.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter ContactFormTest
 */
class ContactFormTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    public function testTheTaskBuildsTheWordPressForm(): void
    {
        $page = $this->makeContactPage();
        $this->assertSame(0, $this->runTask());

        $fields = $this->fields($page);
        $this->assertSame(['Name', 'Email', 'Subject', 'Message', 'SpamProtection'], $fields->column('Name'));
        $this->assertSame(
            ['Your Name (required)', 'Your Email (required)', 'Subject', 'Your Message', 'Spam protection'],
            $fields->column('Title')
        );
        $this->assertSame([1, 1, 0, 0, 0], array_map('intval', $fields->column('Required')));
        $this->assertSame(10, (int) $fields->find('Name', 'Message')->Rows);
        $this->assertInstanceOf(EditableSpamProtectionField::class, $fields->last());

        $page = ContactPage::get()->byID($page->ID);
        $this->assertSame('Send', $page->SubmitButtonText);
        $this->assertSame('<p>Thank you for your message. It has been sent.</p>', (string) $page->OnCompleteMessage);

        $recipients = $page->EmailRecipients();
        $this->assertSame(1, $recipients->count());
        $recipient = $recipients->first();
        $this->assertSame('coaches@lynxtriathlon.ca', $recipient->EmailAddress);
        $this->assertSame('LYNX Triathlon "$Subject"', $recipient->EmailSubject);
        $this->assertSame('Email', $recipient->SendEmailFromField()->Name);
    }

    public function testASecondRunChangesNothing(): void
    {
        $page = $this->makeContactPage();
        $this->runTask();
        $page = ContactPage::get()->byID($page->ID);
        $page->SubmitButtonText = 'Send message';
        $page->write();
        $before = $this->fields($page)->column('ID');

        $this->assertSame(0, $this->runTask());

        $this->assertSame($before, $this->fields($page)->column('ID'));
        $this->assertSame(1, ContactPage::get()->byID($page->ID)->EmailRecipients()->count());
        $this->assertSame('Send message', ContactPage::get()->byID($page->ID)->SubmitButtonText);
    }

    /**
     * A real submission (without the reCAPTCHA field, which needs keys and Google): the email goes to the club with
     * the old subject line, an apostrophe intact, and replies go to the visitor.
     */
    public function testASubmissionEmailsTheClub(): void
    {
        $page = $this->makeContactPage();
        $this->runTask();
        $this->fields($page)->find('Name', 'SpamProtection')->delete();
        ContactPage::get()->byID($page->ID)->publishRecursive();

        $form = $this->get('contact-us/');
        $this->assertSame(200, $form->getStatusCode());
        $this->assertStringContainsString('Your Name (required)', $form->getBody());

        $this->post('contact-us/Form', [
            'Name' => 'Pat Swimmer',
            'Email' => 'pat@example.com',
            'Subject' => "Mary's swim class",
            'Message' => 'Is there room on Tuesdays?',
            'action_process' => 'Send',
        ]);

        $email = $this->findEmail('coaches@lynxtriathlon.ca');
        $this->assertNotNull($email, 'no email to coaches@lynxtriathlon.ca');
        $this->assertSame('LYNX Triathlon "Mary\'s swim class"', $email['Subject']);
        $this->assertStringContainsString('website@mg.lynxtriathlon.ca', $email['From']);
        $this->assertStringContainsString('pat@example.com', $email['Headers']->get('Reply-To')->getBodyAsString());
        $this->assertStringContainsString('Is there room on Tuesdays?', $email['Content']);
    }

    public function testSubjectLinesArePlainText(): void
    {
        $this->assertSame(
            'LYNX Triathlon "Mary\'s Q&A <ride>"',
            PlainTextEmailSubjectExtension::plain('LYNX Triathlon "Mary&#039;s Q&amp;A &lt;ride&gt;"')
        );
        $this->assertSame('one two', PlainTextEmailSubjectExtension::plain("one\r\ntwo"));
    }

    /**
     * userforms' script pings the relative URL "UserDefinedFormController/ping" every 3 minutes to keep the
     * visitor's session alive. With no <base> tag that is the page's own address plus that path; it answered 404
     * until app/_config/extensions.yml mapped it to the form's ping action.
     */
    public function testTheKeepAlivePingAnswers(): void
    {
        $this->makeContactPage();

        // The script asks without the trailing slash; on the website that is one 301 to the address with it (the
        // canonical-URL middleware does not run in tests, so both are asked here).
        foreach (['contact-us/UserDefinedFormController/ping/', 'contact-us/UserDefinedFormController/ping'] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $this->assertSame('1', trim((string) $response->getBody()), $url);
        }

        // The handler matches only that path.
        $this->assertSame(404, $this->get('contact-us/UserDefinedFormController/')->getStatusCode());
    }

    private function makeContactPage(): ContactPage
    {
        $page = ContactPage::create(['Title' => 'Contact Us', 'URLSegment' => 'contact-us']);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    private function runTask(): int
    {
        $task = SeedContactFormTask::create();
        $input = new ArrayInput([], new InputDefinition($task->getOptions()));
        return $task->run($input, new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: new BufferedOutput()));
    }

    private function fields(ContactPage $page)
    {
        return EditableFormField::get()
            ->filter(['ParentID' => $page->ID, 'ParentClass' => $page->ClassName])
            ->exclude('ClassName', EditableFormStep::class)
            ->sort('Sort');
    }
}
