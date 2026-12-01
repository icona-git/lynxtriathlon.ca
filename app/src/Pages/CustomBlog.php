<?php
namespace App\Pages;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use SilverStripe\Blog\Model\Blog;
use SilverStripe\Forms\TextField;
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

class CustomBlog extends Blog
{
    private static $db = [
        'PostsListingTitle' => 'Varchar(255)',
        'Disclaimer' => 'HTMLText',
    ];
    private static $allowed_children = [
        CustomBlogPost::class
    ];

    private static $class_description = 'Enhanced Blog';
    private static $plural_name = 'Blogs';
    private static $singular_name = 'Blog';
    private static $table_name = 'CustomBlog';

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        // Add Sortable to Blog Categories!
        $categoryGrid = $fields->fieldByName('Root.Categorisation.Categories');
        $categoryGridConf = $categoryGrid->getConfig();
        $categoryGridConf->addComponent(GridFieldOrderableRows::create());

        $fields->addFieldToTab('Root.Main', TextField::create('PostsListingTitle')->setDescription('Optional text to describe the list of upcoming publications or posts'),'Content');
        $fields->addFieldToTab('Root.Disclaimer', HTMLEditorField::create('Disclaimer')->setRows(10));

        return $fields;
    }

    #[Override]
    protected function bodyTypeClasses(): array
    {
        return ['blog'];
    }

    /**
     * The posts of one year, month or day for the archive views (/blog/archive/2019/08/), counted on the club's
     * clock (America/Edmonton, CustomBlogPost's url_date_timezone) like the post addresses, the footer's Archives
     * list and the WordPress site. The blog module compares the stored date, which is UTC, so an evening post on
     * the last day of a month was listed under the next month and every evening post under the next day.
     */
    #[Override]
    public function getArchivedBlogPosts($year, $month = null, $day = null)
    {
        [$year, $month, $day] = [(int) $year, (int) $month, (int) $day];
        if ($year < 1 || ($month && !checkdate($month, $day ?: 1, $year)) || ($day && !$month)) {
            return $this->getBlogPosts()->filter('ID', 0);
        }
        $clock = new DateTimeZone((string) CustomBlogPost::config()->get('url_date_timezone'));
        $start = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month ?: 1, $day ?: 1), $clock);
        $end = $start->modify($day ? '+1 day' : ($month ? '+1 month' : '+1 year'));
        $stored = new DateTimeZone(date_default_timezone_get());
        return $this->getBlogPosts()->filter([
            'PublishDate:GreaterThanOrEqual' => $start->setTimezone($stored)->format('Y-m-d H:i:s'),
            'PublishDate:LessThan' => $end->setTimezone($stored)->format('Y-m-d H:i:s'),
        ]);
    }

}
