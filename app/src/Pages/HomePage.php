<?php
namespace App\Pages;

use App\Models\HomeSlide;
use Override;
use Page;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

/**
 * The home page. As on the WordPress site it is the slider and nothing else: the old "Home" page had an
 * empty body, used the full-width template and showed the i-max theme's banner slider. Anything typed into
 * Content, or added as blocks, appears under the slider.
 */
class HomePage extends Page
{
    private static $table_name = 'HomePage';
    private static $cms_icon_class = 'font-icon-p-home';
    private static $class_description = 'Home Page of the Site';

    private static $has_many = [
        'Slides' => HomeSlide::class,
    ];

    private static $owns = [
        'Slides',
    ];

    private static $cascade_deletes = [
        'Slides',
    ];

    private static $cascade_duplicates = [
        'Slides',
    ];

    private static $defaults = [
        // The WordPress home page used the theme's "TX Full Width" template.
        'FullWidth' => 1,
    ];

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        $config = GridFieldConfig_RecordEditor::create();
        $config->addComponent(GridFieldOrderableRows::create('Sort'));
        $grid = GridField::create('Slides', 'Slides', $this->Slides(), $config);
        $grid->setDescription('The photos that rotate at the top of the home page, in this order. Drag a row to '
            . 'move it. A slide needs a photo to be shown. Slides go live when this page is published.');
        $fields->addFieldToTab('Root.Slider', $grid);

        return $fields;
    }

    /** The slides the slider shows: in order, and only those with a photo (as the old theme did). */
    public function SliderSlides()
    {
        return $this->Slides()->filter('ImageID:GreaterThan', 0)->sort('Sort');
    }

    #[Override]
    protected function bodyTypeClasses(): array
    {
        return ['home', 'page'];
    }
}
