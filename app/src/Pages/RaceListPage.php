<?php

namespace App\Pages;

use App\Models\Race;
use DateTimeImmutable;
use DateTimeZone;
use Override;
use Page;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * The Race Listings page: the page's own Content (the photo and the sentence at the top), then every
 * upcoming race under a year heading and a month heading, as the WordPress page laid them out by hand.
 *
 * A race disappears from the page the day after its last day. Nothing deletes it: it stays in the Races
 * tab, marked "Hidden (past)", so next year's entry can be made by duplicating it.
 */
class RaceListPage extends Page
{
    private static $table_name = 'RaceListPage';
    private static $singular_name = 'Race List Page';
    private static $plural_name = 'Race List Pages';
    private static $class_description = 'A list of upcoming races, grouped by year and month. Past races hide themselves.';
    private static $cms_icon_class = 'font-icon-p-list';

    /** "Today" for hiding past races is the club's date, not the server's (a UTC server is ahead by evening). */
    private static $timezone = 'America/Edmonton';

    private static $db = [
        // The sentence the WordPress page ended with, under the last race ("If you notice a race missing ...").
        'ClosingContent' => 'HTMLText',
    ];

    private static $has_many = [
        'Races' => Race::class,
    ];

    private static $cascade_deletes = [
        'Races',
    ];

    private static $cascade_duplicates = [
        'Races',
    ];

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        $config = GridFieldConfig_RecordEditor::create();
        $paginator = $config->getComponentByType(GridFieldPaginator::class);
        if ($paginator) {
            $paginator->setItemsPerPage(100);
        }
        $grid = GridField::create('Races', 'Races', $this->Races(), $config);
        $grid->setDescription('Every race, in date order. The page sorts them under year and month headings by '
            . 'itself and stops showing a race the day after its last day. A saved race is on the site at once: '
            . 'there is no publish step for races.');
        $fields->addFieldToTab('Root.Races', $grid);

        $fields->addFieldToTab('Root.Main', HTMLEditorField::create('ClosingContent', 'Text after the list')
            ->setRows(4)
            ->setDescription('Shown under the last race.'), 'Metadata');

        return $fields;
    }

    /** Today's date ('Y-m-d') where the club is. */
    public static function today(): string
    {
        $zone = new DateTimeZone((string) (static::config()->get('timezone') ?: 'America/Edmonton'));
        return (new DateTimeImmutable('now', $zone))->format('Y-m-d');
    }

    /** Races whose last day is today or later, in date order. $today ('Y-m-d') is for tests. */
    public function UpcomingRaces(?string $today = null)
    {
        $today ??= self::today();
        return $this->Races()
            ->where(['COALESCE("Race"."EndDate", "Race"."StartDate") >= ?' => $today])
            ->sort(['StartDate' => 'ASC', 'Sort' => 'ASC', 'ID' => 'ASC']);
    }

    /**
     * The upcoming races as the template prints them: a list of years, each with its months, each with its
     * races. A race is filed under the year and month of its first day. Years and months with nothing left
     * to show are simply not there.
     */
    public function RaceSchedule(?string $today = null): ArrayList
    {
        $years = [];
        foreach ($this->UpcomingRaces($today) as $race) {
            $start = new DateTimeImmutable((string) $race->StartDate);
            $year = $start->format('Y');
            $month = $start->format('m');
            $years[$year][$month]['name'] = $start->format('F');
            $years[$year][$month]['races'][] = $race;
        }
        $schedule = ArrayList::create();
        foreach ($years as $year => $months) {
            $monthList = ArrayList::create();
            foreach ($months as $month) {
                $monthList->push(ArrayData::create([
                    'Month' => $month['name'],
                    'Races' => ArrayList::create($month['races']),
                ]));
            }
            $schedule->push(ArrayData::create(['Year' => (string) $year, 'Months' => $monthList]));
        }
        return $schedule;
    }
}
