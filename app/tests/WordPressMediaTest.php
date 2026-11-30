<?php

namespace App\Tests;

use App\Import\WordPressMedia;
use SilverStripe\Dev\SapphireTest;

/**
 * App\Import\WordPressMedia without a database: which file a WordPress upload reference stands for, and how
 * content is rewritten. The attachments mirror real ones in the 2026-11-30 backup (the Swim Smooth badge, the
 * Race Listings picture, an edited photo, an old HEIC upload).
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter WordPressMediaTest
 */
class WordPressMediaTest extends SapphireTest
{
    private const BADGE = "2025/04/Screenshot-2025-04-01-at-12.30.22\u{202F}PM.png";

    /** The files the "backup" holds, with their sizes in bytes. */
    private const DISK = [
        '2019/07/swim.jpg' => 1000,
        '2019/07/swim-300x225.jpg' => 100,
        '2026/08/2.png' => 36329091,
        '2026/08/2-scaled.png' => 4096127,
        self::BADGE => 2000,
        '2026/06/IMG_2888.jpeg' => 3000,
        '2026/06/IMG_2888-e1781807725800.jpeg' => 2500,
        '2026/06/IMG_2888-1024x734.jpeg' => 900,
        '2019/10/shot.png' => 5000,
        '2019/10/shot-150x150.png' => 300,
        '2024/02/IMG_1016.heic' => 463807,
        '2024/02/IMG_1016.jpg' => 400000,
        '2025/12/rnr.avif' => 7471,
        '2025/12/rnr-150x126.jpg' => 3000,
        '2026/08/volunteer.zip' => 45354729,
        '2018/09/orphan.png' => 900,
    ];

    private function media(): WordPressMedia
    {
        $attachments = [
            7 => ['file' => '2019/07/swim.jpg', 'title' => 'swim', 'metadata' => ['width' => 800, 'height' => 600,
                'sizes' => ['medium' => ['file' => 'swim-300x225.jpg', 'width' => 300, 'height' => 225]]]],
            8 => ['file' => '2026/08/2-scaled.png', 'title' => '2', 'metadata' => ['width' => 2560, 'height' => 1600,
                'original_image' => '2.png', 'sizes' => ['large' => ['file' => '2-1024x640.png', 'width' => 1024, 'height' => 640]]]],
            9 => ['file' => self::BADGE, 'title' => 'badge', 'metadata' => ['width' => 446, 'height' => 632,
                'sizes' => ['medium' => ['file' => "Screenshot-2025-04-01-at-12.30.22\u{202F}PM-212x300.png", 'width' => 212, 'height' => 300]]]],
            // Edited in WordPress; the edit made no new "large", so the old one is still listed, as in the backup.
            10 => ['file' => '2026/06/IMG_2888-e1781807725800.jpeg', 'title' => 'IMG_2888', 'metadata' => ['width' => 905, 'height' => 838,
                'sizes' => ['large' => ['file' => 'IMG_2888-1024x734.jpeg', 'width' => 1024, 'height' => 734]]],
                'backup_sizes' => ['full-orig' => ['file' => 'IMG_2888.jpeg', 'width' => 1170, 'height' => 839],
                    'large-orig' => ['file' => 'IMG_2888-1024x734.jpeg', 'width' => 1024, 'height' => 734]]],
            11 => ['file' => '2019/10/shot.png', 'title' => 'shot', 'metadata' => ['width' => 860, 'height' => 776,
                'sizes' => ['thumbnail' => ['file' => 'shot-150x150.png', 'width' => 150, 'height' => 150]]]],
            12 => ['file' => '2024/02/IMG_1016.heic', 'title' => 'IMG_1016', 'metadata' => null],
            13 => ['file' => '2025/12/rnr.avif', 'title' => 'rnr', 'metadata' => ['width' => 168, 'height' => 126,
                'sizes' => ['thumbnail' => ['file' => 'rnr-150x126.jpg', 'width' => 150, 'height' => 126]]]],
            14 => ['file' => '2026/08/volunteer.zip', 'title' => 'volunteer'],
        ];
        return new WordPressMedia($attachments, static fn (string $path) => self::DISK[$path] ?? null);
    }

    public function testTheLibraryUsesTheFileWordPressServedAsFullSize(): void
    {
        $media = $this->media();
        $this->assertSame('2019/07/swim.jpg', $media->librarySource(7));
        $this->assertSame('2026/08/2-scaled.png', $media->librarySource(8), 'the -scaled copy, not the 36 MB original');
        $this->assertSame('2024/02/IMG_1016.jpg', $media->librarySource(12), 'an old HEIC upload: the JPEG beside it');
        $this->assertSame('2025/12/rnr-150x126.jpg', $media->librarySource(13), 'AVIF: the largest copy browsers can show');
        $this->assertNull($media->librarySource(14), 'over 20 MB');
        $this->assertStringContainsString('2026/08/volunteer.zip is 43 MB, over the 20 MB limit', implode("\n", $media->notes));
    }

    public function testReferencesResolveToTheFileTheyWereCutFrom(): void
    {
        $media = $this->media();
        $this->assertSame(['source' => '2019/07/swim.jpg', 'attachment' => 7, 'width' => 300, 'height' => 225],
            $media->resolve('2019/07/swim-300x225.jpg'), 'a size: the attachment\'s file, at the size\'s dimensions');
        $this->assertSame('2026/08/2-scaled.png', $media->resolve('2026/08/2-1024x640.png')['source']);
        $this->assertSame('2026/08/2-scaled.png', $media->resolve('2026/08/2.png')['source'], 'the pre-scaling original');
        $this->assertSame(self::BADGE, $media->resolve("2025/04/Screenshot-2025-04-01-at-12.30.22\u{202F}PM-212x300.png")['source'],
            'the Swim Smooth badge: a narrow no-break space in the name');
        $this->assertSame(['source' => '2026/06/IMG_2888.jpeg', 'attachment' => 10, 'width' => 1024, 'height' => 734],
            $media->resolve('2026/06/IMG_2888-1024x734.jpeg'), 'a size from before the edit: the unedited original');
        $this->assertSame('2019/07/swim.jpg', $media->resolve('2019/07/swim-640x480.jpg')['source'], 'a size WordPress no longer lists');
        $this->assertSame('2019/10/shot-150x150.png', $media->resolve('2019/10/shot-150x150.png')['source'],
            'a square crop of a wide picture: the crop itself');
        $this->assertSame('2024/02/IMG_1016.jpg', $media->resolve('2024/02/IMG_1016.heic')['source']);
        $this->assertSame(['source' => '2018/09/orphan.png', 'attachment' => null, 'width' => null, 'height' => null],
            $media->resolve('2018/09/orphan.png'), 'a file no attachment owns');
        $this->assertNull($media->resolve('2019/08/IMG_1205-768x1024.jpg'), 'not in the backup');
        $this->assertNull($media->resolve('../../wp-config.php'));
    }

    public function testUploadAddressesAreRecognised(): void
    {
        $this->assertSame(['2019/07/a b.pdf', '#page=2'], WordPressMedia::uploadsPath('/wp-content/uploads/2019/07/a%20b.pdf?x=1#page=2'));
        $this->assertSame(['2019/07/a.jpg', ''], WordPressMedia::uploadsPath('https://www.lynxtriathlon.ca/wp-content/uploads/2019/07/a.jpg'));
        $this->assertNull(WordPressMedia::uploadsPath('https://lynxtriathlon.com/wp-content/uploads/2019/07/a.jpg'), 'the old .com site is left alone');
        $this->assertNull(WordPressMedia::uploadsPath('/about/'));
    }

    public function testContentIsRewrittenToShortcodes(): void
    {
        $media = $this->media();
        $files = [];
        $fileFor = function (array $resolved) use (&$files): ?array {
            $source = $resolved['source'];
            $files[$source] ??= count($files) + 1;
            $dims = ['2019/07/swim.jpg' => [800, 600], self::BADGE => [446, 632], '2026/06/IMG_2888.jpeg' => [1170, 839]][$source] ?? [0, 0];
            return ['id' => $files[$source], 'url' => '/assets/Uploads/' . basename($source), 'image' => $dims[0] > 0,
                'width' => $dims[0], 'height' => $dims[1], 'name' => basename($source)];
        };

        $html = '<p><a href="/wp-content/uploads/2019/07/swim.jpg"><img class="alignright size-medium wp-image-7" '
            . 'src="/wp-content/uploads/2019/07/swim-300x225.jpg" alt="Swim &quot;start&quot;" width="300" height="225" '
            . 'srcset="https://lynxtriathlon.ca/wp-content/uploads/2019/07/swim-300x225.jpg 300w" sizes="(max-width: 300px) 100vw, 300px" /></a></p>'
            . "<p><img class=\"alignnone size-medium wp-image-9\" src=\"/wp-content/uploads/2025/04/Screenshot-2025-04-01-at-12.30.22\u{202F}PM-212x300.png\" alt=\"\" width=\"175\" height=\"248\" /></p>"
            . '<p><img class="aligncenter wp-image-10" src="/wp-content/uploads/2026/06/IMG_2888-1024x734.jpeg" alt="" width="442" height="317" /></p>'
            . '<p><a href="/wp-content/uploads/2019/07/swim.jpg#top">Full size</a> and <a href="/wp-content/uploads/2019/08/IMG_1205-768x1024.jpg">gone</a>'
            . ' and <img src="https://lynxtriathlon.com/wp-content/uploads/2016/01/old.jpg" alt="" /></p>'
            . '<div class="wp-video"><video><source type="video/mp4" src="/wp-content/uploads/2018/09/orphan.png"></source>'
            . '<a href="/wp-content/uploads/2018/09/orphan.png">https://lynxtriathlon.ca/wp-content/uploads/2018/09/orphan.png</a></video></div>';
        $out = $media->rewrite($html, $fileFor, 'Test page');

        $this->assertStringContainsString('<a href="[file_link,id=1]">[image src="/assets/Uploads/swim.jpg" id="1" width="300" height="225" '
            . 'class="alignright size-medium wp-image-7" alt="Swim &quot;start&quot;"]</a>', $out, 'srcset and sizes are dropped');
        $this->assertStringContainsString('[image src="/assets/Uploads/' . basename(self::BADGE) . '" id="2" width="175" height="248" '
            . 'class="alignnone size-medium wp-image-9" alt=""]', $out, 'the badge maps to its original, at the size the page showed it');
        $this->assertStringContainsString('id="3" width="442" height="317" class="aligncenter wp-image-10"', $out,
            'an edited photo: its unedited original, height from the file\'s shape');
        $this->assertStringContainsString('<a href="[file_link,id=1]#top">Full size</a>', $out);
        $this->assertStringContainsString('<a href="/wp-content/uploads/2019/08/IMG_1205-768x1024.jpg">gone</a>', $out, 'not in the backup: unchanged');
        $this->assertStringContainsString('src="https://lynxtriathlon.com/wp-content/uploads/2016/01/old.jpg"', $out, 'lynxtriathlon.com: unchanged');
        $this->assertStringContainsString('<source type="video/mp4" src="[file_link,id=4]"></source><a href="[file_link,id=4]">orphan.png</a>', $out,
            'a [video] source and its fallback link');
        $this->assertStringNotContainsString('srcset', $out);
        $this->assertStringContainsString('upload reference left as it was (not in the backup): /wp-content/uploads/2019/08/IMG_1205-768x1024.jpg in "Test page"',
            implode("\n", $media->notes));
        $this->assertSame($out, $media->rewrite($out, $fileFor), 'a second pass changes nothing');
    }
}
