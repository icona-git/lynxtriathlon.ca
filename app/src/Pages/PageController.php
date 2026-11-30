<?php
namespace {

    use SilverStripe\CMS\Controllers\ContentController;
    use SilverStripe\CMS\Model\SiteTree;
    use SilverStripe\Model\ArrayData;
    use SilverStripe\Model\List\ArrayList;
    use SilverStripe\Security\Permission;
    use SilverStripe\SiteConfig\SiteConfig;
    use SilverStripe\Versioned\Versioned;
    use SilverStripe\View\Requirements;
    use App\Pages\CustomBlog;
    use App\Pages\CustomBlogPost;
    use App\Pages\PracticeAreaPage;
    use SilverStripe\Blog\Model\BlogCategory;
    use SilverStripe\Control\Controller;
    use App\Pages\TopLevelPage;

    class PageController extends ContentController
    {
        private static $allowed_actions = [];

        #[Override]
        protected function init()
        {
            parent::init();
            Requirements::css('themes/app-theme/css/dist/site.css');
            Requirements::javascript('themes/app-theme/js/dist/site-min.js', ['defer' => true]);
        }

        public function MainMenu(){
            return $this->getMenu(1)->filter(["ShowInTopMenu" => 1]);
        }

        /**
         * The footer's "Firm" column: top-level pages ticked "Show in Footer Menu", in site-tree order. Built
         * like MainMenu(), so it also honours "Show in menus?" and hides what the visitor cannot view, but
         * the two flags are independent: a contact page that the header reaches another way still belongs here.
         */
        public function FooterMenu(){
            return $this->getMenu(1)->filter(["ShowInFooterMenu" => 1]);
        }
        
        public function FooterUtilityMenu(){
            return Page::get()->filter(["ShowInFooterUtilityMenu" => 1]);
        }
        
        public function TopUtilityMenu(){
            return Page::get()->filter(["ShowInTopUtilityMenu" => 1]);
        }
        
        public function FooterSectionLinks(){
            return TopLevelPage::get();
        }

        /** All practice-area pages in CMS order - the footer link hub. */
        public function FooterPracticeAreas()
        {
            return PracticeAreaPage::get()->sort('Sort ASC');
        }

        /**
         * Look a page up by its URL segment / nested path for guarded template links,
         * e.g. <% if $PageByURL('contact') %>. Returns null when the page does not exist.
         */
        public function PageByURL($link)
        {
            $link = trim((string) $link, '/');
            if ($link === '') {
                return null;
            }
            return SiteTree::get_by_link($link);
        }

        /**
         * Social profiles configured in Settings (SEO > Social + YouTube). Empty list when none.
         * Each item: Name, URL, Icon (filename under themes/app-theme/images/).
         */
        public function SocialLinks()
        {
            $siteConfig = SiteConfig::current_site_config();
            // In the order the old theme printed them. 'slug' is its icon name (genericon-<slug>) and link title.
            $map = [
                ['field' => 'SEOSocialFacebook',  'name' => 'Facebook',  'icon' => 'icon-facebook.svg',  'slug' => 'facebook'],
                ['field' => 'SEOSocialTwitter',   'name' => 'X',         'icon' => 'icon-twitter.svg',   'slug' => 'twitter'],
                ['field' => 'YouTubeURL',         'name' => 'YouTube',   'icon' => 'icon-youtube.svg',   'slug' => 'youtube'],
                ['field' => 'SEOSocialInstagram', 'name' => 'Instagram', 'icon' => 'icon-instagram.svg', 'slug' => 'instagram'],
                ['field' => 'SEOSocialLinkedin',  'name' => 'LinkedIn',  'icon' => 'icon-linkedin.svg',  'slug' => 'linkedin'],
            ];
            $list = ArrayList::create();
            foreach ($map as $item) {
                $url = trim((string) $siteConfig->{$item['field']});
                if ($url === '' || !preg_match('#^https?://#i', $url)) {
                    continue;
                }
                $list->push(ArrayData::create(['Name' => $item['name'], 'URL' => $url, 'Icon' => $item['icon'], 'Slug' => $item['slug']]));
            }
            return $list;
        }

        // --- The footer widget area (on the old site: Search, Recent Posts, Archives, Categories) ----------

        /** Where the search forms send their term: App\Control\SearchController. */
        public function SearchLink(): string
        {
            return Controller::join_links('/', 'search', '/');
        }

        /** The term being searched for, to refill the search boxes. Empty outside the search page. */
        public function SearchQuery(): string
        {
            return '';
        }

        /** The site's blog: the first top-level one. Null until it exists. */
        public function SiteBlog(): ?CustomBlog
        {
            return CustomBlog::get()->sort(['ParentID' => 'ASC', 'Sort' => 'ASC'])->first();
        }

        /** The newest published posts, for the "Recent Posts" list. */
        public function RecentPosts($limit = 5)
        {
            return CustomBlogPost::get()->sort(['PublishDate' => 'DESC', 'ID' => 'DESC'])->limit(max(1, (int) $limit));
        }

        /**
         * Every month that has a published post, newest first, for the "Archives" list. Each item: Title
         * ("November 2026") and Link (the blog's archive view for that month). Months are counted on the
         * club's clock, like the dates in the post addresses.
         */
        public function BlogArchiveMonths(): ArrayList
        {
            $list = ArrayList::create();
            $blog = $this->SiteBlog();
            if (!$blog) {
                return $list;
            }
            $seen = [];
            foreach (CustomBlogPost::get()->sort(['PublishDate' => 'DESC']) as $post) {
                $parts = $post->getURLDateParts();
                if (!$parts || isset($seen[$parts[0] . $parts[1]])) {
                    continue;
                }
                $seen[$parts[0] . $parts[1]] = true;
                $list->push(ArrayData::create([
                    'Title' => date('F', mktime(12, 0, 0, (int) $parts[1], 1, 2001)) . ' ' . $parts[0],
                    'Link' => $blog->Link('archive/' . $parts[0] . '/' . $parts[1]),
                ]));
            }
            return $list;
        }

        /** The blog's categories that hold at least one post, by name, for the "Categories" list. */
        public function BlogCategories(): ArrayList
        {
            $list = ArrayList::create();
            foreach (BlogCategory::get()->sort('Title') as $category) {
                if ($category->BlogPosts()->exists()) {
                    $list->push($category);
                }
            }
            return $list;
        }

        /**
         * Changes whenever a post or a category does, so the footer lists (built from 160-odd posts) can be
         * partially cached and still be right the moment an editor publishes.
         */
        public function FooterWidgetsCacheKey(): string
        {
            return implode('-', [
                Versioned::get_stage() ?: 'live',
                Permission::check('VIEW_DRAFT_CONTENT') ? 'drafts' : 'public',
                CustomBlogPost::get()->count(),
                strtotime((string) CustomBlogPost::get()->max('LastEdited')),
                BlogCategory::get()->count(),
                strtotime((string) BlogCategory::get()->max('LastEdited')),
                date('Y-m-d-H'),
            ]);
        }
    }
}
