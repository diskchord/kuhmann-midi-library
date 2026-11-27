# Kuhmann MIDI Library

Kuhmann MIDI Library is a WordPress plugin for indexing and browsing a large MIDI directory as an SEO-friendly library. It turns `.mid` and `.midi` files into a public `kml_midi` custom post type, mirrors the directory tree into a hierarchical `kml_folder` taxonomy, and provides archive, folder, single-file, search, download, and playback views.

The plugin was built for publishing a navigable Kuhmann / Disklavier World MIDI mirror, but it can index any readable server-side MIDI folder.

Source: [https://github.com/diskchord/kuhmann-midi-library](https://github.com/diskchord/kuhmann-midi-library)

## Features

- Indexes `.mid` and `.midi` files from a configured server folder.
- Creates one WordPress post per MIDI file.
- Preserves folder structure through hierarchical taxonomy terms.
- Adds public archive, folder, and single MIDI templates.
- Supports search across the archive and within folders.
- Stores relative path, absolute path, filename, file size, modified time, and optional public URL metadata.
- Provides a protected download endpoint for MIDI downloads.
- Omits unavailable files from public library listings, search results, and WordPress/Yoast post sitemaps before pagination.
- Tracks internal per-file view and download counts in the WordPress admin.
- Adds meaningful meta descriptions and generated page summaries for archive, folder, and single MIDI download pages.
- Integrates descriptions, MIDI-specific titles, and linked file/breadcrumb structured data with Yoast SEO, with standalone metadata when no SEO plugin is active.
- Adds a beta browser playback / piano-roll view when a public file URL is configured.
- Includes `[kml_library]` for embedding a browsable library and `[kml_midi_player]` for a standalone local-file player.
- Reads chosen or dropped MIDI files directly in the browser, without uploading them or submitting the page.
- Supports WP-Cron indexing and WP-CLI indexing/status commands.

## Requirements

- WordPress 6.0 or newer.
- PHP 7.4 or newer.
- A server folder containing MIDI files that PHP can read.
- Optional: WP-CLI for faster command-line indexing.
- Optional: a public URL base for direct file downloads and browser playback.

## Installation

1. Copy this folder into `wp-content/plugins/kuhmann-midi-library`.
2. Activate **Kuhmann MIDI Library** in the WordPress admin.
3. Go to **Settings > Kuhmann MIDI**.
4. Set **Root folder (server path)** to the absolute path of the MIDI library.
5. Optionally set **Public URL base** if the same folder is available over HTTP.
6. Save settings.
7. Click **Start / Resume Index**.

After activation, WordPress rewrite rules are flushed. If routes do not resolve, visit **Settings > Permalinks** and save once.

## Configuration

### Root Folder

The root folder must be an absolute server path, for example:

```text
/var/www/html/wp-content/uploads/kuhmann-midi
```

The plugin recursively scans this folder and indexes files with `.mid` and `.midi` extensions.

### Public URL Base

If MIDI files are publicly accessible, set the matching URL base:

```text
https://example.com/wp-content/uploads/kuhmann-midi
```

When this is configured, single MIDI pages can load the beta browser player from the public file URL. Downloads still go through the plugin's `/midi-download/{post_id}/` endpoint so download counts can be tracked, as long as the underlying file remains readable by PHP.

Public MIDI entry pages return HTTP 404 and use the theme's not-found template when the indexed file is missing, unreadable, not a regular MIDI file, or outside the configured root folder. The indexer also skips files that fail these filesystem checks. The same validation protects downloads and file metadata. Unpublished and password-protected entries are not available through the public download endpoint. Previews remain available to users who can edit the entry.

The check uses the local file served by the download endpoint; a public URL base is optional and is not probed over HTTP. Unavailable files are excluded from public MIDI listings, WordPress search results that include MIDI files, and WordPress/Yoast post sitemaps. Exclusions are applied before counting and pagination, so missing entries do not leave empty result pages or consume slots that belong to available files. File links are checked again as the plugin renders them.

Indexed posts are retained in the admin. Restoring a file at its indexed path makes it eligible for listings again on the next request without a reimport. Validation reads matching indexed paths in database batches and caches results only within the current request; it does not walk the directory tree. Clear full-page/CDN caches when removing or restoring files, since a cached response can bypass PHP. The 404 guard remains for old external links and files removed after a listing was generated.

### Batch Size

The indexer processes files in batches through WP-Cron. Increase the batch size for faster indexing on capable servers, or lower it if the server hits timeouts.

Each batch saves the current directory and its last examined filename along with the remaining directory queue. Large directories continue in the next batch, including subdirectories encountered after the file limit. Directory symlinks are skipped to prevent cycles and traversal outside the library. Files added before a saved filename cursor are picked up by the next full scan.

Unchanged entries are not saved: repeated scans leave post modification dates intact and avoid redundant metadata and folder assignments. File metadata changes are written independently of post fields. Custom excerpts, post content, and existing view/download counts are preserved. Author and folder-term lookups are cached within each batch.

Cron, manual starts, and WP-CLI share a nonblocking MySQL/MariaDB advisory lock scoped to the WordPress site's database and options table. WP-CLI holds it for the entire command. Starting an active scan resumes its checkpoint instead of resetting it; a competing worker does no indexing work. The database releases ownership when the worker's connection closes, so a subsequent tick can replay an interrupted batch. This requires a normal connection to a single primary database with advisory-lock support; database proxies or custom database drop-ins must preserve that connection affinity. No expiring lease can admit a second worker while the first is merely slow. See [MySQL locking functions](https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html).

## Usage

### Public Routes

- MIDI archive: `/midi/`
- Folder archive: `/midi-folder/{folder}/`
- Download endpoint: `/midi-download/{post_id}/`
- Direct player endpoint: `/midi-player/{path-relative-to-web-root}`

For example, if a MIDI file is publicly available at `/uploads/midifile.mid`, open:

```text
https://example.com/midi-player/uploads/midifile.mid
```

### Shortcode

Render the root library:

```text
[kml_library]
```

Render a specific folder:

```text
[kml_library folder="classical/beethoven"]
```

Set the number of files shown per page:

```text
[kml_library per_page="100"]
```

Render a standalone MIDI player with local file selection and drag-and-drop support:

```text
[kml_midi_player]
```

Choose a `.mid` or `.midi` file, or drag one onto the player, to parse it immediately and display its title, duration, note count, and piano roll. Press **Play** when ready. There is no separate Load step, page submission, or server copy: your MIDI file stays on your device. Browser scripts and instrument samples may still load over the network; local MIDI contents are not sent with those requests.

**Try a demo** loads “The Man That Got Away” from the archive's **Disklavier Jazz 3** folder, a roughly three-minute performance for acoustic piano and acoustic bass. The complete original MIDI file is bundled unchanged with the plugin, so it does not depend on a particular archive URL at playback time. Nothing plays until the visitor presses Play.

The seek slider moves directly to a passage. Set **A**, seek to the end of the passage, then set **B** to enable the loop; press Play if playback is paused. A and B appear as labeled vertical lines on the piano roll, including when looping is disabled. Loop playback preserves normal note releases and uses brief fades at the passage boundaries; the next pass is scheduled ahead on the audio clock. Seeking outside the loop disables it. Choose **Grand piano (high quality)** or **File's instruments** explicitly; changing tempo preserves the current musical position. Changing sound pauses at the current position. Loading progress and errors have a persistent message area separate from the playback clock.

This is a musical preview: sustain (CC64) and sostenuto (CC66) extend sounding notes, including when seeking into a held note. Soft pedal (CC67) lowers its channel’s gain to 80% with a smooth 120 ms fade at normal tempo, including already sounding notes; release smoothly restores full volume. Seeking and looping restore the pedal level at the target position, and WAV export uses the same fades. Half-pedaling, pitch bend, expression, and SysEx effects are not reproduced, and percussion uses approximate synthesized drums. **Grand piano** enables WAV export of the full piece; A–B loop boundaries do not trim the export.

The legacy `upload` shortcode attribute now controls the local file picker. `upload="0"` hides it and disables file dropping; individual indexed MIDI pages also omit the picker. Uploads from older plugin versions still expire through the existing nightly cleanup, but the player no longer accepts new server uploads or `kml_uploaded_midi` URLs.

Render a standalone player for a specific public MIDI URL or root-relative path:

```text
[kml_midi_player src="/uploads/midifile.mid" upload="0"]
```

### WP-CLI

Start and run indexing until complete:

```bash
wp kml index --batch=800
```

Show indexer status:

```bash
wp kml status
```

Status includes the current or last run ID and `stats`: start/finish timestamps, completed ticks and directories, examined MIDI files, inserted posts, updated posts, unchanged entries, metadata writes, folder-assignment writes, skipped files, and errors. `updated` counts post saves only; metadata-only changes appear under `metadata_writes`. The settings page shows the write totals, and WP-CLI reports progress and final statistics. Counters and the queue are saved together after each completed batch; writes made before an interrupted batch's checkpoint may be observed as unchanged when that batch is replayed. WP-CLI exits with an error if locking fails or the completed scan reports errors.

## Search Indexing and Snippets

Published MIDI entries, the `/midi/` archive, and folder archives are public WordPress pages. The plugin does not set or override `noindex`. Remove any library-specific `noindex` rules in site snippets, and check **Settings > Reading > Discourage search engines from indexing this site** and your SEO plugin's visibility settings for **MIDI Files** and **Folders**.

Each file has a visible summary describing its title and folder. Folders use their edited description or a generated summary. Edit a MIDI post's **Excerpt** or a folder's **Description** to supply more specific information. Existing generated excerpts are refreshed at display time; no library rebuild is needed.

With **Yoast SEO**, the plugin supplies missing meta descriptions, adds MIDI context to default file/folder titles, and extends Yoast's existing schema graph with folder breadcrumbs and MIDI `AudioObject` metadata. Explicit per-entry Yoast titles and nonempty Yoast descriptions are retained. Yoast continues to own canonical URLs, robots directives, and sitemap generation; unavailable MIDI entries are removed from sitemap queries.

Yoast's XML cache is bypassed for the MIDI post sitemap and sitemap index, so filesystem changes are reflected in generated XML and sitemap page counts. Other Yoast sitemap caches keep their existing settings. Full-page/CDN caches still need to be purged separately.

Without an SEO plugin, the plugin supplies descriptions, archive/folder canonical URLs (including pagination), and linked `WebPage`/`CollectionPage`, `BreadcrumbList`, and `AudioObject` JSON-LD. WordPress supplies singular canonicals and its XML sitemap. With Rank Math, AIOSEO, SEOPress, or The SEO Framework active, head metadata is left to that plugin; the Yoast-specific integration does not apply.

These metadata changes target permanent public library pages. They do not change indexing policy for internal searches, previews, protected entries, or player URLs. Structured data describes the file and navigation; it does not claim ratings, composers, performers, or a Google music rich result.

After installing the update:

1. Remove the external snippet's `noindex` rule and clear WordPress, server, and CDN page caches.
2. Inspect a file and folder URL's response headers and page source. Check for remaining `X-Robots-Tag: noindex` or robots meta restrictions, one description, and the correct canonical URL. An `index` tag cannot cancel another `noindex` directive.
3. Confirm published files and folders appear in the active XML sitemap (`/sitemap_index.xml` with Yoast, or `/wp-sitemap.xml` with WordPress core). Enable their sitemap inclusion in the SEO plugin if excluded.
4. Validate representative pages with [Google's Rich Results Test](https://search.google.com/test/rich-results) and inspect/request recrawling in Search Console. Submit the active sitemap.

Google chooses whether to index a page and which snippet to display; meta descriptions and valid structured data are signals, not guarantees. See [Google's snippet guidance](https://developers.google.com/search/docs/appearance/snippet) and [breadcrumb documentation](https://developers.google.com/search/docs/appearance/structured-data/breadcrumb).

## Theme Overrides

The plugin ships default templates in `public/templates/`. Override them by copying matching files into the active theme:

- `single-kml_midi.php`
- `archive-kml_midi.php`
- `taxonomy-kml_folder.php`

## Development Notes

- Main plugin bootstrap: `kuhmann-midi-library.php`
- Post type and taxonomy registration: `includes/class-kml-post-types.php`
- Indexing and WP-CLI commands: `includes/class-kml-indexer.php`
- Admin settings page: `includes/class-kml-admin.php`
- Shortcode rendering: `includes/class-kml-shortcodes.php`
- Public routing, templates, downloads, and assets: `includes/class-kml-public.php`
- Search metadata and Yoast integration: `includes/class-kml-seo.php`
- Availability filtering before listing pagination: `includes/class-kml-availability.php`
- WordPress and Yoast sitemap exclusions: `includes/class-kml-sitemaps.php`

Run the dependency-free SEO regression checks with `php tests/seo.php`, `php tests/seo.php yoast`, and `php tests/seo.php rank-math`. These use WordPress stubs; also inspect rendered pages in the target WordPress installation after deployment.

Run listing and sitemap exclusion checks with `php tests/availability.php`.

Run indexer regressions with `php tests/indexer.php`. These cover complete traversal across file/directory limits, unchanged rescans and modification dates, selective writes, lookup caches, legacy queues, CLI/cron exclusion, and interrupted-batch recovery using WordPress/database stubs.

For live database lock checks, run `KML_TEST_MYSQL_SOCKET=/path/to/test/mysql.sock php tests/indexer-lock.php` against an isolated MySQL/MariaDB server with `mysqli` enabled. Optional `KML_TEST_MYSQL_USER` and `KML_TEST_MYSQL_PASSWORD` select credentials (defaults: `root` and an empty password). The test creates no tables; it checks contention between separate processes, site isolation, automatic recovery after SIGKILL, and ownership loss after reconnecting.

Run local player markup and retired-upload checks with `php tests/player-shortcode.php`.

Run browser player regressions with `sh tests/player-browser.sh` (requires Chromium; set `CHROMIUM` to another executable path). Use `KML_VIEWPORT=390,1200 sh tests/player-browser.sh` for a mobile viewport. These tests use the real browser DOM, File API, and bundled MIDI parser with deterministic clock and audio-output stubs; they check local reading, navigation, scheduling, errors, and layout, not audible sample quality.

This repository intentionally excludes MIDI libraries and other large/generated artifacts. Keep MIDI source folders outside the plugin directory, or ensure they remain ignored by git.

## Changelog

### Unreleased

- Replaced public file uploads and the Load step with immediate browser-local file selection and dropping.
- Added the original archive performance of “The Man That Got Away” as a multiinstrument demo, seeking, A–B looping, and an explicit sound choice.
- Preserved musical position when changing tempo and separated player messages from the playback clock.

### 0.1.13

- Excluded unavailable MIDI entries from public listings, searches, and WordPress/Yoast sitemaps before pagination, with automatic reappearance when files return.
- Added an early 404 guard for unavailable MIDI entries, shared with downloads and SEO metadata.
- Validated regular readable MIDI files within the configured library root, including resolved symlink boundaries.
- Improved search titles, visible summaries, descriptions, canonical URLs, and Yoast-compatible structured data.
- Added a bundled chromatic scale as the standalone player's default MIDI source.

### 0.1.12

- Aligned Play/Pause, Stop, and WAV creation in one responsive action row.
- Improved player loading, cancellation, and accessibility states.
- Added Apache License 2.0 release metadata and source attribution on individual MIDI entries.
- Expanded repository publishing metadata and ignore rules.

## License

Kuhmann MIDI Library is licensed under the [Apache License 2.0](LICENSE).

Third-party components retain their respective licenses; see [Third-Party Notices](THIRD_PARTY_NOTICES.md).
