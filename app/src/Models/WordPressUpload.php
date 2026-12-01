<?php

namespace App\Models;

use SilverStripe\Assets\File;
use SilverStripe\ORM\DataObject;

/**
 * One old WordPress file address, /wp-content/uploads/<Path>, and the imported file that now stands for it.
 *
 * Filled by the media import (App\Tasks\ImportWordPressMediaTask, step 4): one row for every file in the
 * backup's uploads folder that resolves to an imported file. That is the attachment's own file and also its
 * -WxH copies, its pre-scaling original, its sizes from before an edit, the HEIC beside its JPEG copy, and so on
 * (App\Import\WordPressMedia::resolve()). App\Control\WordPressUploadsController answers the old address from it.
 *
 * Not versioned and not edited in the CMS. Whether the address redirects is decided at request time by the file
 * itself: published, it redirects; unpublished or deleted, the address answers 404 like the file.
 *
 * @property string $Path the path under wp-content/uploads/, decoded, exactly as WordPress stored it
 * @property string $PathHash sha1 of Path: an exact, case-sensitive lookup (the table's collation is not)
 * @property int $FileID
 * @method File File()
 */
class WordPressUpload extends DataObject
{
    private static $table_name = 'WordPressUpload';

    private static $db = [
        'Path' => 'Varchar(255)',
        'PathHash' => 'Varchar(40)',
    ];

    private static $has_one = [
        'File' => File::class,
    ];

    private static $indexes = [
        'PathHash' => [
            'type' => 'unique',
            'columns' => ['PathHash'],
        ],
    ];

    private static $singular_name = 'Old WordPress file address';

    private static $plural_name = 'Old WordPress file addresses';

    public static function hashPath(string $path): string
    {
        return sha1($path);
    }

    /** The row for this exact path, or null. */
    public static function forPath(string $path): ?static
    {
        $row = static::get()->filter('PathHash', static::hashPath($path))->first();
        return $row && $row->Path === $path ? $row : null;
    }
}
