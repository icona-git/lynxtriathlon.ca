<?php

namespace App\Tasks;

use RuntimeException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\RedirectedURLs\Model\RedirectedURL;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Creates the CMS > Redirects records listed in app/seed/redirects.yml: old WordPress addresses that content links
 * to but no page answers, each pointing at a page (silverstripe/redirectedurls, "A page on your website"), so the
 * redirect follows the page if it is renamed. A redirect acts only when its address would otherwise answer 404.
 *
 *   vendor/bin/sake tasks:seed-redirects
 *
 * Run it after the WordPress import (it makes the pages). Safe on every re-run: a redirect that exists for an
 * address is never changed, even when it points somewhere else (an editor's choice wins); the task says so.
 * Redirect records are not versioned: they act as soon as they are written.
 *
 * The whole file is checked first: an address that is not a plain path, a duplicate, or a target that is not a
 * published page stops the task with nothing written.
 */
class SeedRedirectsTask extends BuildTask
{
    // Writes content: CLI only, so no CMS user can run it from /dev/tasks on a live site.
    private static bool $can_run_in_browser = false;

    protected static string $commandName = 'seed-redirects';

    protected string $title = 'Seed the redirects for old WordPress addresses';

    protected static string $description = 'Create the CMS > Redirects records in app/seed/redirects.yml (old address '
        . 'to a page). Never changes a redirect that exists.';

    public const FILE = 'app/seed/redirects.yml';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $path = BASE_PATH . '/' . self::FILE;
        if (!is_file($path)) {
            $output->writeln("[stop] {$path} not found");
            return 1;
        }
        try {
            $lines = $this->seed((array) (Yaml::parseFile($path)['redirects'] ?? []));
        } catch (RuntimeException $e) {
            $output->writeln('[stop] ' . $e->getMessage() . ' Nothing was written.');
            return 1;
        }
        foreach ($lines as $line) {
            $output->writeln($line);
        }
        return 0;
    }

    /**
     * Checks every entry, then creates the redirects that do not exist. Public for the tests.
     *
     * @param list<array{from?: mixed, to?: mixed}> $entries
     * @return list<string> one line per entry
     */
    public function seed(array $entries): array
    {
        $plan = [];
        foreach ($entries as $i => $entry) {
            $from = (string) ($entry['from'] ?? '');
            $to = (string) ($entry['to'] ?? '');
            if (!preg_match('#^/[a-z0-9][a-z0-9/_-]*$#', $from)) {
                throw new RuntimeException("entry {$i}: \"{$from}\" is not a plain lower-case path such as /old-page/.");
            }
            $base = '/' . trim($from, '/');
            if (isset($plan[$base])) {
                throw new RuntimeException("entry {$i}: {$from} is listed twice.");
            }
            $existing = RedirectedURL::get()->filter('FromBase', $base)->filter('FromQuerystring', [null, ''])->first();
            $page = Versioned::get_by_stage(SiteTree::class, Versioned::LIVE)->byID((int) SiteTree::get_by_link($to)?->ID);
            // The target must be a published page only where a redirect is to be made: once made, the redirect
            // follows its page, and a renamed page no longer answers at the address in the file.
            if (!$page && !$existing) {
                throw new RuntimeException("entry {$i}: no published page answers at {$to}.");
            }
            $plan[$base] = [$from, $page, $existing];
        }

        $lines = [];
        foreach ($plan as $base => [$from, $page, $existing]) {
            if ($existing) {
                $lines[] = $page && (int) $existing->LinkToID === (int) $page->ID
                    ? "  [ok] {$from} already redirects to {$page->Link()}"
                    : "  [keep] {$from} already has a redirect, to " . self::display((string) $existing->Link()) . '; left as it is';
                continue;
            }
            $redirect = RedirectedURL::create();
            $redirect->FromBase = $base;
            $redirect->RedirectionType = 'Internal';
            $redirect->LinkToID = $page->ID;
            // Only used if the page is ever deleted: then the old address goes nowhere, not to the home page.
            $redirect->To = $page->Link();
            $redirect->write();
            $lines[] = "  [create] {$from} redirects to {$page->Link()}";
        }
        return $lines;
    }

    /** A redirect's target as an address: RedirectedURL::Link() gives a page's link without its leading slash. */
    private static function display(string $link): string
    {
        if ($link === '') {
            return '(nothing)';
        }
        return preg_match('#^(/|[a-z][a-z0-9+.-]*:)#i', $link) ? $link : '/' . $link;
    }
}
