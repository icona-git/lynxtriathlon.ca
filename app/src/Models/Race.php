<?php

namespace App\Models;

use App\Pages\RaceListPage;
use DateTimeImmutable;
use IntlDateFormatter;
use Override;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

/**
 * One race on the Race Listings page (ICONA ruling, 2026-11-30: the list is records, not typed HTML).
 *
 * On the WordPress site every race was a hand-formatted paragraph: a bold name, then "Date:", "Type:",
 * "Distances:" (sometimes "Distance:" or "Details:"), "Location:", "Organizer:" and a "Race Link". The
 * fields here are those lines. The page groups races under year and month headings from StartDate and
 * leaves out a race once its last day has passed (RaceListPage::RaceSchedule()).
 *
 * Not versioned, on purpose: a race saved here is on the site at once, with no publish step for a list
 * that changes often.
 */
class Race extends DataObject
{
    private static $table_name = 'Race';
    private static $singular_name = 'Race';
    private static $plural_name = 'Races';
    private static $default_sort = '"StartDate" ASC, "Sort" ASC, "ID" ASC';

    private static $db = [
        'Title' => 'Varchar(255)',
        'StartDate' => 'Date',
        'EndDate' => 'Date',
        'DateText' => 'Varchar(255)',
        'RaceType' => 'Varchar(255)',
        'DetailsLabel' => 'Varchar(50)',
        'Details' => 'Text',
        'Location' => 'Varchar(255)',
        'Organizer' => 'Varchar(255)',
        'LinkURL' => 'Varchar(2083)',
        'LinkText' => 'Varchar(100)',
        'Sort' => 'Int',
    ];

    private static $has_one = [
        'Page' => RaceListPage::class,
    ];

    private static $defaults = [
        'DetailsLabel' => 'Distances',
        'LinkText' => 'Race Link',
    ];

    private static $indexes = [
        'StartDate' => true,
    ];

    private static $summary_fields = [
        'StartDate.Nice' => 'First day',
        'Title' => 'Race',
        'RaceType' => 'Type',
        'Location' => 'Location',
        'StatusLabel' => 'On the site',
    ];

    private static $searchable_fields = [
        'Title',
        'RaceType',
        'Location',
        'Organizer',
    ];

    #[Override]
    public function getCMSFields()
    {
        $fields = FieldList::create(
            TextField::create('Title', 'Race name'),
            DateField::create('StartDate', 'First day')
                ->setDescription('Decides the year and month heading the race is listed under, and its place in the list.'),
            DateField::create('EndDate', 'Last day')
                ->setDescription('Optional, for a race that runs over several days. The race leaves the page the day after this date (or after the first day, when this is empty).'),
            TextField::create('DateText', 'Date as shown')
                ->setDescription('Optional. Leave empty to print the dates above (for example "July 10–11, 2027"). Fill it to print your own wording, such as "Every Saturday".'),
            TextField::create('RaceType', 'Type')
                ->setDescription('For example "Indoor Triathlon" or "Trail Running".'),
            TextField::create('Details', 'Distances')
                ->setDescription('For example "5 km / 10 km / 21.1 km".'),
            TextField::create('DetailsLabel', 'Label for the distances line')
                ->setDescription('"Distances" unless the race needs another word, such as "Distance" or "Details".'),
            TextField::create('Location', 'Location'),
            TextField::create('Organizer', 'Organizer'),
            TextField::create('LinkURL', 'Race web address')
                ->setDescription('The full address, starting with https://'),
            TextField::create('LinkText', 'Link text')
                ->setDescription('"Race Link" unless the race needs other wording.')
        );
        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    #[Override]
    public function validate(): ValidationResult
    {
        $result = parent::validate();
        if (trim((string) $this->Title) === '') {
            $result->addFieldError('Title', 'A race needs a name.');
        }
        if (!$this->StartDate) {
            $result->addFieldError('StartDate', 'A race needs a first day: it decides the month it is listed under and when it leaves the page.');
        }
        if ($this->StartDate && $this->EndDate && $this->EndDate < $this->StartDate) {
            $result->addFieldError('EndDate', 'The last day is before the first day.');
        }
        $url = trim((string) $this->LinkURL);
        if ($url !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $url)) {
            $result->addFieldError('LinkURL', 'The race web address must start with http:// or https:// and hold no spaces.');
        }
        return $result;
    }

    #[Override]
    protected function onBeforeWrite()
    {
        parent::onBeforeWrite();
        foreach (['Title', 'DateText', 'RaceType', 'DetailsLabel', 'Details', 'Location', 'Organizer', 'LinkURL', 'LinkText'] as $field) {
            if (is_string($this->$field)) {
                $this->$field = trim($this->$field);
            }
        }
    }

    /** The last day the race is still listed: EndDate, or StartDate for a one-day race. 'Y-m-d' or null. */
    public function LastDay(): ?string
    {
        $last = $this->EndDate ?: $this->StartDate;
        return $last ? (string) $last : null;
    }

    /** True once the last day is before $today ('Y-m-d'; the club's local date when omitted). */
    public function IsPast(?string $today = null): bool
    {
        $last = $this->LastDay();
        return $last !== null && $last < ($today ?? RaceListPage::today());
    }

    public function getStatusLabel(): string
    {
        return $this->IsPast() ? 'Hidden (past)' : 'Listed';
    }

    /**
     * The text after "Date:". The editor's own wording when DateText is filled, else the dates written the
     * way the old page wrote them: "November 8, 2026", "December 1–12, 2026", "June 30 – July 2, 2027".
     */
    public function DateLine(): string
    {
        $custom = trim((string) $this->DateText);
        if ($custom !== '') {
            return $custom;
        }
        if (!$this->StartDate) {
            return '';
        }
        $start = new DateTimeImmutable((string) $this->StartDate);
        $end = $this->EndDate ? new DateTimeImmutable((string) $this->EndDate) : $start;
        if ($end <= $start) {
            return self::format($start, 'MMMM d, y');
        }
        if ($start->format('Y') !== $end->format('Y')) {
            return self::format($start, 'MMMM d, y') . ' – ' . self::format($end, 'MMMM d, y');
        }
        if ($start->format('m') !== $end->format('m')) {
            return self::format($start, 'MMMM d') . ' – ' . self::format($end, 'MMMM d, y');
        }
        return self::format($start, 'MMMM d') . '–' . self::format($end, 'd, y');
    }

    /** "Distances" unless the editor chose another word. */
    public function DetailsLabelOrDefault(): string
    {
        $label = rtrim(trim((string) $this->DetailsLabel), ':');
        return $label !== '' ? $label : 'Distances';
    }

    public function LinkTextOrDefault(): string
    {
        $text = trim((string) $this->LinkText);
        return $text !== '' ? $text : 'Race Link';
    }

    /** The link only when it is a web address: nothing else may reach an href. */
    public function SafeLinkURL(): ?string
    {
        $url = trim((string) $this->LinkURL);
        return preg_match('#^https?://[^\s<>"\']+$#i', $url) ? $url : null;
    }

    /** Dates carry no time zone: format them as written, in English, whatever the server's zone is. */
    private static function format(DateTimeImmutable $date, string $pattern): string
    {
        $formatter = new IntlDateFormatter('en_CA', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern);
        return (string) $formatter->format(new DateTimeImmutable($date->format('Y-m-d') . ' 12:00:00 UTC'));
    }
}
