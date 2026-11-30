<?php

namespace App\Tasks;

use RuntimeException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\SpamProtection\EditableSpamProtectionField;
use SilverStripe\UserForms\Model\EditableFormField;
use SilverStripe\UserForms\Model\EditableFormField\EditableEmailField;
use SilverStripe\UserForms\Model\EditableFormField\EditableFieldGroup;
use SilverStripe\UserForms\Model\EditableFormField\EditableFieldGroupEnd;
use SilverStripe\UserForms\Model\EditableFormField\EditableFormStep;
use SilverStripe\UserForms\Model\EditableFormField\EditableMultipleOptionField;
use SilverStripe\UserForms\Model\Recipient\EmailRecipient;
use SilverStripe\UserForms\Model\UserDefinedForm;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds the contact form on /contact-us/ from app/seed/contact-form.yml: its fields, the spam check, the email
 * recipient, and the page's button text and thank-you message. The file holds the WordPress site's form as it was.
 *
 *   vendor/bin/sake tasks:seed-contact-form              drafts only
 *   vendor/bin/sake tasks:seed-contact-form --publish    also publishes the page (and with it the form fields)
 *
 * Run it after the Contact Us page exists (the WordPress import creates it).
 *
 * Safe by default and on every re-run: fields are added only to a form that has none yet (apart from the first step
 * userforms creates itself), a recipient only when the form has none, and a page setting only while it is empty or
 * still holds the value userforms gives a new form. Once the form exists it belongs to the editor; the task never
 * changes or deletes a field, a recipient or a setting someone filled in. There is no --force: rebuilding the form
 * means deleting its fields in the CMS first.
 *
 * The whole file is checked before anything is written: an unknown page, field type or field setting, a duplicate or
 * badly formed field name, or a reply_to that is not an email field of the form stops the task with nothing changed.
 */
class SeedContactFormTask extends BuildTask
{
    // Writes content: CLI only, so no CMS user can run it from /dev/tasks on a live site.
    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'seed-contact-form';

    protected string $title = 'Seed the contact form';

    protected static string $description = 'Build the contact form (fields, spam check, recipient, button text) from '
        . 'app/seed/contact-form.yml. Adds fields only to a form that has none. Drafts only unless --publish.';

    private const FORM_FILE = 'app/seed/contact-form.yml';

    /** Short field type names in the file resolve to this namespace; a type outside it is written in full. */
    private const USERFORMS_NS = 'SilverStripe\\UserForms\\Model\\EditableFormField\\';

    private const FIELD_KEYS = ['class'];

    private const RECIPIENT_KEYS = ['reply_to'];

    /** Field names are the keys of submitted data and merge fields: plain PascalCase, never "Field" (userforms). */
    private const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]{0,49}$/';

    private PolyOutput $output;

    public function getOptions(): array
    {
        return [
            new InputOption('publish', null, InputOption::VALUE_NONE, 'Publish the contact page and its form after the run (default: drafts only)'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $this->output = $output;
        $publish = (bool) $input->getOption('publish');

        $path = BASE_PATH . '/' . self::FORM_FILE;
        if (!is_file($path)) {
            $output->writeln("[stop] {$path} not found");
            return 1;
        }
        $def = Yaml::parseFile($path);

        return Versioned::withVersionedMode(function () use ($def, $publish): int {
            // Form fields are versioned and live in Draft first, like the pages the import writes.
            Versioned::set_stage(Versioned::DRAFT);

            try {
                $page = $this->check($def);
            } catch (RuntimeException $e) {
                $this->output->writeln('[stop] ' . $e->getMessage() . ' Nothing was written.');
                return 1;
            }

            $this->output->writeln('--- Page settings ---');
            $changed = $this->seedSettings($page, $def['settings'] ?? []);

            $this->output->writeln('--- Fields ---');
            $changed = $this->seedFields($page, $def) || $changed;

            $this->output->writeln('--- Recipients ---');
            $changed = $this->seedRecipients($page, $def['recipients'] ?? []) || $changed;

            if ($publish) {
                $this->output->writeln('--- Publishing ---');
                $page->publishRecursive();
                $this->output->writeln("  [published] {$def['page']}");
            } elseif ($changed && $page->isPublished()) {
                $this->output->writeln('  [note] the live page shows none of this until the page is published '
                    . '(re-run with --publish, or Publish in the CMS)');
            }

            $this->output->writeln($changed ? 'Done.' : 'Done: nothing to change.');
            return 0;
        });
    }

    // ─── Checks (before any write) ───────────────────────────────────────────

    private function check(array $def): UserDefinedForm
    {
        $page = SiteTree::get_by_link((string) ($def['page'] ?? ''));
        if (!$page instanceof UserDefinedForm) {
            throw new RuntimeException('page: no userforms page at ' . ($def['page'] ?? '(no path)') . '.');
        }

        foreach ($def['settings'] ?? [] as $field => $value) {
            if (!DataObject::getSchema()->fieldSpec(get_class($page), (string) $field)) {
                throw new RuntimeException("settings: {$page->ClassName} has no field \"{$field}\".");
            }
        }

        if (empty($def['fields'])) {
            throw new RuntimeException('fields: the form has no fields.');
        }
        $names = [];
        $emailFields = [];
        foreach ($def['fields'] as $field) {
            $at = 'Field ' . ($field['Name'] ?? '?');
            $class = $this->fieldClass((string) ($field['class'] ?? ''), $at);
            $this->checkName((string) ($field['Name'] ?? ''), $names, $at);
            if (trim((string) ($field['Title'] ?? '')) === '') {
                throw new RuntimeException("{$at}: Title is empty.");
            }
            $this->checkFields($field, self::FIELD_KEYS, $class, $at);
            if (is_a($class, EditableMultipleOptionField::class, true)) {
                throw new RuntimeException("{$at}: option fields are not supported by this file; add them in the CMS.");
            }
            if (is_a($class, EditableEmailField::class, true)) {
                $emailFields[$field['Name']] = true;
            }
        }

        if (!empty($def['spam'])) {
            if (!class_exists(EditableSpamProtectionField::class)) {
                throw new RuntimeException('spam: silverstripe/spamprotection is not installed.');
            }
            $this->checkName((string) ($def['spam']['Name'] ?? ''), $names, 'spam');
            $this->checkFields($def['spam'], [], EditableSpamProtectionField::class, 'spam');
        }

        foreach ($def['recipients'] ?? [] as $i => $recipient) {
            $at = 'Recipient #' . ($i + 1);
            if (!filter_var((string) ($recipient['EmailAddress'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("{$at}: EmailAddress is not an email address.");
            }
            $this->checkFields($recipient, self::RECIPIENT_KEYS, EmailRecipient::class, $at);
            if (isset($recipient['reply_to']) && !isset($emailFields[$recipient['reply_to']])) {
                throw new RuntimeException("{$at}: reply_to \"{$recipient['reply_to']}\" is not an email field of the form.");
            }
            // userforms' own rules (a sender address, valid addresses), checked on an unsaved copy so a refusal
            // happens here and not halfway through the writes.
            $probe = EmailRecipient::create();
            foreach (array_diff_key($recipient, array_flip(self::RECIPIENT_KEYS)) as $key => $value) {
                $probe->setField($key, $value);
            }
            $result = $probe->validate();
            if (!$result->isValid()) {
                $messages = array_column($result->getMessages(), 'message');
                throw new RuntimeException("{$at}: " . implode(' ', $messages));
            }
        }

        return $page;
    }

    /** @return class-string<EditableFormField> */
    private function fieldClass(string $name, string $where): string
    {
        $class = str_contains($name, '\\') ? $name : self::USERFORMS_NS . $name;
        $structural = [EditableFormStep::class, EditableFieldGroup::class, EditableFieldGroupEnd::class];
        if ($name === '' || !class_exists($class) || !is_a($class, EditableFormField::class, true)
            || in_array($class, $structural, true)) {
            throw new RuntimeException("{$where}: \"{$name}\" is not a userforms field type.");
        }
        return $class;
    }

    private function checkName(string $name, array &$names, string $where): void
    {
        if (!preg_match(self::NAME_PATTERN, $name) || $name === 'Field') {
            throw new RuntimeException("{$where}: Name must be a plain name such as YourName.");
        }
        if (isset($names[$name])) {
            throw new RuntimeException("{$where}: Name \"{$name}\" is used twice.");
        }
        $names[$name] = true;
    }

    private function checkFields(array $def, array $reserved, string $class, string $where): void
    {
        foreach (array_keys($def) as $key) {
            if (in_array($key, $reserved, true)) {
                continue;
            }
            if (!DataObject::getSchema()->fieldSpec($class, (string) $key)) {
                throw new RuntimeException("{$where}: {$class} has no field \"{$key}\".");
            }
        }
    }

    // ─── Writes ──────────────────────────────────────────────────────────────

    /**
     * Sets each setting that is empty or still holds what userforms gives a new page (the thank-you message starts as
     * "Thanks, we've received your submission."). Anything else was typed by someone and is kept.
     */
    private function seedSettings(UserDefinedForm $page, array $settings): bool
    {
        $fresh = Injector::inst()->create(get_class($page));
        $changed = false;
        foreach ($settings as $field => $value) {
            $current = trim((string) $page->getField($field));
            if ($current !== '' && $current !== trim((string) $fresh->getField($field))) {
                $this->output->writeln("  [keep] {$field}: already filled in");
                continue;
            }
            $page->setField($field, (string) $value);
            $changed = true;
            $this->output->writeln("  [set] {$field}");
        }
        if ($changed) {
            $page->write();
        }
        return $changed;
    }

    private function seedFields(UserDefinedForm $page, array $def): bool
    {
        $existing = EditableFormField::get()->filter(['ParentID' => $page->ID, 'ParentClass' => $page->ClassName]);
        if ($existing->exclude('ClassName', EditableFormStep::class)->exists()) {
            $this->output->writeln('  [keep] the form already has fields; nothing added');
            return false;
        }
        // userforms owns Sort 1: the form's first record is its initial step.
        $page->createInitialFormStep(true);
        $sort = (int) EditableFormField::get()->filter(['ParentID' => $page->ID, 'ParentClass' => $page->ClassName])->max('Sort');

        foreach ($def['fields'] as $field) {
            $class = $this->fieldClass((string) $field['class'], '');
            $this->newField($class, array_diff_key($field, array_flip(self::FIELD_KEYS)), $page, ++$sort);
            $this->output->writeln("  [add] {$field['Name']} ({$field['class']})");
        }

        if (!empty($def['spam'])) {
            $this->newField(EditableSpamProtectionField::class, $def['spam'], $page, ++$sort);
            $this->output->writeln('  [add] spam check');
        }
        return true;
    }

    private function newField(string $class, array $values, UserDefinedForm $page, int $sort): EditableFormField
    {
        /** @var EditableFormField $record */
        $record = $class::create();
        foreach ($values as $key => $value) {
            $record->setField($key, $value);
        }
        $record->ParentID = $page->ID;
        $record->ParentClass = $page->ClassName;
        $record->Sort = $sort;
        $record->write();
        return $record;
    }

    private function seedRecipients(UserDefinedForm $page, array $recipients): bool
    {
        if ($page->EmailRecipients()->exists()) {
            $this->output->writeln('  [keep] the form already has a recipient; nothing added');
            return false;
        }
        foreach ($recipients as $def) {
            $recipient = EmailRecipient::create();
            foreach (array_diff_key($def, array_flip(self::RECIPIENT_KEYS)) as $key => $value) {
                $recipient->setField($key, $value);
            }
            $recipient->FormID = $page->ID;
            $recipient->FormClass = $page->ClassName;
            if (isset($def['reply_to'])) {
                $from = EditableFormField::get()->filter([
                    'ParentID' => $page->ID,
                    'ParentClass' => $page->ClassName,
                    'Name' => $def['reply_to'],
                ])->first();
                $recipient->SendEmailFromFieldID = $from ? $from->ID : 0;
            }
            $recipient->write();
            $this->output->writeln("  [add] {$def['EmailAddress']}");
        }
        return $recipients !== [];
    }
}
