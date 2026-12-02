<?php

namespace App\Tests;

use App\Pages\CustomBlog;
use App\Pages\CustomBlogController;
use App\Pages\CustomBlogPost;
use App\Tasks\ImportWordPressTask;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\Blog\Model\BlogTag;
use SilverStripe\Control\Director;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The blog's feeds list the newest ten posts, each in full, as the WordPress site's did (posts_per_rss = 10,
 * rss_use_excerpt = 0 in the 2026-11-30 backup): /blog/rss/, a category's and a tag's rss/, and WordPress's
 * /feed/, which redirects to /blog/rss/.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter BlogRssFeedTest
 */
class BlogRssFeedTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    public function testTheFeedListsTheTenNewestPostsInFull(): void
    {
        $this->assertSame(10, CustomBlogController::config()->get('rss_posts_limit'));
        $blog = $this->makeBlog();
        // Twelve published posts, one a day in January 2026, written out of date order.
        foreach ([3, 11, 7, 1, 12, 5, 9, 2, 10, 6, 8, 4] as $day) {
            $this->makePost($blog, "Post {$day}", $day);
        }
        // Newer than all of them but never public: a draft and a scheduled post.
        $draft = CustomBlogPost::create(['Title' => 'Draft', 'ParentID' => $blog->ID, 'PublishDate' => '2026-02-01 18:00:00']);
        $draft->applyWordPressSlug('draft-post');
        $draft->write();
        $future = DBDatetime::now()->modify('+10 days')->getValue();
        $scheduled = $this->makePost($blog, 'Scheduled', 0, $future);
        $this->assertSame($future, DB::prepared_query('SELECT "PublishDate" FROM "BlogPost_Live" WHERE "ID" = ?', [$scheduled->ID])->value(),
            'the scheduled post is published with its future date');

        $response = $this->get('/blog/rss/');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('application/rss+xml', (string) $response->getHeader('Content-Type'));
        $items = $this->items((string) $response->getBody());

        $this->assertSame([], array_values(array_intersect(['Draft', 'Scheduled'], array_column($items, 'title'))),
            'a draft or a scheduled post is listed (reading mode: ' . $this->session()->get('readingMode') . ')');
        $this->assertSame(array_map(fn (int $day) => "Post {$day}", range(12, 3)), array_column($items, 'title'),
            'the ten newest published posts, newest first');
        $this->assertSame('/2026/01/12/post-12/', parse_url($items[0]['link'], PHP_URL_PATH), 'dated address');
        $this->assertStringContainsString('<p>Second paragraph of post-12.</p>', $items[0]['description'], 'full text, not an excerpt');
    }

    public function testCategoryAndTagFeedsListTheirTenNewest(): void
    {
        $blog = $this->makeBlog();
        $category = BlogCategory::create(['Title' => 'Swim', 'BlogID' => $blog->ID]);
        $category->write();
        $tag = BlogTag::create(['Title' => 'Open Water', 'BlogID' => $blog->ID]);
        $tag->write();
        foreach (range(1, 11) as $day) {
            $this->makePost($blog, "Swim {$day}", $day, null, [$category], [$tag]);
        }
        // The newest post of all is in neither.
        $this->makePost($blog, 'Bike 20', 20);

        foreach (['/blog/category/swim/rss/', '/blog/tag/open-water/rss/'] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $this->assertSame(array_map(fn (int $day) => "Swim {$day}", range(11, 2)),
                array_column($this->items((string) $response->getBody()), 'title'), $url);
        }
        $this->assertCount(10, $this->items((string) $this->get('/blog/rss/')->getBody()), 'the whole blog: ten of twelve');
    }

    public function testWordPressFeedAddressLeadsToTheLimitedFeed(): void
    {
        $blog = $this->makeBlog();
        foreach (range(1, 11) as $day) {
            $this->makePost($blog, "Post {$day}", $day);
        }
        $response = $this->get('/feed/');
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(Director::absoluteURL('/blog/rss/'), (string) $response->getHeader('Location'));
        $this->assertCount(10, $this->items((string) $this->get('/blog/rss/')->getBody()));
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    private function makeBlog(): CustomBlog
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();
        return $blog;
    }

    /**
     * A published post with two paragraphs of text, dated 18:00 UTC (11:00 in Calgary) on that day of January 2026
     * unless $publishDate says otherwise.
     *
     * Written and published with the blog module's "published before now" filter off (ImportWordPressTask::inDraft,
     * as the import does). A test has no member and a secured draft site, so the filter is on, and
     * publishRecursive() reloads the post as a SiteTree and lazy-loads PublishDate through it: a future date is
     * filtered out of that load, and BlogPost::onBeforePublish() then stamps the post with the current second.
     * A post meant for next week went live at once, and a feed request one second later listed it.
     *
     * @param BlogCategory[] $categories
     * @param BlogTag[] $tags
     */
    private function makePost(CustomBlog $blog, string $title, int $day, ?string $publishDate = null, array $categories = [], array $tags = []): CustomBlogPost
    {
        return ImportWordPressTask::inDraft(function () use ($blog, $title, $day, $publishDate, $categories, $tags) {
            $slug = strtolower(str_replace(' ', '-', $title));
            $post = CustomBlogPost::create([
                'Title' => $title,
                'ParentID' => $blog->ID,
                'PublishDate' => $publishDate ?? sprintf('2026-01-%02d 18:00:00', $day),
                'Content' => "<p>First paragraph of {$slug}.</p><p>Second paragraph of {$slug}.</p>",
            ]);
            $post->applyWordPressSlug($slug);
            $post->write();
            foreach ($categories as $category) {
                $post->Categories()->add($category);
            }
            foreach ($tags as $tag) {
                $post->Tags()->add($tag);
            }
            $post->publishRecursive();
            return $post;
        });
    }

    /** @return array<int, array{title: string, link: string, description: string}> */
    private function items(string $xml): array
    {
        $rss = simplexml_load_string($xml);
        $this->assertNotFalse($rss, 'the feed is well-formed XML');
        $items = [];
        foreach ($rss->channel->item as $item) {
            $items[] = ['title' => (string) $item->title, 'link' => (string) $item->link, 'description' => (string) $item->description];
        }
        return $items;
    }
}
