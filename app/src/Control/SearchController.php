<?php

namespace App\Control;

use App\Pages\CustomBlogPost;
use Override;
use Page;
use PageController;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\PaginatedList;

/**
 * Site search at /search/?s=term (app/_config/routes.yml). The WordPress site had a search box in the
 * header and another in the footer; these are the same two boxes.
 *
 * It looks for the term in the title and the body of every published page and post that is marked "Show in
 * search", with a plain LIKE match. For a site of under 200 pages that needs no search index, and nothing
 * to rebuild after an import. Results whose title holds the term come first, then newest first. Ten to a
 * page, like the blog.
 *
 * The page itself is not a CMS page: it is built here around an unsaved Page so the usual templates (header,
 * title bar, footer) render. It is never indexed (X-Robots-Tag: noindex).
 */
class SearchController extends PageController
{
    private static $url_segment = 'search';

    private static $allowed_actions = [
        'index',
    ];

    /** Results on one page. */
    private static $page_length = 10;

    /** The longest term searched for; anything longer is cut. */
    private static $max_term_length = 100;

    /** More matches than this are not sorted or listed (the site holds far fewer pages). */
    private static $max_results = 500;

    public function __construct($dataRecord = null)
    {
        if (!$dataRecord) {
            $dataRecord = Page::create();
            $dataRecord->Title = 'Search';
            $dataRecord->URLSegment = 'search';
            $dataRecord->ShowInSearch = false;
        }
        parent::__construct($dataRecord);
    }

    public function index(HTTPRequest $request)
    {
        $this->getResponse()->addHeader('X-Robots-Tag', 'noindex, follow');
        return $this->renderWith(['SearchResults', 'Page']);
    }

    #[Override]
    public function Link($action = null)
    {
        return $this->SearchLink();
    }

    #[Override]
    public function SearchQuery(): string
    {
        $term = $this->getRequest()->getVar('s');
        if (!is_string($term)) {
            return '';
        }
        $term = trim((string) preg_replace('/\s+/u', ' ', $term));
        return mb_substr($term, 0, (int) static::config()->get('max_term_length'));
    }

    public function TitleBarText(): string
    {
        return 'Search Results for: ' . $this->SearchQuery();
    }

    public function BodyClasses(): string
    {
        return 'search search-results nx-wide onecol-blog nx-show-search';
    }

    /** The matching pages and posts, paginated. An empty list when there is no term. */
    public function Results(): PaginatedList
    {
        $term = $this->SearchQuery();
        $matches = ArrayList::create();
        if ($term !== '') {
            $found = SiteTree::get()
                ->filter('ShowInSearch', 1)
                ->filterAny(['Title:PartialMatch' => $term, 'Content:PartialMatch' => $term])
                ->exclude('ClassName', [ErrorPage::class, RedirectorPage::class, VirtualPage::class])
                ->limit((int) static::config()->get('max_results'));
            $rows = [];
            foreach ($found as $page) {
                if (!$page->canView()) {
                    continue;
                }
                $inTitle = mb_stripos((string) $page->Title, $term) !== false;
                $date = $page instanceof CustomBlogPost && $page->PublishDate ? $page->PublishDate : $page->LastEdited;
                $rows[] = [$inTitle ? 0 : 1, (string) $date, $page];
            }
            usort($rows, static fn (array $a, array $b) => [$a[0], $b[1]] <=> [$b[0], $a[1]]);
            foreach ($rows as $row) {
                $matches->push($row[2]);
            }
        }
        $list = PaginatedList::create($matches, $this->getRequest());
        $list->setPageLength((int) static::config()->get('page_length'));
        return $list;
    }
}
