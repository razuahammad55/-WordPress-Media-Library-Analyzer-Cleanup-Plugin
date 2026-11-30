=== WP Media Library Analyzer & Cleanup ===
Contributors: razuahammad55
Tags: media library, cleanup, unused images, oversized images, optimization
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scans the entire wp-content directory to find oversized images, unused media, orphaned files and missing attachments — with a safe, verified cleanup workflow.

== Description ==

WP Media Library Analyzer & Cleanup walks the whole `wp-content` directory (not just the Media Library) and answers two questions:

1. **Which images are unnecessarily large?** Configurable file-size and dimension thresholds, high-resolution detection, and an optional display-width heuristic.
2. **Which media files are provably unused?** A multi-pass reference engine compares every reference on the site: posts, pages, excerpts, Gutenberg/Elementor JSON attributes (`ids="…"`, `"ids":[…]`, `"id":123`), classic content, WooCommerce galleries, custom fields and any `*_id` meta key, widgets, options, featured images, attachment relationships, comments, term descriptions, user meta (avatars), active theme files and plugin code. Anything referenced anywhere — frontend or backend — counts as used and is ignored; ambiguous matches are always treated as used.

Every file gets:

* A usage verdict: Likely used / Potentially unused / Orphaned / Missing file
* A confidence level: High / Medium / Low
* A clear explanation of why it was flagged
* A recommended optimization action (for oversized images)

= Safety first =

* Scanning is 100% read-only — no file is ever modified by a scan.
* Nothing is deleted automatically, ever.
* References are re-checked on the server immediately before any deletion.
* Only high-confidence candidates are eligible for one-click bulk deletion; medium/low confidence requires individual confirmation.
* Backups (files + attachment database rows) are created before deletion.
* Theme, plugin and backup directories can never be deleted through the plugin — plugin-bundled media files are not even listed as candidates.

= Features =

* Batch-based, AJAX-driven scanning with progress bar, pause/resume/cancel
* Handles tens of thousands of files without timeouts (configurable batch size)
* Search, filter (type / size / usage status / confidence), sort and pagination
* Thumbnail previews, detailed file info and full "checks performed" list
* Per-file rescan with fresh queries
* Exclude files from future recommendations (persistent)
* CSV export of any result list
* Scan history with per-scan summaries
* Optional automatic scans via WP-Cron
* Works with JPG, PNG, WebP, GIF, AVIF, SVG, video, audio and document files

== Installation ==

1. Upload the plugin folder to `wp-content/plugins/` (or install the ZIP via Plugins → Add New → Upload Plugin).
2. Activate **WP Media Library Analyzer & Cleanup**.
3. Open **Media Analyzer** in the admin menu.
4. Click **Start new scan** and wait for the progress bar to finish.
5. Review the Oversized Images, Unused Media, Orphaned Files and Missing Files tabs.

== Frequently Asked Questions ==

= Does scanning change any files? =

No. The scanner is completely read-only: it only reads directory listings, file sizes, image headers and database content.

= What does "confidence" mean? =

* **High** — no references were found after checking content, metadata, options, theme files, featured images and attachment relationships. Safe for bulk deletion.
* **Medium** — no references were found, but one or more checks were inconclusive (recent upload, edited image, incomplete theme scan, same filename elsewhere). Requires individual confirmation.
* **Low** — not enough information (e.g. the file lives outside the uploads directory). Manual review only.

= Where are backups stored? =

In `wp-content/uploads/wpmla-backups/`, protected with an `.htaccess` deny rule and a `index.php`. The newest N backups are kept (configurable).

= Why can't I delete a file from a theme? =

Files inside `themes/`, `plugins/` and `mu-plugins/` are intentionally protected — deleting them can break your site. They are listed for review only.

= The scan is slow on my large site. =

Lower the batch size in Settings, exclude directories you don't care about, and keep the browser tab open while the progress bar runs. Scans resume automatically if you leave and come back.

== Changelog ==

= 1.0.1 =
* Fix: renamed the scan cursor database column — "cursor" is a MySQL reserved keyword and made the activation CREATE TABLE statement fail (the "unexpected output during activation" notice).
* Fix: activation now buffers its output so WordPress can never report stray characters; any captured output or DB error goes to the debug log.
* Improvement: missing tables are created automatically after plugin updates (self-heals installs affected by the failed activation).
* Fast scan by default: images only (jpg/png/webp/…), larger scan batches, and extra excluded directories (node_modules, languages). Plugin directories are never listed as media; plugin code is still searched for image references (setting) so files used only by plugins are never reported unused.
* Whole-site accuracy pass: JSON block/builder IDs (`"ids":[…]`, `"id":…`), comments, term descriptions, user meta and any `*_id`/`*_ids` meta key are now scanned; a referenced thumbnail keeps its base image alive and vice versa; reference search walks nested theme/plugin folders correctly; every ambiguous match is treated as *used* so the unused list only contains provably-unused files.
* Full delete permission with warnings: used, large, low-confidence and theme/plugin files are no longer hard-blocked — they show an explicit warning with the exact reference source and require a per-item confirmation instead. Only unsafe paths (outside wp-content / backups) remain impossible to delete. Unused images stay one-click, so the frontend is never affected by a normal cleanup.

= 1.0.0 =
* Initial release.
