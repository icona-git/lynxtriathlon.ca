<?php

namespace App\Extensions;

use SilverStripe\Core\Extension;

/**
 * AltFromTitle(): the image's Title for an alt attribute, or an empty string when the Title is only the file's name.
 * Applied to Image by app/_config/extensions.yml. The featured image templates (PostListItem.ss,
 * CustomBlogPost.ss) print it.
 *
 * Dave, 2026-12-02: alt is the image's Title unless the Title is just the file name. A camera name such as
 * "IMG_0035" (from IMG_0035.jpg) tells a screen-reader user nothing, and an empty alt tells them to skip the
 * picture, which is what WordPress printed for all 15 featured images (their alt was empty). An editor who gives
 * the image a real Title in Files gets that Title as its alt.
 *
 * "Just the file name" allows for how the Title came about: WordPress and SilverStripe both make it from the
 * uploaded name, with or without the hyphens and underscores turned into spaces, and the stored file may carry
 * WordPress's suffixes (-scaled, -rotated, -e<edit time>, -<width>x<height>) or a -2 / -v2 for a second upload of
 * the same name. Letter case does not count either.
 */
class ImageAltTextExtension extends Extension
{
    public function AltFromTitle(): string
    {
        $owner = $this->getOwner();
        $title = trim((string) $owner->Title);
        if ($title === '' || self::isFileName($title, (string) $owner->Name)) {
            return '';
        }
        return $title;
    }

    /** Whether $title is only the file name $name says, as described above. */
    public static function isFileName(string $title, string $name): bool
    {
        $wanted = self::normalise(preg_replace('/\.(jpe?g|png|gif|webp|avif|heic)$/i', '', $title) ?? $title);
        $base = preg_replace('/\.[^.]+$/', '', basename($name)) ?? $name;
        $candidates = [$base];
        do {
            $before = $base;
            $base = preg_replace('/-(scaled|rotated|e\d{10,}|\d+x\d+|v?\d{1,3})$/i', '', $base) ?? $base;
            $candidates[] = $base;
        } while ($base !== $before && $base !== '');
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && self::normalise($candidate) === $wanted) {
                return true;
            }
        }
        return false;
    }

    private static function normalise(string $text): string
    {
        return trim((string) preg_replace('/[\s_\-]+/u', ' ', mb_strtolower($text)));
    }
}
