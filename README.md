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

Stack: SilverStripe 6.2 (recipe-cms), PHP 8.4, MariaDB 10.11, elemental (installed, blocks off), userforms with
reCAPTCHA v3, blog, linkfield, googlesitemaps, SEO module, redirects (silverstripe/redirectedurls). Local: DDEV project
`lynxtriathlon`. Nothing runs on the Mac itself: PHP, Composer and Node run inside DDEV.

## Site rules

- **Same look as the WordPress site.** Layout, homepage slider, Open Sans headings, 16px body, colours and
  the footer lists (recent posts, archives, categories) follow the old `i-max` theme. No redesign. The one
  thing left out is search (below).
- **Blog posts keep their dated addresses**, `/YYYY/MM/DD/post-slug/`, with no redirect. Every row of the
  URL inventory must resolve, and every other old WordPress address redirects (section "Old WordPress
  addresses").
- **Drafts stay drafts.** Content that was unpublished in WordPress is imported unpublished. Nothing
  publishes it.
- **Navigation is the page tree** in page order, as it was: there was never a hand-built menu.
- **Race Listings is a list of race records**, not typed HTML. Past races hide themselves.
- **Not a law firm.** The schema type is `SportsClub` (`app/_config/seo.yml`, `business_type`). The starter's
  `PersonPage` and `PracticeAreaPage` are not used here.

## Identity

- Site title `LYNX TRIATHLON`, tagline `SWIM ● BIKE ● RUN ● CONNECT`. The WordPress site had no logo image:
  its header shows the title and tagline as text, and so does this one, from Settings > Main. `logo.svg` and
  `logo-white.svg` in the theme are the starter's placeholders; nothing uses them. Settings > Logo holds the club
  logo Yoast used in the schema (`2018/08/image001.png`, set by the media import); the header does not draw it.
- The favicon set in `public/` (`favicon.ico`, `favicon-32.png`, `icon-192.png`, `icon-512.png`,
  `apple-touch-icon.png`) is made from the WordPress site icon, `uploads/2019/11/cropped-LT-favicon-1.jpg`.
- `public/site.webmanifest` still carries the starter's `theme_color`. Set it with the design tokens.

## The look: the old theme, kept

The site looks like the WordPress site because it uses that site's stylesheet. The theme was i-max 1.6.2
(TemplatesNext, GPL v2 or later). Its CSS is in `themes/app-theme/css/src/imax/`, copied from the 2026-11-30
backup with only image and font paths changed, and the templates print the markup and class names the theme
printed. Rules for working on it:

- Never restyle inside `css/src/imax/`. A change goes in `css/src/_lynx.scss`, with the reason beside it.
- The theme colour is `$primary` (`#dd3333`) in `css/src/imax/_custom.scss`. That file is what the theme printed
  inline from its Customizer settings.
- The theme's jQuery, owl carousel, sidr and masonry scripts were not brought over. `js/src/imax-*.js` does the
  same jobs with no library: slider, slide-in menu on small screens, sticky header, dropdowns, footer grid,
  back-to-top.
- The starter's own SCSS partials and the `TopLevelPage`, `PersonPage` and `PracticeAreaPage` templates are
  ICONA's law-firm look. They are not built into `site.css`, and those page types are hidden in the CMS.
- **Fonts** are served from the site, not from Google: Open Sans (300, 400, 700 and their italics) and Roboto
  (300, 400, 700), the set the old site loaded. The woff2 files are in `themes/app-theme/fonts/` and their
  `@font-face` rules in `css/src/_fonts.scss`. See "Fonts" below before changing either.
- **The 404 page** is the theme's (`templates/SilverStripe/ErrorPage/Layout/ErrorPage.ss`): the red bar, empty as
  WordPress printed it, the theme's large "404" icon over "Not found", then its two lines, verbatim less "Maybe try a
  search?" (the site has no search). The text is the template's: what the CMS's "Page not found" page holds is not
  printed, as WordPress printed none, and neither is the framework's "Error detail" line. The 500 page keeps the
  default page layout.
- **The CMS editor** (`css/src/editor.scss`, built to `css/dist/editor.css`) shows page text as the site does: the
  theme's font, sizes, colours, lists, quotes and image alignment. The Styles menu offers TinyMCE's own formats
  only: `app/_config.php` switches off the importcss plugin, which listed every class in the stylesheet as a style.
  The editor's align buttons and image dialog add SilverStripe's classes (`text-center`, an image's `left`, `right`,
  `center`, `leftAlone`), which the theme never styled; `_lynx.scss` gives them the theme's own alignment rules, so
  what an editor aligns looks the same on the page.

What differs from the WordPress page, on purpose:

- One `<h1>` per page. The theme printed the site title as an `<h1>` on every page and every post title in a
  list as another. The site title is now an `<h1>` only on the home page, and list titles are `<h2>`.
- The footer has Recent Posts, Archives and Categories. The old footer also had a Search box, "Recent Comments"
  (always empty: comments were closed) and "Meta" (WordPress's own log-in links). None came over.
- **No search** (Dave, 2026-12-02: nobody used it, and removing it is the safest bet). No search box in the
  header or the footer; the body class is the theme's own `nx-no-search`, which sets the menu flush right as the
  old theme did without the box. `/search/` and anything under it answer 301 to the home page, the term dropped
  (`WordPressRedirectController`, kind `search`). WordPress's `/?s=term` is simply the home page: nothing reads
  `s`. The empty blog list prints the old theme's text without its search sentence.
- The footer credit "Powered by WordPress, Theme i-max by TemplatesNext" is gone. The copyright line stays.
- No right-hand sidebar anywhere. The old theme's sidebar area was empty; the lists people remember sat in
  the footer of every page, which is where they are here.

## Pages an editor works with

- **Home page.** The slider is the Slider tab: each slide has a photo, an optional heading and line of text,
  and a button. Drag to reorder. A slide without a photo is not shown. Text sits over the bottom left of the
  photo and must never cover a face: check a new photo on a phone and on a wide screen.
- **Any page.** The red title bar shows the page title, or "Hero Title" (Hero tab) when one is filled. The Blog
  page uses that for "Welcome to the LYNX Triathlon Blog". Settings > "Full-width layout" is the old "TX Full
  Width" template. Hero Title is the only field on the Hero tab: the starter's other hero fields print only on its
  law-firm page types, and their columns stay, empty.
- **Menu.** The header lists top-level pages in page-tree order, each with its child pages. A new page is in
  the menu unless "Show in Main Menu" is unticked (Settings tab).
- **Settings** (left menu) has no ContactBanner tab: the starter's contact banner prints only on its law-firm
  page types, which this site does not use. The `BookingBanner*` columns stay in the database, empty.
- **No blocks** (Dave, 2026-12-02). Pages have no Blocks area (`app/_config/elements.yml`; no Lynx page used one),
  and Block Styles is out of the left menu (it still answers at `/admin/blockstyles/`). "Add new page" offers Page,
  Home Page, Race List Page, Blog, Blog Post and Contact Page: Error Page, Redirector Page, Virtual Page and User
  Defined Form are hidden with the law-firm types (`hide_pagetypes`). A page of a hidden type, such as the 404 and
  500 pages, keeps its own type first in its Settings > Page type list (`Page::getSettingsFields()`), so saving
  its Settings never changes it. Nothing in the database changed: the empty `ElementalArea` rows and columns stay.
- **Race Listings** is a `RaceListPage`. The Races tab holds one record per race: name, first day, last day,
  type, distances, location, organizer and web address. The page sorts races under year and month headings
  and drops a race the day after its last day. Past races stay in the tab, marked "Hidden (past)". "Date as
  shown" overrides the printed date, for wording such as "Every Saturday". A race is live when saved: there
  is no publish step for races. "Text after the list" (Main tab) is the line printed under the last race.
- **Contact Us** is a `ContactPage` (userforms). Fields are on the Form Fields tab, the address mail goes to on
  the Recipients tab, the button text and thank-you message on the Configuration tab.

## Contact form

`app/seed/contact-form.yml` holds the WordPress form as it was (Contact Form 7, read from the 2026-11-30
backup): Your Name (required), Your Email (required), Subject and Your Message, the button "Send", the message
"Thank you for your message. It has been sent.", and mail to coaches@lynxtriathlon.ca with the subject
`LYNX Triathlon "<their subject>"` and replies going to the visitor. Only the name and email are required, as
before. After the Contact Us page exists:

```bash
ddev exec vendor/bin/sake tasks:seed-contact-form --publish
```

It adds fields only to a form with none, a recipient only when there is none, and the two page settings only
while they hold userforms' defaults, so a re-run never undoes an editor's change. Without `--publish` it writes
drafts.

- The form shows nothing until reCAPTCHA keys are in `.env` (see "At launch"): the spam check refuses to render
  without them, and the page errors.
- Mail is sent from `website@mg.lynxtriathlon.ca`, which needs that Mailgun sending domain and its DNS records
  at Cloudflare before the first real message.
- `App\Extensions\PlainTextEmailSubjectExtension` keeps the subject line plain text: userforms HTML-escapes
  merge fields, so without it "Mary's" arrived as "Mary&#039;s".
- Locally every message lands in Mailpit (`ddev mailpit`). PHPUnit `ContactFormTest` submits the form (without
  the reCAPTCHA field) and checks the email.
- **The spam check's log:** every submission writes one line, `spam-protection: captcha check ... ok=true|false
  ... google={"success":...,"score":...}`, to `spam-protection.log` in the project root (outside `public/`, so no
  visitor can fetch it; ignored by git). Read it there: `ddev exec tail spam-protection.log` locally, `prod-app/` on
  the server. It went to PHP's `error_log()` until 2 Dec 2026, which the server's Apache log showed as
  `proxy_fcgi:error` lines. If the file cannot be written, the line still goes to `error_log()`
  (`SpamProtectionFieldValidator.log_file`; `SpamProtectionLogTest`).
- While the form is open, userforms' script asks for `UserDefinedFormController/ping` every 3 minutes to keep
  the visitor's session alive. The site prints no `<base>` tag, so that is `/contact-us/UserDefinedFormController/ping`;
  a `url_handlers` line in `app/_config/extensions.yml` sends it to the form's `ping` action, which answers `1`
  (one 301 to the trailing slash first, as everywhere on the site).

## Fonts

The font files come from two npm packages, `@fontsource/open-sans` and `@fontsource/roboto` (both 5.3.0, SIL
OFL 1.1, approved by ICONA on 2026-11-30). They are build-time only: nothing loads from `node_modules` on the
site. The files the site serves are copies committed in `themes/app-theme/fonts/open-sans/` and
`themes/app-theme/fonts/roboto/`, Latin and Latin Extended subsets, each with its licence. `npm run build` does
not copy them. After a package update, copy the same eighteen files again and commit them:

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec --dir /var/www/html/themes/app-theme 'for s in latin latin-ext; do for w in 300 400 700; do cp node_modules/@fontsource/open-sans/files/open-sans-$s-$w-normal.woff2 node_modules/@fontsource/open-sans/files/open-sans-$s-$w-italic.woff2 fonts/open-sans/ && cp node_modules/@fontsource/roboto/files/roboto-$s-$w-normal.woff2 fonts/roboto/; done; done && ls fonts/open-sans fonts/roboto | grep -c woff2'
```

Good looks like: it prints `18`. Do not add weights: the old stylesheet asks for 500 and 600 in places, and the
browser has to resolve those to 400 and 700 as it did on the WordPress site.

## The clock is UTC

`app/_config.php` sets PHP's timezone to UTC, so no server setting changes it. Do not set it to
America/Edmonton anywhere. Alberta stopped changing its clocks; the operating system's time-zone data knows
that and the ICU library PHP formats dates with (76.1 in DDEV) does not, so under America/Edmonton they
disagree by an hour in winter. SilverStripe reads a date with one and writes it with the other: a race on
December 1 was saved as November 30. Under UTC the two agree. Visitors still see the club's time: post
addresses and post dates convert to America/Edmonton (`CustomBlogPost::getURLDateParts()`,
`LocalPublishDate()`), and so does "today" for the race list (`RaceListPage::today()`). In templates print a
post's date from `$LocalPublishDate`, never `$PublishDate`.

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

## Blog addresses

Posts answer at their WordPress address, `/YYYY/MM/DD/slug/`, served directly with no redirect, and `$Link`
prints that address everywhere (blog index, sitemap, RSS, canonical tag). The date is the publish date in
America/Edmonton, the WordPress site's timezone. How it works:

- `CustomBlogPost::RelativeLink()` builds the dated address.
- `App\Control\DatedPostModelAsController` replaces the CMS's catch-all page router (`app/_config/routes.yml`).
  It acts only on a first segment that is a four-digit year with no top-level page of that name, so `/admin`,
  `/sitemap.xml` and real pages are untouched. A wrong date or slug answers 404.
- `/blog/slug/`, the blog module's own form, answers a 301 to the dated address.
- A WordPress slug a URL segment cannot hold (one post has a percent-encoded emoji) is kept in `LegacySlug`;
  the importer sets it with `CustomBlogPost::applyWordPressSlug()` and writes `PublishDate` from
  `post_date_gmt` converted to the PHP default timezone.

Until the WordPress import exists, a dev-only seed creates the 162 published posts as placeholders (keyed
`dev-seed-`, from `app/tests/fixtures/wp-published-posts-2026-11-30.csv`), and `--remove` takes them out again:

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec vendor/bin/sake tasks:seed-dev-blog-posts
```

A second dev-only seed builds the WordPress page tree with placeholder bodies, the four home slides and six
sample races, so the templates can be looked at. It reads the slide photos from
`silverstripe-cache/dev-seed/slides/` (`slide1` to `slide4`, `.jpg` or `.png`; git ignores the folder), so copy
them there from the backup first. `--remove` takes it all out again:

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec vendor/bin/sake tasks:seed-dev-pages
```

Two checks, both re-runnable. The walk requests every post address in the URL inventory over HTTP; the
PHPUnit suite does the same in a throwaway database, plus the edge cases (timezones, 404s, other routes):

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
bash scripts/check-blog-urls.sh
```

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec -- env SS_DATABASE_USERNAME=root SS_DATABASE_PASSWORD=root vendor/bin/phpunit
```

**The feeds** (`/blog/rss/`, `rss/` after a category or tag, and WordPress's `/feed/`, which redirects to
`/blog/rss/`) list the newest 10 posts, each in full, as WordPress's did (`posts_per_rss` 10, `rss_use_excerpt` 0).
The number is `CustomBlogController.rss_posts_limit`. Keep it small: the first request after a flush or deploy
reads the size of every image in the feed's posts, and ImageMagick keeps what each image used until the request
ends. All 162 posts (373 images) ran it out of its resources on Bertha; the newest 10 (52 images on 2 Dec 2026)
use about half of Ubuntu's default 1 GiB disk allowance. `BlogRssFeedTest` covers the limit.

Theme build (after any change in `css/src` or `js/src`; commit `css/dist` and `js/dist`):

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec --dir /var/www/html/themes/app-theme npm ci
ddev exec --dir /var/www/html/themes/app-theme npm run build
```

## The WordPress import

`tasks:import-wordpress` (checklist step 5) builds the content from the WordPress database in the 2026-11-30
WP Engine backup (`wp-content/mysql.sql` in the zip in the folder above this repo): 21 pages (14 published,
7 drafts), 178 posts (162 published, 16 drafts), 39 categories, 34 tags, 67 races and the 4 home slides.

- **Pages** keep their address, parent, page order and template (the home page is full width); every one is
  ticked "Show in Main Menu", because the old menu was the page list. The blog page gets the old banner,
  "Welcome to the LYNX Triathlon Blog".
- **Posts** keep their address (slug and date), publish time, author name (the blog's "Author names" field:
  no CMS accounts are made), categories and tags.
- **Yoast**: custom SEO titles and meta descriptions go into the SEO tab, rendered as the live pages printed
  them (the home page's title is its own Yoast title). A page with none uses the site's default title.
- **Drafts** are imported unpublished and nothing publishes them. A draft post has no publish date: the blog
  stamps one on the day someone publishes it, as WordPress did.
- **Content** is stored as WordPress displayed it, not as it stored it: paragraphs, curly quotes and dashes,
  smileys as emoji, `[caption]` as WordPress's `wp-caption` markup (which the i-max stylesheet styles),
  `[video]` as a `<video>` player, and the Vimeo/YouTube players WordPress had cached (an address WordPress
  could not embed stays a plain link, as it showed). `App\Import\WordPressFormatting` is a port of
  WordPress 7.1.5's own wpautop, wptexturize, shortcode_unautop, convert_smilies and capital_P_dangit (GPL v2
  or later); it was checked byte for byte against the real functions on all 199 pages and posts.
- **Links** to the site's own pages and posts become page links (`[sitetree_link]`), so they follow a renamed
  page; old WordPress slugs resolve to the post they now belong to. Upload files become root-relative
  `/wp-content/uploads/...` paths: the media import (step 6) maps them to assets. Addresses no page answers
  (old `/events/...` pages) stay as paths; the task lists them.
- **Race Listings**: `App\Import\RaceListingParser` reads the hand-typed list into Race records; the photo and
  sentence above it are the page content, the closing sentence is "Text after the list".
- **Contact Us**: the form shortcode becomes `$UserDefinedForm`, so the form sits after the rule as before.
- Left out on purpose: the Swim Smooth `<script>` on Coach Mary's page (a script in page content is stripped
  by the editor anyway), slide photos and featured images (the media import, below).

Category and tag archive addresses: the blog module rebuilds a category's URL segment from its name every time
a post using it is saved, so segments follow names, not WordPress slugs. Only "Strength & Functional Movement"
differs (`strength-and-functional-movement`, WordPress `strength-functional-movement`). The old `/category/`
and `/tag/` addresses are redirected by name (section "Old WordPress addresses").

The editor keeps what this content uses: `app/_config.php` adds `u`, `iframe`, `video` and `source` to
TinyMCE's allowed elements, so saving an old post does not strip its underlines or players.

Run it locally (the dump goes into the web container's `/tmp`, never into the repo or the Lynx folder; a
container restart, including `ddev snapshot restore`, empties it):

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev snapshot --name pre-wp-import
unzip -p "../site-archive-lynxtriathlon-live-1796060062-DDhftOTVZEF4LdSjCeMc0JY9KsprtqvPXPT8.zip" wp-content/mysql.sql | ddev exec bash -c 'mkdir -p /tmp/wp-import && cat > /tmp/wp-import/mysql.sql'
ddev exec vendor/bin/sake tasks:seed-dev-pages --remove
ddev exec vendor/bin/sake tasks:seed-dev-blog-posts --remove
ddev exec vendor/bin/sake tasks:import-wordpress --dump=/tmp/wp-import/mysql.sql --publish
ddev exec vendor/bin/sake tasks:seed-contact-form --publish
bash scripts/check-blog-urls.sh
```

- It refuses to start while the dev placeholders exist, and when a page it would create already answers at the
  same address.
- A re-run skips every record it made before (keys `wp-page-<id>`, `wp-post-<id>`, `wp-slide-<n>`,
  `wp-race-...`), so it never overwrites an editor's change. `--update` re-imports them from the dump,
  overwriting: for development only, before anyone edits. To start over, restore the snapshot instead.
- Without `--publish` everything is written as drafts.
- The dump holds the WordPress user table and plugin settings: the task keeps only display names and six named
  options in memory, and prints only titles and addresses.

Checks: PHPUnit `WordPressImportTest`, `RaceListingParserTest`, `WordPressFormattingTest`, then
`bash scripts/check-blog-urls.sh`.

### The media import

`tasks:import-wordpress-media` (checklist step 6) runs after `tasks:import-wordpress`. It reads the same dump and
the backup's `wp-content/uploads` folder. On the 2026-11-30 backup: 657 files (730 MB), 448 upload references
rewritten in 160 pages and posts, the 4 slide photos and 15 featured images.

- **Files**: one per WordPress attachment, in Files > `Uploads/<year>/<month>/`, taken from the file WordPress served
  as the attachment's full size, never its `-WxH` copies. For a large photo that is WordPress's `-scaled` copy
  (`2026/08/2.png`, 36 MB, comes in as `2-scaled.png`, 4 MB); for an iPhone HEIC photo, WordPress's JPEG copy; for
  an old HEIC upload with no copy, the JPEG uploaded beside it; for the one AVIF, its JPEG thumbnail. 643 of the 652
  keep WordPress's path under `Uploads/`; 9 were renamed (SilverStripe drops the narrow no-break space in three
  screenshot names and the double underscore in five iPhone names). `2026/08/volunteer.zip` (45 MB, linked from
  nowhere) is over the 20 MB limit and is not imported. `App\Import\WordPressMedia` holds these rules.
- **Content**: an image becomes an `[image]` shortcode at the width the page showed it, with the height taken from
  the picture's own shape (the theme sets `height: auto`). Its classes (`alignleft`, `wp-image-N` and so on), alt
  and title stay; `srcset`, `sizes` and `aria-describedby` go, because the shortcode allows none of them, and
  SilverStripe adds `loading="lazy"` itself. Links to files, the full-size links around images and video sources
  become `[file_link]`. A photo edited in WordPress after a post used it keeps the unedited original the post
  showed (three posts); a square crop no resize can reproduce keeps WordPress's crop (one 2019 post). A reference
  to a file the backup does not hold stays as it was, and the task lists it: 6 references to 3 files, all broken on
  the live site too. `lynxtriathlon.com` addresses are left alone.
- **Slides, featured images and the logo**: each slide gets its photo from the theme settings, each post its
  WordPress featured image, and Settings > Logo the organization logo from Yoast's settings (`company_logo`). With
  `--publish` the logo file is published too: WordPress printed it in every page's schema.
- **Alt text of featured images** is the image's Title (Files), or empty when the Title is only the file name, such
  as `IMG_0035` from `IMG_0035.jpg` (Dave, 2026-12-02; `$FeaturedImage.AltFromTitle`, `ImageAltTextExtension`). An
  empty alt is what WordPress printed for all 15: their WordPress alt text was empty. On 2 Dec 2026, 14 of the 15
  print `alt=""`; "From Lakes to Oceans" prints `alt="Screenshot"`, its image's Title. Slides have no alt: they are
  CSS backgrounds. Images inside page text keep the alt the insert-media dialog gives them.
- **Publishing**: with `--publish`, a page, post or slide this run changed is published again only if it had no
  unpublished changes before, and publishing it publishes the files it uses: a page owns the files in its text, a
  post its featured image, a slide its photo. A draft stays a draft, and a file that only drafts use, or that
  nothing uses, stays unpublished, so its address answers 404 (Dave, 2026-11-30: files not on the live site stay
  unpublished). On the 2026-11-30 backup that is 392 files published and 265 not: 38 that only drafts use (28 of
  them the workout PDFs on the draft Workouts page) and 227 in the WordPress library that no page or post links.
  Publishing a draft later publishes its files with it; a file nothing uses can be published from Files.

Run it locally after the content import. macOS `tar` reads the zip and streams only the uploads (1.8 GB, about ten
seconds) into the web container's `/tmp`, never into the repo or the Lynx folder. The `-WxH` copies come too: the
crop and the AVIF stand-in use two of them.

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev snapshot --name pre-wp-media
(cd .. && tar -cf - --include 'wp-content/uploads/20*' @site-archive-lynxtriathlon-live-1796060062-DDhftOTVZEF4LdSjCeMc0JY9KsprtqvPXPT8.zip) | ddev exec bash -c 'mkdir -p /tmp/wp-import && tar -xf - -C /tmp/wp-import'
ddev exec vendor/bin/sake db:build --flush
ddev exec vendor/bin/sake tasks:import-wordpress-media --dump=/tmp/wp-import/mysql.sql --uploads=/tmp/wp-import/wp-content/uploads --publish
```

- It refuses to start before the content import has made its pages.
- A re-run skips every file it made before (keys `wp-attachment-<id>`, `wp-upload-<hash>`) and every slide or post
  that already has a photo, and keeps a logo Settings already has; content holds no old reference once rewritten.
  `--update` replaces files whose contents differ and sets the slide photos, featured images and logo again: for
  development only. After
  `tasks:import-wordpress --update` (which writes the old references back), run this task again.
- Restoring the snapshot does not remove the files this task wrote to `public/assets`. Before re-running on a
  restored database, delete `public/assets/Uploads` and `public/assets/.protected/Uploads`, or every file comes in
  again renamed `-v2`.
- The dump holds the WordPress user table and plugin settings: the task reads only attachment rows, five
  attachment meta keys, the theme settings and Yoast's title settings (for the logo), and prints only file paths
  and titles.

Checks: PHPUnit `WordPressMediaTest`, `ImportWordPressMediaTest`.

## Old WordPress addresses

Checklist step 7: every address the WordPress site answered keeps working. Each answers a 301 (permanent), in one
hop, to the page that now holds it:

| Old address | Now | Where |
|---|---|---|
| `/wp-content/uploads/<path>` | the file under `/assets/Uploads/`, if it is published; else 404 | `WordPressUploadsController` |
| `/category/<slug>/`, `/tag/<slug>/` (and `/page/N/`, `/feed/` after them) | `/blog/category/<segment>/`, `/blog/tag/<segment>/` (`?start=`, `rss/`) | `WordPressRedirectController` |
| `/feed/` | `/blog/rss/` | `WordPressRedirectController` |
| `/2019/`, `/2019/08/`, `/2019/08/12/` (and `/page/N/`) | `/blog/archive/2019/08/...` if that period has a post; else 404 | `DatedPostModelAsController` |
| `/blog/page/N/` | `/blog/?start=...`; past the last page, 404 | `CustomBlogController` |
| `/home/` | `/` | the framework itself |
| `/events/camps/`, `/events/join-us/`, `/events/races/`, `/community/`, `/consultations/` | Training Camp, Race Listings, Race Listings, Partners, Swim Services (Dave, 2026-11-30) | CMS > Redirects, from `app/seed/redirects.yml` |

- **File addresses.** The media import records, for every file in the backup's uploads folder (5,531 on the
  2026-11-30 backup), the imported file it now stands for: the `WordPressUpload` table, filled from
  `WordPressMedia::resolve()`, so WordPress's `-WxH` copies, `-scaled` originals, edited images, HEIC photos and the
  renamed files all find their file. The address redirects only while that file is published and viewable, and
  answers 404 otherwise, exactly like the file's own address (Dave, 2026-11-30: files not on the live site stay
  unpublished). On the 2026-11-30 backup: 3,459 addresses redirect, 2,071 answer 404 (their file is unpublished),
  and `2026/08/volunteer.zip` (not imported) answers 404. Without the table, a file at WordPress's own path
  (643 of the 652 library files) still answers. Not CMS > Redirects: 5,500 records editors would wade through,
  and its redirect to an unpublished file falls back to the home page instead of a 404. Not a server rewrite:
  only the CMS knows whether a file is published.
- **Categories and tags are matched by name.** The blog rebuilds a term's URL segment from its name on every post
  save, so the old WordPress slug is made from the name again (`App\Import\WordPressSlug`, a port of WordPress's
  `sanitize_title()`, checked against all 63 terms in the inventory). Renaming a term in the CMS ends its old
  WordPress address (it answers 404); a term made later answers at `/category/<its segment>/` too.
- **Date archives count on the club's clock.** `CustomBlog::getArchivedBlogPosts()` counts a post's date in
  America/Edmonton, like its address, the footer's Archives list and the WordPress site; the blog module counted
  the stored UTC date, so evening posts were listed under the next day (and on a month's last day, the next month).
- **Old page addresses** are CMS > Redirects records pointing at pages, so they follow a renamed page and an
  editor can change them; like every redirect there, they act only when no page answers. The seed never changes a
  redirect that exists.
- These first segments are reserved, because WordPress used them: a page with the URL segment `category`, `tag`,
  `feed`, `search` or `wp-content` would never be reached (`app/_config/routes.yml`).

Run it locally after the media import (which fills the file address table: running it again on an imported site
changes nothing else), then seed the page redirects:

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec vendor/bin/sake tasks:import-wordpress-media --dump=/tmp/wp-import/mysql.sql --uploads=/tmp/wp-import/wp-content/uploads --publish
ddev exec vendor/bin/sake tasks:seed-redirects
```

The walk requests every inventory address, the other redirects above and every monthly archive (whose posts must be
exactly the inventory's for that month). Given a list of upload paths, it also requests every old file address
(about four minutes):

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
bash scripts/check-wp-urls.sh
```

```bash
cd "/Users/dave/Documents/Projects/ICONA/Clients/WPE/Lynx/site.nosync"
ddev exec 'cd /tmp/wp-import/wp-content/uploads && find 20* -type f | sort' > silverstripe-cache/wp-upload-paths.txt
bash scripts/check-wp-urls.sh "" "" silverstripe-cache/wp-upload-paths.txt
```

Checks: PHPUnit `WordPressRedirectsTest` (and the file address table in `ImportWordPressMediaTest`), then the walk.

**On a server:** the web server must hand a request for a missing file to PHP, or old file addresses answer the web
server's own 404. Plesk's default (nginx in front of Apache, "Smart static files processing") does; "Serve static
files directly by nginx" would not. Probe one old address of a published file on staging: it must answer 301.

## Analytics, robots.txt and schema

- **Google Tag Manager `GTM-NMRHCD3`**, the container WordPress loaded through GTM4WP, is in `Page.ss`: Google's
  snippet first in `<head>`, its `<noscript>` right after `<body>`. Every page and the static error pages carry it,
  staging and local included (GA4 can filter those out by hostname). WordPress's Header and Footer plugin also
  loaded gtag.js for `UA-143247872-1`; Universal Analytics stopped collecting in 2023, so that is not carried over.
- **`public/robots.txt`** names `https://lynxtriathlon.ca/sitemap.xml`: the apex, WordPress's `siteurl`.
- **Schema**: one JSON-LD graph per page from `syntro/silverstripe-seo`, adjusted by `App\Extensions\SEOMetaExtension`.
  The business node is a `SportsClub` named `Lynx Triathlon` (Yoast's organization name; the WebSite node keeps the
  site title, `LYNX TRIATHLON`), area served Calgary and Alberta, with the logo from Settings > Logo and, as
  `sameAs`, the Instagram and YouTube profiles from Settings plus the Facebook page Yoast listed. The name and the
  Facebook page are in `app/_config/seo.yml` (`business_name`, `same_as`), not Settings, because a profile in
  Settings > Social also draws a header icon and the old header showed Instagram and YouTube only. Pages add a
  `WebPage` (`ContactPage` for the contact page, `CollectionPage` for the blog), a breadcrumb, and on posts a
  `BlogPosting`.
- **Share image**: a page with no image of its own (hero, featured image) shares the logo (`og:image`).
- **The SEO module's words in the CMS**: its script asks for `client/lang/en-CA/` (the CMS's `<html lang>`) and
  `en-US/` (its fallback) `translation.json`; the module ships only `en` and `de`. A rewrite in `public/.htaccess`
  serves the `en` file at both addresses, so the browser console shows no 404 for them (`SeoTranslationRewriteTest`
  checks the rule; Apache applies it, on Bertha too, because nginx hands it missing files).

Checks: PHPUnit `SeoTrackingTest`.

## First deploy on a server

The repo is the code; three things exist only on the server, and a deploy that skips them looks fine and
serves a broken site: the `silverstripe-cache` folder, `composer install --no-dev` (which also rebuilds
`public/_resources`), and `db:build --flush` followed by `tasks:my-task`. Run `tasks:my-task` again once
Settings are filled and the built theme is deployed, or the static 404 and 500 pages keep the placeholder
site name. Then open `/admin/?flush=1` in a browser as an admin before probing anything.

The static copies (`public/assets/error-404.html`, `error-500.html`) are rendered on the command line, where the
site's absolute address is `http://`. Templates therefore link home with `$BaseURL` (`/`), never `$BaseHref`, or
those copies link to `http://` (`ErrorPageLinksTest`).

## At launch

- `https://lynxtriathlon.ca/robots.txt` answers with the `Sitemap:` line, and `/sitemap.xml` answers 200 with no
  `x-robots-tag` header, and its child sitemaps with no redirect. Submit the sitemap in Search Console and check
  its "Last read" date.
- The page source carries `GTM-NMRHCD3` twice (script and noscript), and GTM's preview shows the container firing
  on the new site.
- Contact page > Recipients holds coaches@lynxtriathlon.ca, and one real test submission has arrived there
  (staging sends every message to `SS_SEND_ALL_EMAILS_TO` instead, so this test happens on production).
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
