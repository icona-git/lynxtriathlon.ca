# lynxtriathlon.ca

The website for Lynx Triathlon, a triathlon and swim club in Calgary. Built by ICONA on SilverStripe 6 from
ICONA's SS6 starter (`icona-ss6-starter` main `505428a`; see CHANGELOG.md for what that carries). It replaces
the WordPress site of the same address and is a platform move, not a redesign: the pages, the blog and the
look stay as they were.

The project docs live in the folder above this repo: `LYNX-SS6-HANDOFF-2026-11-30.md` (decisions and the
build checklist), `LYNX-WP-ANALYSIS-2026-11-30.md` (what the WordPress site holds) and
`lynx-url-inventory-2026-11-30.csv` (every published address the new site must answer). The WordPress
backup zips beside them are the only content source. They hold credentials: read from them, never copy
`wp-config.php` or anything under `ai1wm-backups/` into this repo.

Stack: SilverStripe 6.2 (recipe-cms), PHP 8.4, MariaDB 10.11, elemental, userforms with reCAPTCHA v3, blog,
linkfield, googlesitemaps, SEO module, redirects (silverstripe/redirectedurls). Local: DDEV project
`lynxtriathlon`. Nothing runs on the Mac itself: PHP, Composer and Node run inside DDEV.

## Site rules

- **Same look as the WordPress site.** Layout, homepage slider, Open Sans headings, 16px body, colours and
  the blog sidebar follow the old `i-max` theme. No redesign.
- **Blog posts keep their dated addresses**, `/YYYY/MM/DD/post-slug/`, with no redirect. Every row of the
  URL inventory must resolve.
- **Drafts stay drafts.** Content that was unpublished in WordPress is imported unpublished. Nothing
  publishes it.
- **Navigation is the page tree** in page order, as it was: there was never a hand-built menu.
- **Race Listings is a list of race records**, not typed HTML. Past races hide themselves.
- **Not a law firm.** The schema type is `SportsClub` (`app/_config/seo.yml`, `business_type`). The starter's
  `PersonPage` and `PracticeAreaPage` are not used here.

## Identity

- Site title `LYNX TRIATHLON`, tagline `SWIM ● BIKE ● RUN ● CONNECT`. The WordPress site had no logo image:
  its header shows the title as text. `logo.svg` and `logo-white.svg` in the theme are still the starter's
  placeholders and go when the header is rebuilt.
- The favicon set in `public/` (`favicon.ico`, `favicon-32.png`, `icon-192.png`, `icon-512.png`,
  `apple-touch-icon.png`) is made from the WordPress site icon, `uploads/2019/11/cropped-LT-favicon-1.jpg`.
- `public/site.webmanifest` still carries the starter's `theme_color`. Set it with the design tokens.

## Run it locally

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
cp .env.example .env
ddev start
ddev composer install
ddev exec vendor/bin/sake db:build --flush
ddev exec vendor/bin/sake tasks:my-task
```

The site is at http://lynxtriathlon.ddev.site, the CMS at `/admin`, and Mailpit (every email the site sends
locally) at http://lynxtriathlon.ddev.site:8025. `tasks:my-task` registers the block variants (BlockStyle
rows) and creates the 404 and 500 error pages; it is safe to re-run. DDEV is registered at this real
`site.nosync` path, never through the `site` link beside it (DDEV's file sync cannot follow a link).

Theme build (after any change in `css/src` or `js/src`; commit `css/dist` and `js/dist`):

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec --dir /var/www/html/themes/app-theme npm ci
ddev exec --dir /var/www/html/themes/app-theme npm run build
```

## First deploy on a server

The repo is the code; three things exist only on the server, and a deploy that skips them looks fine and
serves a broken site: the `silverstripe-cache` folder, `composer install --no-dev` (which also rebuilds
`public/_resources`), and `db:build --flush` followed by `tasks:my-task`. Run `tasks:my-task` again once
Settings are filled and the built theme is deployed, or the static 404 and 500 pages keep the placeholder
site name. Then open `/admin/?flush=1` in a browser as an admin before probing anything.

## At launch

- Add the `Sitemap:` line to `public/robots.txt`, as one absolute URL on the canonical host (the apex,
  no www).
- `/sitemap.xml` must answer 200 with no `x-robots-tag` header, and its child sitemaps with no redirect.
- Contact page > Recipients holds at least one address, and one real test submission has arrived.
- reCAPTCHA keys in `.env` are a matched pair registered for the apex, www and staging hosts.

## Gates

Before every PR and before the first staging deploy:

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
bash scripts/lineage-check.sh
bash scripts/predeploy-audit.sh
```

Both must PASS. `lineage-check.sh` skips `.svg`, `composer.json` and `package.json`, so check those by hand.
`predeploy-audit.sh` is the canonical PDSP audit; never edit the copy here. Work happens on `rc/*` branches
and `main` is merged by a person.

## vendor/

Not tracked. Every environment runs `composer install` against `composer.lock` (PHP 8.4).
