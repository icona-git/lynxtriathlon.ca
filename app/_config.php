<?php

use SilverStripe\TinyMCE\TinyMCEConfig;
use SilverStripe\View\Parsers\ShortcodeParser;

// The site's clock is UTC everywhere (laptop, staging, production), set here so no server setting can change
// it. Do NOT set it to America/Edmonton, in php.ini or here. Alberta stopped changing its clocks, and where
// the system's time-zone data knows that but PHP's intl library (ICU) does not yet, the two disagree by an
// hour in winter. SilverStripe reads a date with one and writes it with the other, so under
// America/Edmonton every winter date is saved a day early and every winter time an hour early (found
// 2026-11-30 on DDEV: PHP 8.4, ICU 76.1; a race on December 1 was stored as November 30). Under UTC they
// agree. What visitors see is converted to the club's time where it matters: post addresses and post dates
// (CustomBlogPost::getURLDateParts(), LocalPublishDate()) and "today" for the race list
// (RaceListPage::today()).
date_default_timezone_set('UTC');

// TinyMCEConfig::get('cms')
//     ->enablePlugins('hr');
TinyMCEConfig::get('cms')
    ->enablePlugins('hr')
    ->setButtonsForLine(1, ['styles','|','bold', 'italic','alignleft','aligncenter','alignright','|','removeformat','visualblocks','code' ])
    ->setButtonsForLine(2, ['bullist','numlist','outdent','indent','|','blockquote','hr','|','sslink', 'unlink', 'ssmedia'] )
    ->setOption('importcss_append', true)
    ->setOption('extended_valid_elements', 'small');


ShortcodeParser::get('default')->register('youtube', ['Page', 'YouTubeShortCode']);
