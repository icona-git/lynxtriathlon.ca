<?php

namespace App\Models;

use App\Pages\HomePage;
use Override;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetContainer;
use SilverStripe\Forms\TextField;
use SilverStripe\LinkField\Form\LinkField;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\Versioned\Versioned;

/**
 * One slide of the home page slider: a photo, an optional heading and line of text, and a button.
 *
 * The WordPress site kept its four slides in the i-max theme's Customizer settings (itrans_slide1..4_*).
 * Here they are records an editor adds, edits and drags into order on the home page's Slider tab. Like a
 * Bucket, a slide is versioned and owned by its page: it goes live when the home page is published.
 */
class HomeSlide extends DataObject
{
    private static $table_name = 'HomeSlide';
    private static $singular_name = 'Slide';
    private static $plural_name = 'Slides';
    private static $default_sort = 'Sort';

    private static $versioned_gridfield_extensions = true;
    private static $extensions = [
        Versioned::class,
    ];

    private static $db = [
        'Title' => 'Varchar(255)',
        'Text' => 'Varchar(255)',
        'Sort' => 'Int',
    ];

    private static $has_one = [
        'HomePage' => HomePage::class,
        'Image' => Image::class,
        'Link' => Link::class,
    ];

    private static $owns = [
        'Image',
        'Link',
    ];

    private static $cascade_deletes = [
        'Link',
    ];

    private static $cascade_duplicates = [
        'Link',
    ];

    private static $summary_fields = [
        'Preview' => 'Photo',
        'Title' => 'Heading',
        'Text' => 'Text',
        'Link.Title' => 'Button',
    ];

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName(['HomePageID', 'Sort', 'Link', 'LinkID']);

        $fields->addFieldToTab('Root.Main', TextField::create('Title', 'Heading')
            ->setDescription('Optional. Shown in large white type at the bottom left of the photo.'));
        $fields->addFieldToTab('Root.Main', TextField::create('Text', 'Text')
            ->setDescription('Optional. One short line under the heading.'));
        $fields->addFieldToTab('Root.Main', LinkField::create('Link', 'Button')
            ->setDescription('The button under the text: where it goes and what it says.'));

        $upload = UploadField::create('Image', 'Photo');
        $upload->setFolderName('Slides');
        $upload->setAllowedExtensions(['jpg', 'jpeg', 'png', 'webp']);
        $upload->setDescription('Landscape, at least 1600 x 900. It is cropped to fill the screen, keeping the '
            . 'centre. The heading, text and button sit over the bottom left of the photo: they must never cover '
            . 'a face, so check the slide on a phone and on a wide screen after changing it.');
        $fields->addFieldToTab('Root.Main', $upload);

        return $fields;
    }

    /** The photo at the size the old theme cut its slides to (1600 x 900, cropped). */
    public function SlideImage(): ?AssetContainer
    {
        $image = $this->Image();
        if (!$image || !$image->exists()) {
            return null;
        }
        return $image->Fill(1600, 900);
    }

    public function getPreview(): DBHTMLText|string
    {
        $image = $this->Image();
        if ($image && $image->exists() && $image->getIsImage()) {
            $thumb = $image->FitMax(150, 75);
            if ($thumb) {
                $html = DBHTMLText::create('Preview');
                $html->setValue('<img src="' . htmlspecialchars((string) $thumb->getURL(), ENT_QUOTES) . '" alt="">');
                return $html;
            }
        }
        return '';
    }
}
