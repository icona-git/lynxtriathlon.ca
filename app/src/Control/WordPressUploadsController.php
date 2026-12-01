<?php

namespace App\Control;

use App\Models\WordPressUpload;
use App\Tasks\ImportWordPressMediaTask;
use SilverStripe\Assets\File;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Old WordPress file addresses, /wp-content/uploads/<path> (app/_config/routes.yml), so links to the old site's
 * PDFs and images from elsewhere keep working.
 *
 * The address answers a 301 to the file that now stands for it, found in this order:
 * 1. the App\Models\WordPressUpload row for the path, which the media import made from the backup: it covers
 *    WordPress's -WxH copies, -scaled originals, edited images and the renamed files;
 * 2. a file at Uploads/<path>, which WordPress's own path is for 643 of the 652 library files, so a server
 *    whose media import did not record the table still answers those.
 * A file that is not published (Dave, 2026-11-30: files not on the live site stay unpublished), that the
 * visitor may not see, or whose contents are missing answers 404, exactly like the file's own address. So does a
 * path that matches nothing. The lookup runs in the stage of the request, so a CMS user previewing drafts
 * (?stage=Stage) is sent to a draft file they can see, as the file's own address would serve it.
 *
 * A request only gets here when no real file has that path: the web server serves existing files itself
 * (public/.htaccess sends everything else to index.php).
 */
class WordPressUploadsController extends Controller
{
    private static $url_handlers = [
        '$Filename' => 'handleFile',
    ];

    private static $allowed_actions = [
        'handleFile',
    ];

    public function handleFile(HTTPRequest $request): HTTPResponse
    {
        $path = self::requestedPath($request);
        $file = $path === null ? null : self::fileFor($path);
        if ($file === null) {
            return $this->httpError(404, 'The requested file could not be found.');
        }
        return $this->redirect(Director::absoluteURL((string) $file->getURL()), 301);
    }

    /**
     * The file an old upload path now answers with, or null when the address should answer 404.
     *
     * @param string $path the path under wp-content/uploads/, decoded (`2019/07/swim-300x225.jpg`)
     */
    public static function fileFor(string $path): ?File
    {
        $row = WordPressUpload::forPath($path);
        $file = $row ? File::get()->byID((int) $row->FileID) : null;
        if (!$file) {
            $filename = ImportWordPressMediaTask::FOLDER . '/' . $path;
            $file = File::get()->filter('FileFilename', $filename)->first();
            $file = $file && $file->getFilename() === $filename ? $file : null; // the column's collation ignores case
        }
        if (!$file || !$file->canView() || !$file->exists()) {
            return null;
        }
        return $file;
    }

    /**
     * The decoded path after /wp-content/uploads/, or null when it is not a plain relative path. The router has
     * already taken the first two segments and split off the extension; the URL is still percent-encoded.
     */
    private static function requestedPath(HTTPRequest $request): ?string
    {
        $parts = [];
        $next = $request->param('Filename');
        while ($next !== null && $next !== '') {
            $parts[] = rawurldecode((string) $next);
            $next = $request->shift();
        }
        if (!$parts) {
            return null;
        }
        $path = implode('/', $parts) . ($request->getExtension() ? '.' . $request->getExtension() : '');
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.') || str_contains($part, '/')) {
                return null;
            }
        }
        if (str_contains($path, "\0") || !mb_check_encoding($path, 'UTF-8')) {
            return null;
        }
        return $path;
    }
}
