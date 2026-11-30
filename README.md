# WP Media Library Analyzer & Cleanup

A production-ready WordPress plugin that scans `wp-content` for **oversized images** and **unused media**, then helps you safely reclaim disk space — with confidence levels, backups, and zero automatic deletion.

## Features

- **Fast by default** — scans only media files (JPG, PNG, WebP, GIF, AVIF, SVG, …) across the Media Library and `wp-content`, with generous batch sizes and excluded-directory defaults (`cache`, `wpmla-backups`, `upgrade`, `node_modules`, `languages`). Plugin directories are never listed as media candidates (bundled plugin assets can never appear in a delete list), while plugin *code* is still searched for image references by default. A full scan finishes in a few progress steps on typical sites.
- **Oversized image detection** — JPG, PNG, WebP, GIF, AVIF, SVG (plus BMP/ICO/TIFF) with configurable size (KB) and pixel-dimension thresholds, including a display-need heuristic (content width vs. natural dimensions, scaled originals).
- **Whole-site usage comparison — results you can delete from without tension**. Every reference source on the site is checked, and any ambiguity is resolved as *used* (a questionable file is kept rather than risk deleting a used one):
  - **Database**: post content, excerpts, titles and GUIDs; Gutenberg/Elementor JSON attributes (`ids="…"`, `"ids":[…]`, `"id":123`); Elementor data; WooCommerce galleries; post meta (featured images, `_product_image_gallery`, custom fields, any `*_id` / `*_ids` key such as `banner_id`); widgets; options (site icon, custom logo, image/logo/avatar/header/background/… option names); comments; term descriptions; and user meta (profile images/avatars).
  - **Filesystem**: unregistered files, orphaned files outside the uploads tree, missing files (registered attachments whose files are gone).
  - **Theme/CSS**: image URLs referenced from theme stylesheets, theme PHP/JS and plugin PHP code.
  - **Derivatives follow their base both ways** — a referenced thumbnail keeps its original alive, and a used original keeps its generated sizes (srcset groups are never split).
  - **Same-name files**: if any path in the content matches, *every* same-named candidate is treated as used unless the paths clearly disambiguate.
- **Confidence levels** — every finding is classified High / Medium / Low with human-readable reasons. Only **High-confidence** items are eligible for one-click bulk delete; Medium/Low require individual review.
- **Full delete permission, sensible warnings** — unused images are one-click; used, large, low-confidence and theme/plugin files show an explicit warning (including the exact reference source) and require a per-item confirmation, but are never permanently blocked. Only genuinely unsafe paths (outside `wp-content`, backup folders) cannot be deleted.
- **Frontend stays intact** — normal cleanup only ever touches unused files: every candidate is re-checked against live posts, meta, options, comments, terms and user meta moments before deletion, references are listed in the dialog, and a backup is taken first — so no used image can disappear by accident.
- **Safe deletion** — backup-before-delete (with manifest), confirmation dialogs, fresh-reference re-check right before deleting, path traversal protection, and a live **recoverable space** display.
- **Correct cleanup semantics** — registered attachments are removed with `wp_delete_attachment()`; unregistered files go through validated filesystem operations. Generated thumbnails are removed together with their base file.
- **AJAX batch scanning** — chunked, resumable scanning with progress bar, **pause / resume / cancel**, configurable batch size, duplicate-scan protection, per-file rescan, and optional WP-Cron scheduling.
- **7 admin tabs** — Overview, Oversized, Unused, Orphaned, Missing, Scan History, and Settings — with search, filters, sorting, pagination, thumbnails, CSV export (with BOM), and a scan summary report.
- **Read-only by default** — the scanner never modifies or deletes anything; deletion only happens after explicit user action.

## Installation

1. Upload the plugin folder to `/wp-content/plugins/wp-media-library-analyzer-cleanup/`, **or** install it from *Plugins → Add New → Upload Plugin* and pick the zip.
2. Activate **WP Media Library Analyzer & Cleanup** through the *Plugins* menu.
3. Open *Media → Analyzer & Cleanup* (or the **Analyzer & Cleanup** entry in the admin menu).
4. Click **Start Scan**, wait for the progress bar (you can pause/resume/cancel at any time), then review each tab.

Requires WordPress 6.0+ and PHP 7.4+.

## Usage

1. **Overview** — latest scan summary: total files, oversized, unused, orphaned, missing, estimated recoverable space, and quick links into each tab.
2. **Oversized** — files over your size/dimension thresholds. Sort by size, open the file URL to judge whether it is actually needed, then delete High-confidence entries.
3. **Unused** — registered files with no detected references. Review the listed reasons (e.g. “registered, no references found”), then bulk-delete High-confidence items or open items one by one for Medium/Low.
4. **Orphaned** — files on disk that are not registered as attachments (theme/plugin files are reported as Low confidence and are **not** deletable).
5. **Missing** — attachments whose files no longer exist; clean up the dangling records.
6. **Scan History** — previous scans with counts, duration, trigger type (manual/cron), and status; CSV export of any scan.
7. **Settings** — thresholds (KB, max/min dimension), file-type groups, excluded directories, confidence required for bulk delete, batch size, WP-Cron schedule, and backup behaviour (on/off, how many backups to keep).

### Safety model

- Nothing is ever deleted automatically — not by the scanner, not by cron.
- Every delete runs a fresh reference check moments before execution; if a new post now references the file, deletion is blocked.
- Backups are written to `uploads/wpmla-backups/` with a JSON manifest; the plugin never touches that directory while scanning.
- All actions require the `manage_options` capability and valid nonces.

## Frequently Asked Questions

**Does the scan change any files?**
No. Scanning is strictly read-only. Only explicit delete actions (with confirmation and backup) modify anything.

**What does “recoverable space” mean?**
The summed size of High-confidence unused files that the plugin can delete in one click.

**Can I restore a deletion?**
Yes, if backups are enabled: the files and a manifest are stored under `uploads/wpmla-backups/backup-…/`. Copy them back to their original location.

**Why is a file “Medium” confidence?**
Commonly because it was uploaded in the last few days, is a generated thumbnail, or its usage could not be fully verified. Review it individually before deleting.

## Changelog

### 1.0.1
- Fix: renamed the scan `cursor` DB column — `CURSOR` is a MySQL reserved keyword, so the activation `CREATE TABLE` statement failed and WordPress reported it as "unexpected output during activation".
- Fix: activation output is now buffered (logged, never shown), and missing tables are created automatically after plugin updates.

### 1.0.0
- Initial release: oversized + unused media analysis, 7-tab admin UI, AJAX batch scanning with pause/resume/cancel, confidence-rated cleanup with backups, CSV export, WP-Cron scheduling.

## License

GPL-2.0-or-later.
