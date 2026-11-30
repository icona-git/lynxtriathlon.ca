<?php

namespace App\Tests;

use App\Import\WordPressFormatting as WP;
use SilverStripe\Dev\SapphireTest;

/**
 * Hand-written cases for the WordPress formatting port. Every expected string is what the real WordPress 7.1.5
 * functions returned for that input (silverstripe-cache/wp-format-check/cases.php runs them), not what looks right.
 * The full byte-for-byte proof over every post lives in silverstripe-cache/wp-format-check/run.php.
 */
class WordPressFormattingTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const TAGS = ['caption', 'wp_caption', 'video', 'embed', 'contact-form-7'];

    public function testDoubleNewlineMakesParagraphs(): void
    {
        $this->assertSame("<p>One</p>\n<p>Two</p>\n", WP::autop("One\n\nTwo"));
    }

    public function testSingleNewlineMakesBr(): void
    {
        $this->assertSame("<p>One<br />\nTwo</p>\n", WP::autop("One\nTwo"));
        $this->assertSame("<p>One\nTwo</p>\n", WP::autop("One\nTwo", false));
    }

    public function testBlockElementsAreNotWrapped(): void
    {
        $this->assertSame(
            "<div>x</div>\n<h2>H</h2>\n<p>text</p>\n",
            WP::autop("<div>x</div>\n<h2>H</h2>\ntext")
        );
    }

    public function testPreIsUntouched(): void
    {
        $this->assertSame(
            "<p>Before</p>\n<pre>a\n\nb\n\"c\"</pre>\n<p>After</p>\n",
            WP::autop("Before\n\n<pre>a\n\nb\n\"c\"</pre>\n\nAfter")
        );
    }

    public function testStandaloneCaptionIsNotWrappedInP(): void
    {
        $in = "Intro\n\n[caption id=\"a\" width=\"10\"]<img src=\"a.jpg\" /> Cap[/caption]\n\nAfter";
        $this->assertSame(
            "<p>Intro</p>\n[caption id=\"a\" width=\"10\"]<img src=\"a.jpg\" /> Cap[/caption]\n<p>After</p>\n",
            WP::shortcodeUnautop(WP::autop($in), self::TAGS)
        );
    }

    public function testInlineShortcodeKeepsItsParagraph(): void
    {
        $this->assertSame(
            "<p>Words [caption]x[/caption] more</p>\n",
            WP::shortcodeUnautop(WP::autop('Words [caption]x[/caption] more'), self::TAGS)
        );
    }

    public function testTexturizeQuotesApostrophesDashesEllipsisPrimes(): void
    {
        $this->assertSame(
            'He said &#8220;hi&#8221; and it&#8217;s Bob&#8217;s &#8216;ok&#8217; &#8212; fine&#8230; 5&#8242; 10&#8243; 9&#215;9 &#8217;tis',
            WP::texturize('He said "hi" and it\'s Bob\'s \'ok\' -- fine... 5\' 10" 9x9 \'tis')
        );
        $this->assertSame('a &#8212; b &#8212; c &#8211; d', WP::texturize('a -- b --- c - d'));
    }

    public function testTexturizeSkipsCodeAndTagAttributes(): void
    {
        $this->assertSame('<code>"x" -- y</code> &#8220;z&#8221;', WP::texturize('<code>"x" -- y</code> "z"'));
        $this->assertSame(
            '<a title="it\'s" href="/a--b">&#8220;go&#8221;</a>',
            WP::texturize('<a title="it\'s" href="/a--b">"go"</a>')
        );
    }

    public function testTexturizeSkipsRegisteredShortcodeBrackets(): void
    {
        $this->assertSame(
            '[video src="a--b" title="x"] &#8220;out&#8221;',
            WP::texturize('[video src="a--b" title="x"] "out"', self::TAGS)
        );
        // An unregistered tag is ordinary text, and a later call with other tags is not affected by an earlier one.
        $this->assertSame('[video src=&#8221;x&#8221;]', WP::texturize('[video src="x"]', []));
        $this->assertSame('[video src="x"]', WP::texturize('[video src="x"]', ['video']));
    }

    public function testSmiliesBecomeEmoji(): void
    {
        $this->assertSame(
            "Fun \u{1F642} and \u{1F60E} ok \u{1F600} but not:) or <code>:)</code>\n:mrgreen: end",
            WP::convertSmilies("Fun :) and 8-) ok :D but not:) or <code>:)</code>\n:mrgreen: end")
        );
    }

    public function testWordpressIsCapitalised(): void
    {
        $this->assertSame(
            'It is WordPress, (WordPress) and <b>WordPress</b> but XWordpress',
            WP::capitalPDangit('It is Wordpress, (Wordpress) and <b>Wordpress</b> but XWordpress')
        );
    }

    public function testTheContentChain(): void
    {
        $in = "Wordpress says \"hi\" :)\n\nsecond\nline\n\n[caption]\"c\"[/caption]";
        $this->assertSame(
            "<p>WordPress says &#8220;hi&#8221; \u{1F642}</p>\n<p>second<br />\nline</p>\n[caption]&#8220;c&#8221;[/caption]\n",
            WP::theContent($in, self::TAGS)
        );
    }
}
