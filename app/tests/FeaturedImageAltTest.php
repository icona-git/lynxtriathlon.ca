<?php

namespace App\Tests;

use App\Extensions\ImageAltTextExtension;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Image;
use SilverStripe\Dev\FunctionalTest;

/**
 * Featured images print the image's Title as alt text, or alt="" when the Title is only the file name (Dave,
 * 2026-12-02). Follow-up 6 after launch.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter FeaturedImageAltTest
 */
class FeaturedImageAltTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('FeaturedImageAltTest');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    /**
     * The 15 featured images of the published posts on 2 Dec 2026 (file name, Title), and two Titles an editor
     * might give. Only "Screenshot" and the real descriptions are more than the file name.
     */
    public static function names(): array
    {
        return [
            ['IMG_0950.jpeg', 'IMG_0950', ''],
            ['IMG_7232.jpg', 'IMG_7232', ''],
            ['SAJ09858.jpg', 'SAJ09858', ''],
            ['IMG_0035.jpg', 'IMG_0035', ''],
            ['IMG_9491.jpg', 'IMG_9491', ''],
            ['IMG_0166.jpeg', 'IMG_0166', ''],
            ['18624_20251221_125017_609646220_socialmedia-e1771354909318.jpg', '18624_20251221_125017_609646220_socialmedia', ''],
            ['8DCCA699-0861-468E-AB48-78CC0F0AC9AB.jpg', '8DCCA699-0861-468E-AB48-78CC0F0AC9AB', ''],
            ['Lavaman-3.png', 'Lavaman 3', ''],
            ['IMG_2587-scaled.jpeg', 'IMG_2587', ''],
            ['D96DD8A6-0B96-48FE-89EC-D2681D6352B1.jpg', 'Screenshot', 'Screenshot'],
            ['IMG_1207-e1790734829411.png', 'IMG_1207', ''],
            ['IMG_2568-scaled.jpeg', 'IMG_2568', ''],
            ['FullSizeRender-2-scaled.jpg', 'FullSizeRender', ''],
            ['Ironman-70.3-World-Championship-Poster.png', 'Ironman 70.3 World Championship Poster', ''],
            // Titles an editor gives in Files, and the odd ones.
            ['IMG_0035.jpg', 'Lynx athletes at the 2025 Calgary Marathon', 'Lynx athletes at the 2025 Calgary Marathon'],
            ['IMG_0035-v2.jpg', 'img 0035', ''],
            ['IMG_0035.jpg', 'IMG_0035.jpg', ''],
            ['IMG_0035.jpg', '', ''],
            ['race-2026.jpg', 'race', 'race'],
        ];
    }

    #[DataProvider('names')]
    public function testAltIsTheTitleUnlessItIsOnlyTheFileName(string $name, string $title, string $alt): void
    {
        $this->assertSame($alt === '', ImageAltTextExtension::isFileName($title, $name) || $title === '');
        $image = Image::create(['Name' => $name, 'Title' => $title]);
        $this->assertSame($alt, $image->AltFromTitle());
    }

    public function testTheListAndThePostPrintIt(): void
    {
        $blog = CustomBlog::create(['Title' => 'Blog', 'URLSegment' => 'blog']);
        $blog->write();
        $blog->publishRecursive();
        $image = Image::create();
        $image->setFromString($this->png(1600, 900), 'Uploads/2025/12/IMG_0035.jpg');
        $image->Title = 'IMG_0035';
        $image->write();
        $post = CustomBlogPost::create(['ParentID' => $blog->ID, 'Title' => 'Race day', 'Content' => '<p>Text.</p>', 'FeaturedImageID' => $image->ID]);
        $post->applyWordPressSlug('race-day');
        $post->PublishDate = '2025-12-10 18:00:00';
        $post->write();
        $post->publishRecursive();

        $this->assertMatchesRegularExpression('#<img src="[^"]+" width="604" height="270" alt="" class="attachment-post-thumbnail#', $this->get('/blog/')->getBody());
        $this->assertMatchesRegularExpression('#<img src="[^"]+" width="1200" height="480" alt="" class="attachment-imax-single-thumb#', $this->get($post->Link())->getBody());

        $image->Title = 'Lynx athletes & friends at the finish';
        $image->write();
        $image->publishSingle();
        $this->assertStringContainsString('alt="Lynx athletes &amp; friends at the finish" class="attachment-post-thumbnail', $this->get('/blog/')->getBody());
        $this->assertStringContainsString('alt="Lynx athletes &amp; friends at the finish" class="attachment-imax-single-thumb', $this->get($post->Link())->getBody());
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 30, 200));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
