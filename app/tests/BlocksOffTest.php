<?php

namespace App\Tests;

use App\Admin\BlockStyleAdmin;
use App\Pages\ContactPage;
use App\Pages\CustomBlog;
use App\Pages\CustomBlogPost;
use App\Pages\HomePage;
use App\Pages\RaceListPage;
use DNADesign\Elemental\Extensions\ElementalPageExtension;
use Page;
use SilverStripe\Admin\CMSMenu;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;

/**
 * Follow-up 7 after launch (Dave, 2026-12-02: blocks off): what an editor sees of the starter's leftovers. No Blocks
 * area, no Block Styles in the left menu, only the page types the club adds, and a Hero tab with Hero Title alone.
 *
 *   ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit --filter BlocksOffTest
 */
class BlocksOffTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const HIDDEN_HERO_FIELDS = ['HeroLayout', 'HeroLabel', 'HeroImage', 'HeroImageMobile', 'HeroFocusX', 'HeroContent'];

    public function testPagesHaveNoBlocksAreaAndOnlyHeroTitle(): void
    {
        $this->assertFalse(Page::singleton()->hasExtension(ElementalPageExtension::class));
        $blog = CustomBlog::create(['Title' => 'Blog']);
        $blog->write();
        foreach ([Page::class, HomePage::class, RaceListPage::class, ContactPage::class, CustomBlog::class] as $class) {
            $page = $class::create(['Title' => 'A page']);
            $page->write();
            $fields = $page->getCMSFields();
            $this->assertNull($fields->fieldByName('Root.Main.ElementalArea'), "{$class}: no Blocks area");
            $this->assertNull($fields->dataFieldByName('ElementalArea'), $class);
            $this->assertInstanceOf(HTMLEditorField::class, $fields->fieldByName('Root.Main.Content'), "{$class}: the page text is on Main");
            $hero = $fields->fieldByName('Root.Hero');
            $this->assertNotNull($hero, $class);
            $this->assertSame(['HeroTitle'], array_map(fn ($f) => $f->getName(), $hero->getChildren()->toArray()), "{$class}: Hero Title only");
            foreach (self::HIDDEN_HERO_FIELDS as $name) {
                $this->assertNull($fields->dataFieldByName($name), "{$class}: {$name} is not on any tab");
            }
        }

        // A post keeps its fields in the order editors know, with the featured image just above the text.
        $post = CustomBlogPost::create(['Title' => 'A post', 'ParentID' => $blog->ID]);
        $post->write();
        $main = array_map(fn ($f) => $f->getName(), $post->getCMSFields()->fieldByName('Root.Main')->getChildren()->toArray());
        $this->assertSame(['Title', 'URLSegment', 'MenuTitle', 'ExternalLink', 'DownloadableFile', 'FeaturedImage', 'Content', 'CustomSummary'], $main);
    }

    public function testAddNewPageOffersOnlyTheClubsTypes(): void
    {
        $types = ClassInfo::getValidSubClasses(SiteTree::class);
        SiteTree::singleton()->invokeWithExtensions('updateAllowedSubClasses', $types);
        $types = array_values($types);
        sort($types);
        $expected = [Page::class, ContactPage::class, CustomBlog::class, CustomBlogPost::class, HomePage::class, RaceListPage::class];
        sort($expected);
        $this->assertSame($expected, $types);
    }

    public function testAnErrorPageKeepsItsOwnTypeInTheSettingsList(): void
    {
        $this->logInWithPermission('ADMIN');
        $page = ErrorPage::create(['Title' => 'Page not found', 'ErrorCode' => 404]);
        $page->write();
        $source = $page->getSettingsFields()->dataFieldByName('ClassName')->getSource();
        $this->assertSame(ErrorPage::class, array_key_first($source), 'its own type, first: a Settings save never changes it');
        $this->assertArrayHasKey(Page::class, $source);
    }

    public function testBlockStylesAreOutOfTheLeftMenu(): void
    {
        $this->logInWithPermission('ADMIN');
        $codes = array_keys(CMSMenu::get_menu_items());
        $this->assertNotContains(CMSMenu::get_menu_code(BlockStyleAdmin::class), $codes);
        $this->assertContains(CMSMenu::get_menu_code(\SilverStripe\CMS\Controllers\CMSMain::class), $codes);
        $this->assertTrue(class_exists(BlockStyleAdmin::class), 'the screen itself stays, for ICONA');
    }
}
