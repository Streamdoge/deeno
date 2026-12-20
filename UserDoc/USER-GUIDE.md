# deeno user guide

A practical guide to the admin panel. For installation, see [README.md](../README.md);
for building themes/plugins, see [THEME.md](THEME.md) and [PLUGINS.md](PLUGINS.md).

## Contents

- [Installation and hosting](#installation-and-hosting)
- [Updating deeno](#updating-deeno)
- [Admin sections — what each one does](#admin-sections--what-each-one-does)
- [Overview (dashboard)](#overview-dashboard)
- [Your first post](#your-first-post)
- [Formatting text](#formatting-text)
- [Revision history](#revision-history)
- [Pages and menu](#pages-and-menu)
- [Media](#media)
- [Categories](#categories)
- [Structure](#structure)
- [Themes](#themes)
- [Documentation / wiki (the deeno-docs theme)](#documentation--wiki-the-deeno-docs-theme)
- [Plugins](#plugins)
- [Backups](#backups)
- [Activity log](#activity-log)
- [Settings](#settings)
- [Users and roles](#users-and-roles)

## Installation and hosting

Download the latest release from [GitHub](https://github.com/Streamdoge/deeno/releases/latest),
upload the extracted files, and open `/install.php` on your domain. The installer checks
the environment and guides you through creating your account.

For a production site, use a security-supported, fully patched PHP version (PHP 8.4 or 8.5 are recommended), with `mbstring`, `session` and `json`. Enable `zip` for backups and theme/plugin installation, `fileinfo` and `dom` for media uploads, and `gd` for image optimization. Configure HTTPS and use the supplied `.htaccess` rules on Apache or the equivalent rules in `nginx.conf.example`. Check that direct HTTP access to `system/`, `users/`, `content/`, `cache/` and `backups/` is denied.

Dynamic HTML responses send `Cache-Control: no-store, private`, `Vary: *` and `X-Accel-Expires: 0` to keep content and view counts current, including behind NGINX proxies. The internal deeno file cache remains available. If a hosting proxy is explicitly configured to ignore all of these headers, its cache policy needs to respect the application's response headers.

## Updating deeno

Replace the code, keep your data:

- **Overwrite:** `index.php`, `.htaccess`, `admin/`, `system/`, and the bundled themes and plugins — except runtime files listed below. On nginx, update the server rules using `nginx.conf.example`. Preserve custom themes and plugins.
- **Leave alone:** `config.php`, `users/`, `content/` (posts, pages, revision history, working versions and trash), `media/`, `cache/`, `backups/`, `system/secret.key`,
  `system/security-data.php`, `system/security.json`, `system/categories.php`, `system/categories.json`,
  `system/redirects.json`, `system/plugin-data.php`, `system/plugin-data.json`, `system/logs/`,
  `system/sessions/`, `system/inquiries/`

Overwriting any of those loses real data: `plugin-data.php` holds every plugin's
settings, `categories.php` your category names, `redirects.json` the 301s created
when an address changed.

Then open the admin panel once. deeno compares the data version stored in
`config.php` with the code version and applies any pending migrations itself —
you'll see a toast when it does. Nothing else is required; the release notes
will say so explicitly if a release ever needs a manual step.

Before updating, move old ZIP archives from the web-visible `/backups/` directory to a private directory outside all website document roots. Configure `backups_dir` to that private directory. Some shared hosting front-end servers can serve ZIP files even when Apache denies the directory.

Before updating, use **Backups → Create backup**, download the verified full snapshot, and retain an off-site copy. To recover, restore the complete snapshot into an empty test directory, verify its manifest and check the site before switching traffic. See [Backups and restore](#backups).

## Admin sections — what each one does

A quick map: the sidebar on the left holds these sections. Below is what each one
is for and who can see it.

| Section | What it does | Who sees it |
|---|---|---|
| **Overview** | Dashboard: counters (posts, in progress, views over 7 days, last backup), views chart, top pages, security checklist | everyone (author — their own data) |
| **Posts** | Feed articles: create, edit, statuses, filters by status/category, search | everyone (author — their own only) |
| **Categories** | Post sections: title, slug, description, merging | admin, editor |
| **Pages** | Static pages ("About", "Contact") and site menu items | admin, editor |
| **Structure** | The whole site as a tree of sections and articles; drag to reorder or move between sections | admin, editor |
| **Media** | Media library: upload with crop/rotate, grid/list, inserting into posts, covers | everyone |
| **Users** | Accounts and roles | admin |
| **Themes** | Site appearance: activation, install from ZIP | admin |
| **Plugins** | Extensions (on/off toggles), install from ZIP | admin |
| **Backups** | Complete site snapshots as ZIP | admin |
| **Activity** | Log of what happened in the panel: sign-ins, edits, deletions, installs | admin |
| **Settings** | Site, theme, date format, home page, socials, RSS/Sitemap, cache, photo optimization | admin |
| **Profile** *(in the sidebar footer)* | Your name, email, password | everyone |

**Search and navigate (⌘K / Ctrl+K)** — the jump bar at the top: instant navigation
to accessible posts, pages or actions by name. In the editor, Ctrl/Cmd+Shift+K inserts a Markdown link.

## Overview (dashboard)

The landing screen after login. At the top — four counters:

- **Published** — how many articles are live;
- **In progress** — drafts + scheduled (what needs attention);
- **Views · 7 days** — with a trend ↑/↓ against the previous week;
- **Last backup** — how many days ago (turns red if it's been a while).

Below — the **views chart** for the current month, a **top pages** list, and a
**security checklist** (HTTPS, debug off, `install.php` removed, cache on). An author
sees metrics for their own posts only.

The chart has two lines: indigo — **views** (all page opens), teal — **unique
visitors** per day. Hover the cursor and the tooltip shows both numbers for that day.

Daily unique counts use a truncated keyed hash of the visitor's IP address and user
agent. The key changes by calendar day and the counter stores up to 5,000 identifiers
per day. The statistics counter itself stores no raw IP address and sets no cookie.
The top-pages list includes the first 500 distinct paths per day, while total views
still count subsequent eligible views. A visitor returning on five days contributes
one daily unique on each of those days. Visits from an open admin session, search
results and crawler requests are excluded from the counter.

The second line appears once data accumulates: statistics collected before the update
have no uniques yet.

## Your first post

**Posts → New post.** The form is plain fields, no visual builder: a title, the text
in Markdown, and the options on the right. The formatting toolbar at the top offers a
heading style (H1–H4/paragraph), bold/italic/strikethrough, highlight and text color,
clear formatting, inline code and a code block, a link, an image from the media
library, video (YouTube/Vimeo), alignment, lists, a quote, a table and a divider.
Keyboard shortcuts: Ctrl+B/I/K. Syntax details are in the
[Formatting text](#formatting-text) section.

Below the editor — a word and character counter. The **"Preview"** button opens the
post as it would look on the site (in the current theme) without saving it.

**Statuses:** draft, published, sticky (always at the top of the list), scheduled
(published automatically on the given date — a calendar with a date and time picker
appears), "unlisted" (available by direct link but not in archives/RSS/search — handy
for landing pages) and **archived** (see below). The save button changes its label to
match the status: "Save", "Publish" or "Schedule".

**Archiving.** An outdated post doesn't have to be deleted. The archive button in the
"Actions" column (or the "Archived" status in the editor) takes it off the site
completely: it disappears from feeds, categories, tags, search, RSS and the sitemap,
and its address starts returning 404 — but the file, its media and its
[revision history](#revision-history) stay where they are. Use the "Archived" filter
above the list to find such posts. The same button brings a post back, always **as a
draft** — so that a post you archived long ago doesn't quietly reappear on the site;
publish it yourself once you've re-read it. Archiving applies to posts; pages only
have draft and published.

In the posts and pages list, **clicking the title** goes where the material actually
is: a published one (including "unlisted") opens on the site in a new tab, while a
draft and a scheduled one open straight in the editor, because they aren't public yet
and the address would return 404. The pencil button in the "Actions" column always
opens the editor.

**Excerpt break:** the `···` button (or by hand) inserts `<!--more-->` — everything
before this mark becomes the excerpt on the list page if the "Excerpt" field is empty.

**Category** — a dropdown of already-created categories (see the "Categories" section
below); you can't type a value outside the list. **Tags** — comma-separated, created
on the fly; there's no separate tag management.

**See also** — links to other posts for the theme's "Read also" block: comma-separated
slugs, or the chain-icon button opens a list of published posts with a search box.
The order you set is the order the theme shows. Leave it empty and the theme falls back
to posts with matching tags, as before; a partial list is topped up the same way. A slug
that stops resolving (the post was deleted or unpublished) is quietly skipped.

**Cover** — a file path, or the image-icon button opens the media library. When you
upload a new image (as a cover or into the text) you can **crop and rotate** it — a
free aspect ratio or 1:1 / 4:3 / 16:9. Below is an optional **"Icon"** (image or
emoji): it shows next to the item in the documentation theme's tree.

**The "SEO" tab** — your own title/description for the page, canonical, noindex,
separate Open Graph title/image/description for social networks. Leave them blank and
everything is filled in automatically (the post title, the start of the text, the cover).

**The "Custom fields" tab** — arbitrary key-value pairs, available in the theme via
`$post->custom('key')` (for themes with their own non-standard blocks).

**"Advanced"** (on the main tab) — a custom theme template file (`template`, if the
theme supports several post layouts) and a position for manual sorting (if the
settings use "by position" ordering rather than by date).

> A template name is a **file name without `.php`** and without a path: `post-wide`,
> but not `themes/my/post-wide` and not `../something`. Latin letters, digits, hyphen
> and underscore are allowed. If no such template exists in the theme, the material is
> rendered with the normal template — the site won't break.

**Draft changes** is available for an already public material. Choose it and save to keep a separate working version on the server while visitors continue to see the current publication. Open the editor again to continue editing. Choose Published (or another normal status) and save to apply the working version. Preview still shows the text in the editor. If the published version changed meanwhile, review it and confirm before saving over it.

Under **Link access** at the bottom of Options, choose **Open access** to create a review link. Save the material first, then open access to the saved working version or current material. It works for 72 hours and always points to those saved contents. Choosing Refresh link or Close access disables the previous link. Deleting a material or renaming a static page also invalidates its old link. Uploaded images and the theme remain the current website resources.

Deleted posts and pages go into **Trash** in the sidebar with their history. The table shows how many days and hours are left before deletion. Administrators can permanently delete a trashed item. Restore them as drafts if their original address is free. The dashboard and scheduled cron remove items after 30 days from deletion. Existing backup archives retain their own contents according to their backup retention settings.

A draft is saved in the browser automatically (localStorage) — if the tab closed
before saving, the editor offers to restore the unsaved text next time you open it.

## Revision history

Every time you save an existing post or page, the **previous** version is copied to
`/content/revisions/` first. Nothing is overwritten silently — you can always go back.

**Where to find it.** Open the material and switch to the **"History"** tab in the
right-hand column. Each entry shows when it was saved, by whom, and how large it is.
A new material has no history: the first entry appears after your second save.

**Looking at a version.** Click an entry — you'll see its text and a short list of
what differs from the current state (title, slug, status, category, description, and
whether the body changed).

**Restoring.** The "Restore this revision" button brings the material back to that
version. The state you had *before* the rollback is saved to history too, so a
rollback can itself be rolled back.

A few details worth knowing:

- **How many are kept** — Settings → Site → "Revisions to keep" (10 by default,
  100 maximum). Set it to **0** to switch revision history off; no revision snapshots are written. Older versions beyond the limit are deleted.
- **Identical saves are skipped.** Pressing Save without changing anything does not
  create a duplicate entry.
- **Deleting the material moves its history to Trash** too. After 30 days, backups can still contain the former material and history according to their retention settings.
- **Pages that change their slug** take their history with them: the address changes,
  the versions stay attached.
- **Authors** only ever see the history of their own posts.

Restoring a post that had a different slug or category creates a 301 redirect from
the old address, exactly as editing those fields by hand would.

## Formatting text

Post text is **Markdown**. The toolbar buttons insert markup, but you can also write
it by hand. The basics:

| What you want | How to write it (button or by hand) |
|---|---|
| Headings | `## Heading`, `### Subheading` |
| Bold / italic | `**bold**`, `*italic*` |
| Strikethrough | `~~text~~` |
| Highlight | `==text==` |
| Text color | `{red:text}` (red, orange, yellow, green, blue, purple, gray) |
| Lists | `- item` or `1. item` |
| Quote | `> text` |
| Link | `[text](https://…)` |
| Image | `![caption](/media/…)` |
| Inline code | `` `code` `` (single backticks) |
| Code block | wrap the lines in triple backticks |
| Table | rows like `\| A \| B \|` (the button inserts a template) |
| Divider | `---` on its own line |

**Block alignment** — wrap the text:

```
::: center
Centered text
:::
```

(`left`, `center`, `right`, `justify`).

**Video** — just paste a YouTube or Vimeo link on its own line and it turns into a
player.

> All of this is safe syntax: it works for every role, including author. The ready
> styles (colors, highlight, video) are picked up by the theme automatically.

## Pages and menu

**Pages → New page.** The same editor as posts, but without category/tags/cover —
pages are about the menu and site structure ("About", "Contact"), not a chronological
feed.

The **"Show in site menu"** checkbox and the **"Position"** field control the
navigation item in the theme's header. There's an optional **"Icon"** (image/emoji).
Changing the slug of an already-published page automatically creates a 301 redirect
from the old address.

In the `deeno-docs` documentation theme, menu pages are shown **above the sections** —
handy as an intro to the wiki ("Introduction", "Getting started").

Pages are available to the admin and editor roles only.

## Media

**Media → Upload** — drag files in or pick them manually; images are automatically
optimized on upload: scaled down to the maximum side from the settings, compressed,
EXIF rotation is applied and baked into the pixels, GPS metadata is stripped. The
original is not kept separately — you get the optimized version right away.

When uploading a single image, a **crop-and-rotate** window appears (free or 1:1 / 4:3
/ 16:9). A file larger than the server limit (`upload_max_filesize`) is rejected right
away with a clear message — raise the limit on your host or shrink the image.

The library view switches between **grid and list** (the toggle on the right, the
choice is remembered). From the library an image can be inserted into post text (the
toolbar button) or picked into the **cover, icon, OG image** fields (in the editor),
**logo and favicon** (in Settings), or **category icon** — next to the field there's an
image-icon button that opens the library without switching tabs.

This picker window can do almost everything the "Media" page can: each file shows its
**name, size and date**, has its own **grid/list** toggle, a **copy-URL** button
(appears on hover) and uploading a new file — with the button at the bottom or by
**dragging straight into the window**. You deliberately can't delete files from here:
deletion lives only on the "Media" page, so you don't accidentally remove an image
that posts link to.

## Categories

Choose a parent category when creating or editing a section. Categories can be
nested at several levels. Their URLs follow the hierarchy, for example
`/documentation/installation/php/` for an article named `php` inside the
`installation` section. Moving or renaming a category automatically redirects its
previous address and the previous addresses of its descendant sections and articles.
A category with subcategories must be emptied before it can be deleted. Category
slugs remain unique across the site.

**Categories** — a separate admin section (admin and editor roles). A category is more
than a post label: it has a **Title** (human-readable, shown on the site), a **Slug**
(part of the URL) and a **Description** (text under the heading of the category's
archive page on the site). For the documentation theme a category also has an **Order**
(a number for manually sorting sections) and an **Icon** (image/emoji next to the
section in the tree).

- **New category** — you can create a category in advance, even with no posts (the
  category page on the site shows "No posts yet." rather than a 404).
- **Edit** — changes the title/description; if you change the "Slug" to that of an
  existing category, they **merge** (all posts of both end up under one, and the old
  address gets a 301 redirect).
- **Delete** — the category disappears, posts are **not deleted** but become
  "Uncategorized".

Posts without a section land in the service category **"Uncategorized"** (the site
address is `/posts/…`). You don't need to create it and you can't delete it, so it's
not shown in the category list — but in the "Posts" section such articles are marked
"Uncategorized" and you can filter by them.

A post's category is picked in the editor from a dropdown — you can't create a new
category on the fly from the post field; use the "Categories" section for that.

### Author feeds and date archives

Besides categories and tags, two more kinds of listing exist and need no setup at all —
they are built from what a post already carries:

- `/author/<login>/` — everything one person published. The heading uses the name from
  their profile.
- `/2026/` and `/2026/09/` — a year and a month.

Both paginate like any other feed (`/author/anna/page/2/`, `/2026/09/page/2/`), leave
drafts out, and return 404 instead of an empty page when a login is unknown or a month
has nothing in it. If a category of yours is named like a year (a category with the
slug `2026`), that category keeps the address — the archive doesn't take it over.

The stock themes turn the byline and the date on a post card into links to these pages;
a custom theme can do the same with `$post->authorUrl()` and `$post->archiveUrl()` (see
[THEME.md](THEME.md)).

## Structure

**Structure** (admin and editor) shows every section with its articles as one tree and
lets you drag them: change the order inside a section, or drop an article into another
section. Drafts and scheduled posts are in the tree too — it's a working view, not the
public site — and each title links to its editor.

Every drop saves immediately; the card edges flash green on success and red if the save
failed. What exactly gets saved depends on the sorting mode in **Settings → Site**:

- **manual** order — positions are stored, so the order you set is the order the site shows;
- any automatic order (alphabet, dates) — the position would be recomputed anyway, so
  reordering inside a section is not offered; **moving an article to another section
  still works**, and it leaves a 301 redirect from the old address.

The documentation theme also allows dragging on the site itself; this section does the
same regardless of which theme is active.

## Themes

**Themes** — a list of installed themes with previews, one-click activation.
**Install theme** accepts a ZIP archive (it must contain `theme.json` at the root) —
that's how you install a theme someone sent you, without server file access. You can't
delete the active theme or the default theme.

Six themes are bundled:

- **`default`** — the base theme;
- **`journal`** — a magazine style;
- **`deeno-news`** — a light blog theme in deeno's brand style (card grid, sidebar
  menu, dark mode, EN/RU language switch, search);
- **`deeno-docs`** — a **documentation/wiki** theme (see "Documentation / wiki" below);
- **`deeno-author`** — a personal blog with an author profile and chronological timeline;
- **`deeno-mag`** — an editorial magazine with a lead story and category sections.

Plus the **`example`** theme — an empty skeleton with all the markup and classes but no
styling: a handy starting point for your own theme.

To build your own theme, see the step-by-step guide
[THEME-TUTORIAL.md](THEME-TUTORIAL.md) (including a prompt for Claude); the full API
reference is [THEME.md](THEME.md).

## Documentation / wiki (the `deeno-docs` theme)

The **`deeno-docs`** theme turns the site into documentation or a wiki — like the
well-known doc engines: a navigation tree on the left, the article in the center, "On
this page" on the right. You don't need to create separate entities; it all runs on the
familiar model:

- **A section = a category.** Categories become collapsible tree sections.
- **An article = a post** in a category. A section's posts are the items inside it.
- **An intro = static pages.** Menu pages are shown **above the sections** (handy for
  "Introduction", "Getting started"); no pages, no wasted space.

What the theme gives you:

- **A tree on the left** highlighting the current article and collapsing sections.
- **"On this page" on the right** — a heading-based table of contents that highlights
  where you currently are (scroll-spy), with `#` anchors on headings.
- **Breadcrumbs** and **← Back / Next →** navigation between articles.
- Light/dark theme, search, EN/RU language switch — as in `deeno-news`.

**The order of sections and articles** is set in Settings via two lists (see
"Settings"): by alphabet, creation date, modification date, or manually by number. In
"manual" mode a section's number is on the category card, an article's number is in the
post editor.

**Drag-and-drop right on the site.** If you are **logged into the admin**, the tree on
the left becomes draggable: drag an article with the mouse to change its order within a
section or **move it to another section**. Changes are saved immediately (a short tree
highlight — green on success). When moving to another section, the article's old address
automatically starts **redirecting** to the new one (301) — links don't break. Regular
visitors see the tree as-is, without dragging.

The order **within a section** can be changed with the mouse only when Settings use
**"Manual (numbers)"**. With alphabetical or date ordering, deeno computes the order
itself, so there's nothing to arrange by hand — a hint appears if you try. **Moving to
another section always works**, regardless of the ordering.

**Icons.** A post, page and category each have an optional **"Icon"** field (an image
from the media library or an emoji) — shown next to the item in the tree; no icon, no
empty space.

To build your own docs: create category-sections (the "Categories" section), write
article-posts with the right category, optionally add page-intros, and turn on the
`deeno-docs` theme in Settings.

## Plugins

**Plugins** — turn bundled plugins on or off with a toggle, no extra configuration.
Bundled:

- **External links** — open external links in posts in a new tab;
- **Lazy images** — `loading="lazy"` on every image;
- **Reading time** — "≈ N min read" at the top of a post;
- **Table of contents** — if an article has ≥2 headings, adds a clickable list of
  sections at the top;
- **Share buttons** — share links (Telegram/VK/X) at the end of an article.

**+ Plugin** — install your own or a third-party plugin from a ZIP archive (it must
contain `plugin.json`). The trash icon next to a plugin deletes it (files are not
recoverable; if the plugin was enabled, it's turned off automatically).

For writing your own plugins, see [PLUGINS.md](PLUGINS.md).

### Contact form

Enable **Contact form** in Plugins, then add `[contact-form]` on a separate line in
a post or static page. The form uses the active theme's colors and appearance.

New submissions appear in **Clients → Inquiries**. Administrators and editors can
read them and reply by email. Administrators can remove inquiries, and deeno
automatically expires them after 90 days. If you enter an address in the plugin
settings, deeno also attempts to send an email notification when a submission arrives.
The inquiry is saved independently of email delivery. Disabling the plugin hides the
Clients menu and prevents submissions until it is enabled again.


## Backups

**Backups → Create backup** creates a complete ZIP snapshot of the site: posts, pages,
revision history, media, users, configuration, statistics, contact inquiries, themes, plugins and the CMS code.
Each new archive is checked against its file manifest (`deeno-backup-manifest.json`).
Active sessions, persistent login tokens, temporary caches and earlier archives do not
need to be restored. Keep a downloaded copy outside the web server.

Download the archive with the "Download" button — it isn't stored anywhere except your
server (and your computer after downloading).

**Where the archives live.** An archive contains `users/` and `config.php`, so deeno
keeps them **outside the site folder** — in your hosting account's home directory
(`~/deeno-backups-xxxxxxxx/`), where the web server can't reach them. The exact path is
shown above the list on the Backups page. If that isn't possible (no writable directory
above the site), creating a new backup is refused. You can set the location yourself with `"backups_dir": "/absolute/path"` in `config.php`. Choose a directory outside all website document roots.

Move legacy ZIP archives out of the web-visible `/backups/` directory. They can otherwise be downloaded directly on some shared hosting configurations, even with Apache access restrictions. The Backups page warns when legacy ZIP files remain. Existing archives remain visible and downloadable through the admin until moved.

### Backups on a schedule

The **Automatic** card at the top of the page turns on unattended backups: every day,
week or month, plus **how many copies to keep** (older ones are deleted first; `0`
keeps everything, and the limit counts manual archives too).

deeno checks the schedule when someone opens the **dashboard** — no cron needed, but
it also means a site nobody visits gets no backups, and the person who opens the panel
waits while the archive is built. On any host with cron, point it at the bundled script
instead:

```
0 4 * * *  php /home/user/yoursite/system/cron.php
```

(The PHP path differs per host — cPanel-style hosts often need something like
`/opt/cpanel/ea-php83/root/usr/bin/php`.) The script only acts when the schedule says
it's due, so running it daily is fine for a weekly or monthly setting; it prints a line
when an archive is created and stays quiet otherwise. It refuses to run over HTTP.

### Manual restore

There is no restore button in the interface. Use a clean, separate directory to restore a
snapshot, then switch the site only after the following checks pass.

1. Download a full verified archive and keep a separate copy of the current site before replacing it.
2. Extract the entire ZIP into an empty directory. Compare every listed file's SHA-256 with
   `deeno-backup-manifest.json`. An archive without this manifest is an older-format backup
   and requires the original matching CMS code and a separate integrity check.
3. Set the restored site's URL, hosting configuration and archive storage path as necessary.
   Make the normal data/cache directories writable by PHP and ensure the service paths are closed to HTTP.
4. Open the restored public site and sign in again. Check content, media, settings, active
   themes/plugins and statistics. The cache and sessions are recreated as needed.
5. After successful verification, replace the installation or switch the document root.
   Restoring a snapshot replaces data with its state at the backup time. Keep the current copy
   until the recovered site has been accepted.

### After updating deeno itself

Replacing the code files is enough — see [Updating deeno](#updating-deeno).
The first time you open the admin panel afterwards, deeno checks the data version
recorded in `config.php` and applies any pending migrations on its own (a toast
tells you when it did). That's how, for example, the 1.0 → 1.1 update keeps your
RSS feed and social links working after they moved into plugins.

## Activity log

**Activity** (admin only) shows who did what in the panel and when: sign-ins and
failed sign-in attempts, saved and deleted posts and pages, category changes,
uploaded and deleted files, user accounts, themes and plugins, saved settings,
backups. Each line carries the time, the login, the action, what it touched and
the address the request came from.

Three filters sit above the table: by kind of action, by user and a search over
the target (a file name, a login, a theme name). Entries are shown newest first,
50 to a page.

The log lives in `/system/logs/activity.log`, one JSON line per entry. When it
passes 1 MB it rolls over into `activity.log.1` — the panel reads both, so the
history stays whole across a rollover, and only the older half is dropped when it
rolls over again. **Clear the log** wipes both files; the clearing itself is
written as the first line of the new log, so the section can't be quietly
emptied.

The log keeps logins and IP addresses, so only an administrator can open it, and
it is off-limits in demo mode. If you don't want it kept at all, turn off
**Settings → System → "Activity log"** — deeno stops recording, and the section
says so.

## Settings

The **Settings** section is open to every role, but they see different things: the
administrator manages the whole site, editor and author see only the "Control panel"
card. All fields are saved by a single form.

**Control panel** — personal settings that concern only your account and affect nothing
on the site:

- **Appearance** — a light or dark admin panel;
- **Panel language** — English or Russian.

The choice is stored in your profile, so it doesn't reset after logout and works the
same on every device you sign in on. It does not affect the site's own language —
that's the "Language" field on the "Site" card.

**Site:** title, **logo** (a path to an image from the library, png/jpg/svg — shown
before the title in the site header and in the admin sidebar; blank means title only),
tagline (a short phrase next to the title in the theme header), description (the SEO
meta description — not the same as the tagline), your own footer text (optional, added
next to the non-removable "Powered by deeno" line), site address, interface language,
timezone, active theme, **date format** (how post dates are shown), **home page** (the
default post feed or a chosen static page at "/"), posts per page, ordering (by date or
manually by position). For the `deeno-docs` documentation theme there are also **section
order** and **article order within a section** (4 options each: creation date,
modification date, alphabet, manual by number). In "manual" mode a section's number is
set on the category card (the "Order" field), an article's number in the post editor
("Advanced" → "Position"). **Revisions to keep** — how many previous versions of each
post and page are stored (see [Revision history](#revision-history)); 0 turns the
feature off.

**The `deeno-docs` theme** (documentation/wiki): a tree of sections (categories) and
articles (posts) on the left, "On this page" with the active heading highlighted while
scrolling on the right, breadcrumbs and prev/next navigation. Sections = categories,
articles = posts in them.

**Socials:** links to Telegram, VK, X, YouTube, Instagram, Facebook, GitHub, LinkedIn —
shown as icons in the theme footer. Empty fields aren't displayed.

**Maintenance mode:** temporarily show guests a 503 with your text while you edit the
site (people logged into the admin see the site as usual).

**URLs:** optional prefixes for post and category addresses. Leave them empty and
nothing changes — a post lives at `/category/post/` and a section at `/category/`, as
before. Fill them in and the addresses move: with a post prefix of `blog` a post becomes
`/blog/news/hello/`, with a category prefix of `category` a section becomes
`/category/news/`.

Two reasons to use them:

- **A page and a category with the same slug.** Without a prefix they compete for one
  address and the page wins. Move categories under a prefix and both work.
- **Moving from another CMS.** If your old site kept posts under `/blog/…`, set the
  prefix and the addresses match — the links people already have keep working.

Old addresses are not lost: they answer with a **301 redirect** to the new ones, and so
do the redirects deeno records when you rename a post. Sitemap, RSS and the links in
the theme move over on their own. A prefix is a single segment of latin letters, digits
and hyphens; service words (`admin`, `tag`, `search`, `author`, `media`, `page`,
`posts`) and four digits (that's a date archive) are rejected and read as "no prefix".

**RSS and Sitemap:** enable `/rss.xml` and `/sitemap.xml`, the number of posts in the
feed. Every category also has a feed of its own at `/<category>/rss.xml` — the category
page announces it, so a reader subscribing from that page gets just that section.
Categories with no posts and addresses that aren't categories return 404.

**External scripts:** the domains of counters and widgets allowed to run on your site —
one per line.

Why this exists. The browser is told in advance to run only your own code on the site:
if an attacker ever slips a foreign script onto a page, it simply won't run. The flip
side is that an analytics counter also counts as foreign code, and without permission it
silently won't work.

How to connect, for example, Google Analytics:

1. type `www.googletagmanager.com` into this field and save the settings;
2. paste the counter code itself into the theme template (usually before `</body>` in
   `layout.php`) — see [THEME.md](THEME.md).

For Yandex.Metrica the domain is `mc.yandex.ru`. If the counter isn't counting, open
the browser console (F12): a "Refused to load the script" message means the domain
isn't added here.

**System:** cache (content index + full-page cache of ready pages), debug mode
(detailed errors — for development only, not for a live site!), photo-optimization
parameters on upload, **favicon** (the browser-tab icon — applied to both the site and
the admin), a default OG image (when a post has none of its own).

Changing the `/admin/` address to a custom one is not done through this menu — see
[README → FAQ](../README.md#faq).

## Users and roles

**Users** (admin only) — create/edit/delete accounts. You can't delete yourself or the
last administrator. Every user has their own **Profile** link (in the sidebar footer) —
to change their name, email, password.

| Section | admin | editor | author |
|---|---|---|---|
| Own posts | ✓ | ✓ | ✓ |
| Others' posts | ✓ | ✓ | — |
| Pages | ✓ | ✓ | — |
| Media | ✓ | ✓ | ✓ |
| Categories | ✓ | ✓ | — |
| Structure | ✓ | ✓ | — |
| Themes | ✓ | — | — |
| Plugins | ✓ | — | — |
| Users | ✓ | — | — |
| Settings | ✓ | — | — |
| Backups | ✓ | — | — |
| Activity log | ✓ | — | — |

### Staying signed in

The sign-in form has a **"Remember me"** checkbox. Without it a session ends after an
hour of inactivity, and in any case a day after you signed in — deliberately, so a
forgotten open tab isn't a way in. With it, the browser also keeps a separate long-lived
key: when the session runs out, deeno opens a new one from that key instead of asking
for the password again. The key lasts 30 days and only works from the browser it was
issued to.

What cancels it:

- **Sign out** — the button in the sidebar footer forgets that device. This is the
  normal way to end a "remembered" sign-in.
- **Changing the password** — yours or one an administrator sets for you — forgets
  every remembered device at once, along with any open sessions.
- 30 days of not using it, or five newer devices (deeno keeps the last five).

The key itself is never stored on the server: the profile keeps only a hash of it, so
even a copy of `/users/` cannot be turned back into a working key. The checkbox is
hidden in demo mode.

An author additionally can't insert arbitrary HTML into post text — the content is
rendered in safe mode (XSS protection for non-administrators).
