<?php

namespace App\Tests;

use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use SilverStripe\Blog\Model\BlogCategory;
use SilverStripe\Blog\Model\BlogTag;
use SilverStripe\Dev\FunctionalTest;

/**
 * A post's categories and tags print by name, case-insensitively, as WordPress listed them
 * (wp_get_object_terms orders by name; the old wp_terms.name column was utf8mb4_unicode_520_ci). Without a sort
 * MariaDB returns a many_many list in whatever order it likes, and on 2 Dec 2026 the same /blog/ page printed
 * "Cycling, Whistler, Gran Fondo" and then "Gran Fondo, Cycling, Whistler". Follow-up 12 after launch.
 *
 * The terms are created (IDs) and attached (join rows) in two different orders, and neither order nor its
 * reverse is the name order, so the test cannot pass by luck of either.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter PostTermsOrderTest
 */
class PostTermsOrderTest extends FunctionalTest
{
    protected $usesDatabase = true;

    public function testCategoriesAndTagsPrintByName(): void
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();

        // Created (ID order): Gran Fondo, Whistler, Cycling. Expected: Cycling, Gran Fondo, Whistler.
        $categories = [];
        foreach (['Gran Fondo', 'Whistler', 'Cycling'] as $title) {
            $categories[$title] = BlogCategory::create(['Title' => $title, 'BlogID' => $blog->ID]);
            $categories[$title]->write();
        }
        // Created: Nutrition, Recipes, gluten free. By name, ignoring case: gluten free, Nutrition, Recipes (a
        // case-sensitive sort would put "gluten free" last).
        $tags = [];
        foreach (['Nutrition', 'Recipes', 'gluten free'] as $title) {
            $tags[$title] = BlogTag::create(['Title' => $title, 'BlogID' => $blog->ID]);
            $tags[$title]->write();
        }

        $post = CustomBlogPost::create(['ParentID' => $blog->ID, 'Title' => 'Gran Fondo Whistler', 'Content' => '<p>Text.</p>']);
        $post->applyWordPressSlug('gran-fondo-whistler');
        $post->PublishDate = '2025-09-10 18:00:00';
        $post->write();
        // Attached (join-row order): Whistler, Cycling, Gran Fondo; Recipes, gluten free, Nutrition.
        foreach (['Whistler', 'Cycling', 'Gran Fondo'] as $title) {
            $post->Categories()->add($categories[$title]);
        }
        foreach (['Recipes', 'gluten free', 'Nutrition'] as $title) {
            $post->Tags()->add($tags[$title]);
        }
        $post->publishRecursive();

        foreach (['the blog list' => '/blog/', 'the post' => $post->Link()] as $where => $url) {
            $body = $this->get($url)->getBody();
            $this->assertSame(['Cycling', 'Gran Fondo', 'Whistler'], $this->linkTexts($body, 'categories-links'), "categories on $where");
            $this->assertSame(['gluten free', 'Nutrition', 'Recipes'], $this->linkTexts($body, 'tags-links'), "tags on $where");
        }
    }

    /** The link texts inside the first <span class="$class"> of the page, in order. */
    private function linkTexts(string $body, string $class): array
    {
        $this->assertMatchesRegularExpression('#<span class="' . $class . '">(.*?)</span>#s', $body, "a $class span");
        preg_match('#<span class="' . $class . '">(.*?)</span>#s', $body, $span);
        preg_match_all('#<a [^>]*>([^<]*)</a>#', $span[1], $links);
        return $links[1];
    }
}
