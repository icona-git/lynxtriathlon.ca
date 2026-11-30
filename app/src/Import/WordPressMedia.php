<?php

namespace App\Import;

/**
 * The WordPress media library as files to import, and the rewriting of upload references in imported content
 * (checklist step 6). No database: App\Tasks\ImportWordPressMediaTask supplies the attachments and the files,
 * and stores what this class decides.
 *
 * Which file stands for an attachment ("its source"): the file WordPress served as the attachment's full size
 * (`_wp_attached_file`), never the `-WxH` copies WordPress cut from it. That file is already
 * - the `-scaled` copy (at most 2560 px) of a large photo, so the camera original is not imported again
 *   (`2026/08/2.png`, 36 MB, is served as `2-scaled.png`, 4 MB);
 * - WordPress's JPEG copy of an iPhone HEIC photo (WordPress 6.7 and later). An older HEIC upload with no
 *   JPEG copy as its full size uses the JPEG of the same name beside it.
 * Files over MAX_BYTES are not imported (`2026/08/volunteer.zip`, 45 MB, which nothing links to).
 *
 * Where a reference in content points (resolve()), in WordPress's own terms:
 * - the attachment's file, its pre-scaling original or one of its sizes: the attachment's source;
 * - a size cut before the image was edited in WordPress (`_wp_attachment_backup_sizes`): the unedited
 *   original it was cut from, which is a different picture from the edited file;
 * - a `-WxH` name WordPress no longer lists: the file it was cut from, found by its name;
 * - a size whose shape differs from its source (a square crop of a wide picture): that copy itself, because
 *   no resize of the source shows the same picture;
 * - a file on disk that no attachment owns (an upload whose attachment was deleted): that file.
 * Anything else is not in the backup and stays as it was.
 */
final class WordPressMedia
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** Image types SilverStripe can store but browsers cannot show: WordPress's JPEG copy stands in. */
    private const UNVIEWABLE = ['heic', 'heif', 'avif'];

    /** Image types the copies may use. */
    private const VIEWABLE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Shapes closer than this (2%) count as the same picture, resized. */
    private const SAME_SHAPE = 0.02;

    private const SITE_UPLOADS = '#^(?:(?:https?:)?//(?:www\.)?lynxtriathlon\.ca)?/wp-content/uploads/#i';

    /** @var list<string> */
    public array $notes = [];

    /** @var array<int, array{file: string, title: string, alt: string, width: ?int, height: ?int}> */
    private array $attachments = [];

    /** @var array<string, array{0: string, 1: ?int, 2: ?int, 3: int}> uploads path => [source, width, height, attachment] */
    private array $renditions = [];

    /** @var array<string, array{0: string, 1: ?int, 2: ?int, 3: int}> uploads path => [source, width, height, attachment] from before an edit */
    private array $preEdit = [];

    /** @var array<string, array{0: int, 1: int}> source => its width and height, where WordPress recorded them */
    private array $dims = [];

    /** @var array<string, list<array{0: string, 1: int, 2: int}>> source => the copies WordPress cut from it */
    private array $copies = [];

    /** @var callable(string): ?int */
    private $fileSize;

    /** @var array<int, string> imported file ID => its name, for the [video] fallback links */
    private array $names = [];

    /**
     * @param array<int, array{file: string, title?: string, alt?: string, metadata?: mixed, backup_sizes?: mixed}> $attachments
     *     WordPress attachment ID => `_wp_attached_file`, post_title, `_wp_attachment_image_alt`, and the unserialized
     *     `_wp_attachment_metadata` and `_wp_attachment_backup_sizes`
     * @param callable(string $path): ?int $fileSize the size in bytes of a file under wp-content/uploads/, or null
     *     when the backup does not hold it
     */
    public function __construct(array $attachments, callable $fileSize)
    {
        $this->fileSize = $fileSize;
        ksort($attachments);
        // The attachments' own files first, so a file is always its own attachment's, never another's size.
        foreach ($attachments as $id => $a) {
            $file = ltrim((string) $a['file'], '/');
            $meta = is_array($a['metadata'] ?? null) ? $a['metadata'] : [];
            $width = isset($meta['width']) ? (int) $meta['width'] : null;
            $height = isset($meta['height']) ? (int) $meta['height'] : null;
            $this->attachments[$id] = ['file' => $file, 'title' => (string) ($a['title'] ?? ''),
                'alt' => (string) ($a['alt'] ?? ''), 'width' => $width, 'height' => $height];
            $this->renditions[$file] ??= [$file, $width, $height, $id];
            if ($width && $height) {
                $this->dims[$file] ??= [$width, $height];
            }
        }
        foreach ($attachments as $id => $a) {
            $file = $this->attachments[$id]['file'];
            $dir = self::dir($file);
            $meta = is_array($a['metadata'] ?? null) ? $a['metadata'] : [];
            [$width, $height] = [$this->attachments[$id]['width'], $this->attachments[$id]['height']];
            if (!empty($meta['original_image'])) {
                $this->renditions[$dir . $meta['original_image']] ??= [$file, $width, $height, $id];
            }
            foreach (is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [] as $size) {
                if (!empty($size['file'])) {
                    $this->renditions[$dir . $size['file']] ??= [$file, (int) ($size['width'] ?? 0) ?: null, (int) ($size['height'] ?? 0) ?: null, $id];
                    $this->copies[$file][] = [$dir . $size['file'], (int) ($size['width'] ?? 0), (int) ($size['height'] ?? 0)];
                }
            }
            $this->indexBackupSizes($id, $dir, is_array($a['backup_sizes'] ?? null) ? $a['backup_sizes'] : []);
        }
    }

    /**
     * Sizes from before an edit, grouped by edit: `full-orig`, `large-orig` ... and `full-<time>`, `large-<time>`
     * for later edits. Each group was cut from its own full file.
     */
    private function indexBackupSizes(int $id, string $dir, array $backup): void
    {
        $groups = [];
        foreach ($backup as $key => $size) {
            if (is_array($size) && !empty($size['file']) && preg_match('/^(.+)-([^-]+)$/', (string) $key, $m)) {
                $groups[$m[2]][$m[1]] = $size;
            }
        }
        foreach ($groups as $group) {
            $full = $group['full'] ?? null;
            $source = $full ? $dir . $full['file'] : $dir . self::stripSize((string) reset($group)['file']);
            if ($full && !empty($full['width']) && !empty($full['height'])) {
                $this->dims[$source] ??= [(int) $full['width'], (int) $full['height']];
                $this->renditions[$source] ??= [$source, (int) $full['width'], (int) $full['height'], $id];
            }
            foreach ($group as $name => $size) {
                if ($name !== 'full') {
                    $hit = [$source, (int) ($size['width'] ?? 0) ?: null, (int) ($size['height'] ?? 0) ?: null, $id];
                    $this->renditions[$dir . $size['file']] ??= $hit;
                    $this->preEdit[$dir . $size['file']] ??= $hit;
                }
            }
        }
    }

    /** @return list<int> every attachment ID, lowest first */
    public function attachmentIds(): array
    {
        return array_keys($this->attachments);
    }

    /** @return array{file: string, title: string, alt: string, width: ?int, height: ?int}|null */
    public function attachment(int $id): ?array
    {
        return $this->attachments[$id] ?? null;
    }

    /**
     * The file that stands for an attachment in the media library, or null (with a note) when there is none
     * to import: not in the backup, too large, or an image type browsers cannot show with no JPEG copy.
     */
    public function librarySource(int $id): ?string
    {
        $a = $this->attachments[$id] ?? null;
        if ($a === null) {
            return null;
        }
        return $this->importable($a['file'], "attachment {$id}");
    }

    /**
     * Where an upload reference points.
     *
     * @param string $path the path under wp-content/uploads/, decoded (`2019/07/swim-300x200.jpg`)
     * @return array{source: string, attachment: ?int, width: ?int, height: ?int}|null the file to import, the
     *     attachment it belongs to, and the size of the copy the reference named (null when unknown); null when
     *     the backup has nothing for it
     */
    public function resolve(string $path): ?array
    {
        $path = ltrim($path, '/');
        $hit = $this->renditions[$path] ?? null;
        if ($hit === null && preg_match('/^(.*)-(\d+)x(\d+)(\.[A-Za-z0-9]+)$/', $path, $m)) {
            $base = $m[1] . $m[4];
            if (isset($this->renditions[$base])) {
                $hit = [$this->renditions[$base][0], (int) $m[2], (int) $m[3], $this->renditions[$base][3]];
            } elseif (($this->fileSize)($base) !== null) {
                $hit = [$base, (int) $m[2], (int) $m[3], null];
            }
        }
        if ($hit === null && ($this->fileSize)($path) !== null) {
            $hit = [$path, null, null, null];
        }
        if ($hit === null) {
            return null;
        }
        [$source, $width, $height, $attachment] = $hit;
        if ($source !== $path && $width && $height && isset($this->dims[$source]) && !self::sameShape([$width, $height], $this->dims[$source])) {
            // A different shape from the file it is listed under. WordPress keeps listing an old size on an edited
            // image when the edit made no new one: then it was cut from the unedited original. Otherwise it is a
            // crop, and the copy itself is the picture.
            $before = $this->preEdit[$path] ?? null;
            if ($before && isset($this->dims[$before[0]]) && self::sameShape([$width, $height], $this->dims[$before[0]])
                && ($this->fileSize)($before[0]) !== null) {
                [$source, $attachment] = [$before[0], $before[3]];
            } elseif (($this->fileSize)($path) !== null) {
                $source = $path;
            }
        }
        $source = $this->importable($source, $path);
        return $source === null ? null : ['source' => $source, 'attachment' => $attachment, 'width' => $width, 'height' => $height];
    }

    /** $file, or the JPEG copy that stands in for it; null (with a note) when it cannot be imported. */
    private function importable(string $file, string $context): ?string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (in_array($ext, self::UNVIEWABLE, true)) {
            $copy = $this->jpegCopy($file);
            if ($copy === null) {
                $this->notes[] = "{$context}: {$file} is a .{$ext} image browsers cannot show and WordPress made no JPEG copy of it; not imported";
                return null;
            }
            $file = $copy;
        }
        $bytes = ($this->fileSize)($file);
        if ($bytes === null) {
            $this->notes[] = "{$context}: {$file} is not in the backup; not imported";
            return null;
        }
        if ($bytes > self::MAX_BYTES) {
            $this->notes[] = sprintf('%s: %s is %.0f MB, over the %d MB limit; not imported', $context, $file, $bytes / 1048576, self::MAX_BYTES / 1048576);
            return null;
        }
        return $file;
    }

    /** The JPEG of the same name beside it, else the largest copy WordPress cut from it in a type browsers show. */
    private function jpegCopy(string $file): ?string
    {
        $stem = substr($file, 0, -strlen(pathinfo($file, PATHINFO_EXTENSION)) - 1);
        foreach (['.jpg', '.jpeg', '.JPG', '.JPEG'] as $ext) {
            if (($this->fileSize)($stem . $ext) !== null) {
                return $stem . $ext;
            }
        }
        $best = null;
        foreach ($this->copies[$file] ?? [] as [$copy, $width, $height]) {
            if (in_array(strtolower(pathinfo($copy, PATHINFO_EXTENSION)), self::VIEWABLE, true)
                && ($this->fileSize)($copy) !== null && ($best === null || $width * $height > $best[1])) {
                $best = [$copy, $width * $height];
            }
        }
        return $best[0] ?? null;
    }

    // --- Rewriting content -------------------------------------------------------------------------

    /**
     * Rewrites the upload references in one stored Content value:
     * - `<img>` becomes an `[image]` shortcode at the width the content showed it (its width attribute, else the
     *   copy's width), with the height from the file's own shape, as the theme's `height: auto` displayed it.
     *   Its class (alignleft, wp-image-N ...), alt and title stay; srcset, sizes and other attributes go: the
     *   shortcode allows none of them, and SilverStripe adds loading="lazy" itself.
     * - every other href or src (links to files, the full-size links around images, `<video>` sources) becomes
     *   `[file_link,id=N]`; a link whose text is the old address shows the file's name instead.
     * References the backup cannot answer stay exactly as they were.
     *
     * @param callable(array{source: string, attachment: ?int, width: ?int, height: ?int} $resolved): ?array{id: int, url: string, image: bool, width: int, height: int, name: string} $fileFor
     *     the imported file for a resolved reference, or null
     */
    public function rewrite(string $html, callable $fileFor, string $context = ''): string
    {
        if (stripos($html, '/wp-content/uploads/') === false) {
            return $html;
        }
        $find = function (string $url) use ($fileFor, $context): ?array {
            $ref = self::uploadsPath($url);
            if ($ref === null) {
                return null;
            }
            $resolved = $this->resolve($ref[0]);
            $file = $resolved ? $fileFor($resolved) : null;
            if ($file === null) {
                $this->notes[] = 'upload reference left as it was (not in the backup): /wp-content/uploads/' . $ref[0] . ($context !== '' ? " in \"{$context}\"" : '');
                return null;
            }
            $this->names[$file['id']] = $file['name'];
            return [$file, $resolved, $ref[1]];
        };

        $html = (string) preg_replace_callback('/<img\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>/i', function (array $m) use ($find) {
            $attrs = self::attributes($m[0]);
            $found = isset($attrs['src']) ? $find($attrs['src']) : null;
            if ($found === null || !$found[0]['image']) {
                return $m[0];
            }
            [$file, $resolved] = $found;
            $width = (int) ($attrs['width'] ?? 0) ?: ($resolved['width'] ?: $file['width']);
            $height = $file['width'] > 0 ? (int) round($width * $file['height'] / $file['width']) : (int) ($attrs['height'] ?? 0);
            $args = ['src' => $file['url'], 'id' => $file['id'], 'width' => $width, 'height' => $height];
            foreach (['class', 'title'] as $keep) {
                if (isset($attrs[$keep]) && trim($attrs[$keep]) !== '') {
                    $args[$keep] = $attrs[$keep];
                }
            }
            $args['alt'] = $attrs['alt'] ?? '';
            return '[image ' . implode(' ', array_map(
                static fn ($k, $v) => $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '"',
                array_keys($args),
                $args
            )) . ']';
        }, $html);

        $html = (string) preg_replace_callback('/(<[a-zA-Z][^>]*?\s(?:href|src)\s*=\s*)(["\'])(.*?)\2/s', function (array $m) use ($find) {
            $found = $find(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($found === null) {
                return $m[0];
            }
            return $m[1] . $m[2] . '[file_link,id=' . $found[0]['id'] . ']' . htmlspecialchars($found[2], ENT_QUOTES, 'UTF-8') . $m[2];
        }, $html);

        // WordPress's [video] fallback link shows its address as text: show the file's name instead.
        return (string) preg_replace_callback(
            '#(<a\s[^>]*href="\[file_link,id=(\d+)\][^"]*"[^>]*>)\s*(?:(?:https?:)?//(?:www\.)?lynxtriathlon\.ca)?/wp-content/uploads/[^<\s]+\s*(</a>)#i',
            fn (array $m) => isset($this->names[(int) $m[2]])
                ? $m[1] . htmlspecialchars($this->names[(int) $m[2]], ENT_QUOTES, 'UTF-8') . $m[3] : $m[0],
            $html
        );
    }

    /**
     * The path under wp-content/uploads/ of a root-relative or site-absolute upload address, decoded, and its
     * #fragment; null for any other address.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function uploadsPath(string $url): ?array
    {
        $url = trim($url);
        if (!preg_match(self::SITE_UPLOADS, $url, $m)) {
            return null;
        }
        $rest = substr($url, strlen($m[0]));
        $fragment = '';
        if (($hash = strpos($rest, '#')) !== false) {
            $fragment = substr($rest, $hash);
            $rest = substr($rest, 0, $hash);
        }
        if (($q = strpos($rest, '?')) !== false) {
            $rest = substr($rest, 0, $q);
        }
        $path = rawurldecode($rest);
        return $path === '' ? null : [$path, $fragment];
    }

    /** @return array<string, string> lower-case attribute name => decoded value */
    private static function attributes(string $tag): array
    {
        $attrs = [];
        $inner = (string) preg_replace('/^<\w+|\/?>$/', '', $tag);
        preg_match_all('/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $inner, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $value = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
            $attrs[strtolower($m[1])] ??= html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $attrs;
    }

    private static function sameShape(array $a, array $b): bool
    {
        if (!$a[0] || !$a[1] || !$b[0] || !$b[1]) {
            return true;
        }
        $ra = $a[0] / $a[1];
        $rb = $b[0] / $b[1];
        return abs($ra - $rb) / $rb <= self::SAME_SHAPE;
    }

    private static function dir(string $file): string
    {
        $dir = dirname($file);
        return $dir === '.' ? '' : $dir . '/';
    }

    private static function stripSize(string $name): string
    {
        return (string) preg_replace('/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $name);
    }
}
