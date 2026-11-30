<?php

namespace App\Pages;

use DateTimeImmutable;
use IntlDateFormatter;
use SilverStripe\Blog\Model\BlogController;

/**
 * The blog index and its filtered views (a category, a tag, a month), dressed as the i-max theme dressed
 * them: the title bar reads "Category Archives: ...", "Monthly Archives: ..." and so on, and <body>
 * carries "archive" in place of "blog" on a filtered view.
 *
 * @extends BlogController<CustomBlog>
 */
class CustomBlogController extends BlogController
{
    /** True on a category, tag, date or author view; false on the plain index. */
    public function IsArchiveView(): bool
    {
        return (bool) ($this->getCurrentCategory() || $this->getCurrentTag() || $this->getArchiveYear()
            || $this->getCurrentProfile());
    }

    /**
     * The title bar heading, with the old theme's wording. On the plain index it is the page's Hero Title
     * (on the WordPress site: "Welcome to the LYNX Triathlon Blog"), else the page title.
     */
    public function TitleBarText(): string
    {
        $category = $this->getCurrentCategory();
        if ($category) {
            return 'Category Archives: ' . $category->Title;
        }
        $year = (int) $this->getArchiveYear();
        if ($year) {
            $month = (int) $this->getArchiveMonth();
            $day = (int) $this->getArchiveDay();
            if ($month && $day) {
                return 'Daily Archives: ' . self::formatDate($year, $month, $day, 'MMMM d, y');
            }
            if ($month) {
                return 'Monthly Archives: ' . self::formatDate($year, $month, 1, 'MMMM y');
            }
            return 'Yearly Archives: ' . $year;
        }
        if ($this->getCurrentTag() || $this->getCurrentProfile()) {
            return 'Archives';
        }
        return $this->data()->TitleBarText();
    }

    public function BodyClasses(): string
    {
        $classes = $this->data()->BodyClasses();
        if ($this->IsArchiveView()) {
            $classes = preg_replace('/^blog\b/', 'archive', $classes);
        }
        return (string) $classes;
    }

    private static function formatDate(int $year, int $month, int $day, string $pattern): string
    {
        if (!checkdate($month, $day, $year)) {
            return (string) $year;
        }
        $formatter = new IntlDateFormatter('en_CA', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern);
        return (string) $formatter->format(new DateTimeImmutable(sprintf('%04d-%02d-%02d 12:00:00 UTC', $year, $month, $day)));
    }
}
