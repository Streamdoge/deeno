# Changelog

Format based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
This project adheres to [Semantic Versioning](https://semver.org/).

## [1.3.0] — 2026-12-22

### Added

- **Nested categories.** Group sections into a hierarchy, use nested URLs and
  automatically redirect old category, article and RSS addresses when a branch is
  moved or renamed. The documentation theme shows collapsible nested navigation
  and a complete breadcrumb trail.
- **Contact form plugin.** Add a form with `[contact-form]` in a post or page.
  Submissions appear under Clients → Inquiries, can trigger email notifications,
  and are automatically removed after 90 days. The admin section appears only
  while the plugin is enabled. Full site snapshots include inquiries.

### Changed

- Keep category ordering consistent across the admin tree and documentation theme.
- Prevent category moves and publication when their new addresses would conflict.

## [1.2.1] — 2026-12-21

### Changed

- Refresh the README, installation guidance and screenshots.
- Use the standard editor and settings interface in the public demo, with hourly
  resets, English sign-in and individual session preferences.

### Fixed

- Edits to published demo content are saved as working revisions; public content
  remains available.
- Restrict archive downloads, backup scheduling and password reset in demo mode.

## [1.2.0] — 2026-12-20

### Added

- **Draft changes and review links.** Save a new version of a published post or page
  while its current version remains public. Open access in the editor to share a
  fixed saved version for 72 hours, then close access or refresh the link as needed.
- **Trash.** Restore deleted posts and pages with their revision history for 30 days.
  Administrators can permanently delete a trashed item. Scheduled maintenance removes
  expired items, and backups include both trash and saved working versions.
- Warn administrators if legacy ZIP backup files remain under the website directory; new backups require a private directory outside the site root.

- **"Structure" — the site as a tree, with drag to arrange.** A new admin section shows
  all sections and their articles at once: drag to reorder inside a section or to move
  an article into another one (which leaves a 301 from the old address). Drafts and
  scheduled posts are included, each title opens its editor, and every drop saves at
  once. When Settings → Site uses an automatic order, reordering inside a section isn't
  offered — it would be recomputed on the next page load — but moving between sections
  still works. Until now this existed only in the documentation theme, on the site
  itself; the section works with any theme.

- **Backups on a schedule.** The Backups page can now make them by itself — daily,
  weekly or monthly — and keep only the last N archives, deleting the oldest first.
  The schedule is checked when the dashboard is opened, so it works on hosting without
  cron; where cron exists, `php system/cron.php` does the same without making anyone
  wait and without depending on someone visiting the panel. Automatic archives are
  marked as such in the activity log. Nothing is scheduled by default.

- **"See also" — hand-picked links between posts.** The editor gets a **See also**
  field: pick posts from a searchable list (or type slugs), and the theme's "Read also"
  block shows exactly those, in your order, instead of guessing. Themes need no changes
  — `$cms->related($post, 3)` returns the picks first and tops the list up with
  tag-matched posts as before, so a partial list still fills out. A slug that no longer
  resolves to a published post is skipped rather than rendered as a dead link.

- **A feed per category.** `/<category>/rss.xml` carries just that section's posts,
  with the category's own title and description; the category page announces it, so
  subscribing from there gives a reader that section only. Addresses that aren't
  categories return 404 rather than an empty feed. Plugin routes gained a wildcard
  first segment (`*/rss.xml`) to make this possible — see [PLUGINS.md](PLUGINS.md).

- **"Remember me" on the sign-in form.** Sessions still expire — an hour of inactivity,
  a day at most — but with the checkbox ticked the browser keeps a separate long-lived
  key and deeno opens a fresh session from it instead of asking for the password again.
  The key is valid for 30 days, is stored in the profile only as a hash (a copy of
  `/users/` cannot be turned back into a working key), is replaced on every automatic
  sign-in, and covers the last five devices. Signing out forgets that device; changing
  the password forgets all of them, together with open sessions. The checkbox is hidden
  in demo mode, and automatic sign-ins appear in the activity log marked as such.

- **URL prefixes for posts and categories.** Settings → **"URLs"** adds an optional
  segment in front of post and category addresses: `blog` turns a post into
  `/blog/news/hello/`, `category` turns a section into `/category/news/`. Both are
  empty by default, so nothing moves unless you ask. It solves two things — a page and
  a category that want the same slug (put categories under a prefix and both work), and
  moving from a CMS that kept posts under `/blog/…`, where matching the old shape keeps
  existing links alive. Old addresses answer with a **301** to the new ones, including
  the redirects deeno writes when a post is renamed; sitemap, RSS and theme links follow
  automatically. A prefix is one segment of latin letters, digits and hyphens — service
  words and four-digit years are refused. Themes should build category links with
  `$post->categoryUrl()` or `$site->categoryUrl($slug)` instead of gluing them by hand
  (see [THEME.md](THEME.md)); the stock themes already do.

- **Author feeds and date archives.** Every post already carries an author and a date,
  and now those lead somewhere: `/author/<login>/` lists what one person published,
  `/2026/` and `/2026/09/` list a year and a month, both paginated like any other feed.
  Nothing has to be set up — the pages are built from posts as they are, and the stock
  themes link the byline and the date on a card to them. An unknown login, an empty
  month or a page past the end return 404 rather than an empty list, and drafts stay
  out. A year is only read as an archive when no category owns that slug, so a site
  with a category named `2026` keeps its address. Themes get `$author` and `$archive`
  in `index.php`, plus `$post->authorUrl()` and `$post->archiveUrl()` — see
  [THEME.md](THEME.md).

- **Activity log.** A new **Activity** section (administrators only) records what
  happened in the panel: sign-ins and failed attempts, saved and deleted posts and
  pages, category changes, uploaded and deleted files, accounts, themes, plugins,
  settings and backups. Every line carries the time, the login, the action, what it
  touched and the address the request came from; filters narrow the list by kind of
  action, by user or by a search over the target. Entries go to
  `/system/logs/activity.log` (one JSON line each) and roll over into
  `activity.log.1` past 1 MB, so the history survives the rollover. Because the log
  keeps logins and addresses, only an administrator can read it, it is closed in
  demo mode, and **Settings → System → "Activity log"** turns the recording off
  entirely. Clearing the log leaves the clearing itself as the first new line.

- **`post.saved` now always carries `type`.** Saving a *post* used to omit the key
  (only pages and restores had it), so a plugin couldn't tell posts from pages
  without guessing. The event also fires for archiving, revision restores
  (`restored` holds the revision id) and category renames — see
  [PLUGINS.md](PLUGINS.md).
- **Archiving posts.** A new **"Archived"** status for outdated material you don't
  want to delete: the post disappears from feeds, categories, tags, search, RSS and
  the sitemap, and its URL returns 404 — while the file, its media and its revision
  history stay intact. One button in the posts list sends a post to the archive and
  brings it back; the "Archived" filter above the list finds them. Coming back is
  always **as a draft**, so nothing you archived long ago reappears on the site
  without you reading it first.
- **Revision history for posts and pages.** Every save of an existing material
  copies the previous version to `/content/revisions/` first. The editor gets a
  **"History"** tab: when a version was saved, by whom and how large it is; open
  one to see its text and what differs from the current state, then restore it in
  one click. The state before a rollback is saved too, so a rollback can itself
  be rolled back. Depth is set in Settings → Site → **"Revisions to keep"**
  (10 by default, 100 max, **0 turns the feature off**); identical saves don't
  create duplicates, deleting a material deletes its history, a page that changes
  its slug takes its history along, and authors only see their own posts'
  history. History is included in backups.
- **Data migrations between versions.** deeno now records the data version in
  `config.php` (`current_build`) and, on the first admin login after the files
  are updated, quietly brings the installation up to date — a toast confirms it
  when something was applied. The 1.0 → 1.1 step enables the RSS and Social
  links plugins if you were using those features (so the feed and the icons
  don't silently disappear) and restores the protective `.htaccess` files.
  Upgrading no longer needs manual steps from the release notes.

### Changed

- Backups are complete, verified site snapshots with a SHA-256 file manifest, including
  CMS code, content, users, configuration, themes, plugins and statistics. Scheduled
  creation and retention preserve the previous verified archive if a backup fails.
- Public search includes published posts and pages with 50 results per page. Admin
  lookup dialogs load paginated results on demand. The editor uses Ctrl/Cmd+Shift+K
  for links, while Ctrl/Cmd+K opens quick navigation.
- Content catalogs, dashboard counters and asset caching avoid redundant processing
  and transfers. Statistics count page views accurately and label bounded top-page
  and daily unique counts.
- Large flat-file catalogs reuse unchanged file digests and metadata. Full-text
  search updates only the affected part of its local cache, and date sorting parses
  each distinct date once. Dynamic HTML also sends cache-prevention headers for
  reverse proxies, including NGINX.
- Added automated browser acceptance tests for Chromium, Firefox and WebKit.
  The PHP compatibility matrix covers 8.0–8.6.

### Fixed

- Prevent address collisions and stale edits from overwriting other work. Conflicts
  display the submitted text and a message. The homepage must be replaced before
  its current page can be unpublished.
- Harden file writes, grouped changes, revision restoration and migration. Failed
  operations preserve the previous state and report failure.

- **The plugin settings button was not square.** In a plugin row it inherited
  plain small-button padding and rendered as a 36×26 rectangle next to the 28×28
  delete icon, so the row looked assembled from two different sets. Both buttons
  are the same quiet square now, and colour only arrives on hover — indigo for
  settings, red for delete.
- **PLUGINS.md documented the wrong payload for `post.saved`** — it promised a
  `filename` key that the event never sent (the real one is `file`), so the ping
  example copied from the docs silently did nothing. The reference now matches the
  code, and a test pins the contract.

### Security

- Revoking an account terminates access immediately, and role changes take effect on
  the next request. Hardened direct HTTP protections for service paths, dotfiles,
  private content, archives and executable media on supported server configurations.

- **Backups are stored outside the site folder now.** An archive contains `users/`
  and `config.php`, and on hosts where nginx serves static files directly the
  `.htaccess` deny rules never apply to `.zip` — so a copy inside the web root was
  reachable by URL. deeno now writes archives to the hosting account's home
  directory (`~/deeno-backups-xxxxxxxx/`), falls back to `/backups/` only when
  nothing above the site is writable, and lets you pin the location with
  `"backups_dir"` in `config.php`. The Backups page shows where they are kept.
  Archives created earlier remain listed and downloadable.

## [1.1.0] — 2026-07-30

### Added

- **Plugins v2.** Plugins can now declare **settings** in `plugin.json` — deeno
  renders the form and adds a gear button on the Plugins page; values are kept
  in `system/plugin-data.php`, outside the plugin folder, so reinstalling or
  updating a plugin never wipes them (`PluginManager::setting()` reads them).
  Plugins can also **serve their own URLs** (`PluginManager::route()`), which are
  only consulted when nothing of deeno's own matched, so they can't shadow an
  existing post, page or category. Hook listeners take an optional **priority**
  (`Hooks::add($hook, $fn, 5)`), and two new filters — `admin.head` and
  `editor.toolbar` — extend the admin panel and the editor toolbar. The stock
  **Share buttons** plugin now uses this: the networks and the label are
  configurable.

- **Two new blog themes** in the deeno UI house style (indigo accent, Inter,
  hairlines, light/dark, RU/EN), each with a distinct idea and functionality:
  - **deeno-mag** — an editorial magazine: a curated homepage with a featured
    lead story pulled from sticky posts, per-category sections, reading time,
    and a top category navigation.
  - **deeno-author** — a personal author blog: an author hero with bio and
    social links, a chronological timeline grouped by year, a tag cloud,
    reading time, a drop-cap reading column, an author card and prev/next.

- **Demo mode** (`"demo_mode": true` in the config) for public sandbox
  deployments. Server-side (not just in the UI) it locks the sandbox down so a
  stranger can explore the panel without defacing or abusing it: deleting
  content, managing users, backups, themes, plugins and categories, changing
  site settings, uploading media, and editing the admin profile are all blocked;
  any post or page a visitor saves is forced to `draft`, so nothing they create
  reaches the public site. Visitors can still open the editor, write draft
  content, reorder, and switch their own panel theme and language. A banner
  marks the panel as a demo, blocked actions show a toast, and the login screen
  can display the demo credentials (`demo_login` / `demo_pass`).

### Changed

- **RSS and social links are plugins now.** The feed (`/rss.xml`, its
  autodiscovery link and the item count) moved into the stock **RSS feed**
  plugin, and the profile links moved into **Social links** — deeno's core no
  longer knows about either. Both ship enabled on a fresh install, so nothing
  changes out of the box; turn a plugin off and the feature is gone entirely,
  settings included. Themes need no changes: `$site->rss` and `$site->social`
  are now filled through the `site.rss` / `site.social` filters and are simply
  empty when the plugins are off.

  **Upgrading from 1.0:** enable *RSS feed* and *Social links* on the Plugins
  page — your existing feed setting and social URLs are picked up automatically.
  The Settings page no longer has those fields.

### Security

- **Backups could be downloaded by anyone who guessed the file name.** The
  protective `.htaccess` files for `/backups/`, `/users/`, `/cache/` and
  `/system/logs/` never made it into the distribution — `.gitignore` excluded the
  whole contents of those folders — so a copy downloaded from GitHub had them
  unprotected. Combined with a predictable backup name
  (`backup-YYYY-MM-DD-HHMMSS.zip`), that let anyone fetch a full site archive,
  including `config.php` and the `users/` files with bcrypt password hashes.
  Backup names now carry a random suffix, the `.htaccess` files ship with the
  distribution, and the installer recreates them if they are missing.

  **What to do after updating:** check `/backups/` on your site — if
  `https://yoursite/backups/<name>.zip` downloads instead of returning 403, move
  the existing archives out of the web root and change your admin password, as
  the hash may have leaked. On nginx use `nginx.conf.example`: `.htaccess` is
  ignored there, and on hosts where nginx serves static files directly it does
  not apply to `.zip` even on Apache.

## [1.0.0] — 2026-07-17

First public release. A complete, database-less flat-file CMS.

### Content

- Posts and static pages in Markdown with a YAML frontmatter header.
- Categories (title, slug, description, merging) and tags.
- A navigation menu built from static pages.
- Post statuses: draft, published, sticky, scheduled, unlisted.
- Site search and automatic 301 redirects when a post's address changes.
- RSS 2.0 feed and Sitemap 0.9.

### Editor

- Formatting toolbar: headings, bold/italic/strikethrough, highlight, text color,
  alignment, lists, quote, tables, inline/block code, links.
- Image and video (YouTube/Vimeo) embedding.
- Image crop and rotation on upload; live preview; scheduled publishing.
- Automatic draft recovery from the browser.
- Built with no external libraries.

### Media

- Media library with grid/list views and drag-and-drop upload.
- Automatic photo optimization on upload: downscale, compression, EXIF rotation
  baked into pixels, GPS metadata stripping.
- SVG and ICO support (SVG is sanitized on upload).

### Admin panel

- Dashboard with counters, a views chart, top pages and a security checklist.
- View statistics without cookies or IP storage (daily-salted hashes).
- Roles: administrator / editor / author, each with its own permissions.
- Jump bar (⌘K) for instant navigation.
- Light and dark admin themes; bilingual interface (English / Russian).
- One-click ZIP backups.

### Themes and plugins

- Themes are plain PHP templates with inheritance from `default`, no build step.
- Four bundled themes: `default`, `journal`, `deeno-news`, `deeno-docs`
  (a documentation/wiki theme with a navigation tree, on-page TOC with scroll-spy,
  breadcrumbs, and drag-and-drop arrangement for logged-in editors).
- An `example` starter theme (all markup and classes, no styling).
- Hook-based plugins (filters and events); five bundled: external links,
  lazy images, reading time, table of contents, share buttons.

### Security

- CSRF protection on every form; bcrypt password hashing.
- Brute-force protection by IP and by username.
- A strict Content-Security-Policy on the public site (inline scripts allowed by
  sha256 hash; external domains configurable in Settings → External scripts).
- HMAC-signed preview and password-reset tokens; sessions invalidated on password
  change.
- Self-protecting data files (`config.php`, `users/`, `secret.key` return 403).
- Upload type allowlist with MIME checked by content.
- HTML sanitization for non-administrator content.

### Reliability & performance

- Full-page cache with automatic content-based invalidation.
- Atomic writes for all data files (no corruption on interrupted writes).
- Append-based view statistics that don't slow down page serving.
- Cache-busting for theme assets and post covers.
