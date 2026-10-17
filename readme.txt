=== PDEV Image Optimizer - WebP & AVIF ===
Contributors: grzegorzpuszka
Donate link: https://ko-fi.com/puszkadev
Tags: image optimizer, image optimization, webp, avif, image compression
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Speed up WordPress image delivery with local WebP and AVIF optimization. Free, private, unlimited, with no subscription or PRO version.

== Description ==

PDEV Image Optimizer helps reduce image size and improve WordPress page load performance by converting JPEG, PNG, GIF, and WebP images locally to modern WebP or AVIF formats.

Optimize new uploads automatically or convert your existing Media Library in restartable batches. Smaller WebP and AVIF files can reduce image transfer size and improve page load performance, especially on image-heavy WordPress sites.

During repeated metadata updates in one upload request, unchanged images whose converted result was not smaller are not encoded again. This reuse is request-local and checks source content and conversion settings; failed attempts remain retryable. Upload conversion still runs synchronously.

Images never leave your server. There are no image limits, no external optimization service, no account, no subscription, and no PRO version.

Original images remain untouched. WordPress continues using the existing image URLs while supported browsers receive optimized WebP or AVIF files automatically.

= Why PDEV Image Optimizer? =

* **WebP and AVIF support** using Imagick or GD.
* **Faster image delivery** through smaller modern image formats.
* **100% local image optimization** - images are not uploaded to an external service.
* **Unlimited images** - no monthly quota or conversion credits.
* **No account or API key required** for image conversion.
* **No subscription or paid plan.**
* **No PRO version or feature paywall.**
* **Original images are never replaced or deleted during optimization.**
* **Automatic optimization** of new uploads and WordPress thumbnails.
* **Bulk optimization** for an existing Media Library with restartable progress.
* **Apache, LiteSpeed, and Nginx support.**
* **Optional Cloudflare integration.**

PDEV Image Optimizer was created as a lightweight alternative to image optimization plugins that depend on cloud dashboards, subscriptions, usage limits, or paid feature unlocks.

The goal is simple: generate modern image formats locally, reduce unnecessary image transfer, serve optimized images correctly, and provide enough diagnostics to understand when server configuration prevents optimization or delivery from working.

= What does the plugin do? =

PDEV Image Optimizer creates WebP or AVIF copies of images from the WordPress Media Library.

It can:

* Automatically optimize newly uploaded images.
* Convert an existing Media Library in small, restartable batches.
* Process WordPress thumbnail sizes.
* Optionally optimize supported images from the active theme.
* Scan for missing or obsolete thumbnails.
* Regenerate missing or all registered thumbnail sizes.
* Preview and clean obsolete PDEV-generated optimized files.
* Show storage savings and estimated transfer savings.
* Detect conflicting image plugins and rewrite rules.
* Test whether optimized images are actually delivered to visitors.
* Generate ready-to-copy Nginx configuration.
* Integrate optionally with Cloudflare.
* Provide a privacy-safe system report for troubleshooting.
* Run bulk optimization, cleanup, the delivery test, and settings changes from WP-CLI with `wp pdevio`.

You only need to choose:

* WebP or AVIF as the output format.
* Which source formats should be converted: JPEG, PNG, GIF, or WebP where applicable.
* Conversion quality.
* Whether new uploads should be optimized automatically.
* Whether supported images from the active theme should also be processed.

= Main features =

* Local WebP and AVIF image conversion with Imagick or GD.
* Automatic optimization of new WordPress uploads and generated thumbnails.
* Restartable bulk optimization of the existing Media Library.
* Optional optimization of supported images from the active theme.
* Thumbnail scan, missing-thumbnail repair, full regeneration, and obsolete-file cleanup.
* Cleanup that previews count and size before deleting only files whose name and location mark them as PDEV-generated (`image.jpg.pio.webp`).
* Cleanup modes for obsolete generated files or all PDEV-generated optimized files.
* Adjustable optimization speed, from a conservative shared-hosting profile to a fast profile for a VPS or dedicated server.
* Per-image safety limits that skip unsafe files without stopping the complete optimization job.
* WP-CLI command `wp pdevio` for optimization, targeted conversion, cleanup, status, the live delivery test, and format or speed changes.
* Storage usage and estimated transfer savings statistics.
* Apache and LiteSpeed delivery through managed `.htaccess` rewrite rules.
* Generated Nginx configuration for servers where WordPress cannot modify the web-server configuration directly.
* General image-plugin and rewrite-rule conflict detection.
* Optional Cloudflare Free-compatible cache integration.
* Live HTTP delivery test for WebP and AVIF responses.
* Detailed privacy-safe system report with copy and JSON export.
* Tested encoder support, server requirements, delivery status, and conflict checks, summarised on the main screen and detailed under System status.
* Actionable recovery instructions when a configuration check fails.
* Error history from the last 24 hours, limited to 50 entries.
* No external conversion service, telemetry, tracking, subscription, paywall, or PRO version.

= How does image optimization work? =

1. WordPress stores an image such as `photo.jpg` and usually creates thumbnail files such as `photo-768x512.jpg`.
2. PDEV Image Optimizer uses Imagick, or GD as a fallback, to create an optimized file next to each source file.
3. The optimized file is stored as a separate WebP or AVIF sidecar, for example `photo.jpg.webp`, `photo.jpg.avif`, or `photo-768x512.jpg.webp`.
4. The original image is not deleted, renamed, or replaced.
5. WordPress content continues using the existing URL ending in `.jpg`, `.png`, `.gif`, or `.webp`.
6. When a browser requests the original URL, the web server checks the browser's `Accept` header.
7. If the browser supports the selected modern format and the optimized sidecar exists, the server returns WebP or AVIF instead.
8. Browsers without support receive the untouched original image.

This approach keeps existing WordPress URLs, post content, image references, and metadata unchanged.

= Image delivery on Apache and LiteSpeed =

On Apache and compatible LiteSpeed servers, PDEV Image Optimizer adds a clearly marked `PDEV Image Optimizer` block to `.htaccess` inside the uploads directory.

If theme image optimization is enabled, the plugin also manages a marked block inside the active theme directory.

The rules:

* Detect WebP or AVIF browser support.
* Serve the optimized sidecar when available.
* Set the correct MIME type.
* Add `Vary: Accept` so caches know that one URL can return different image formats.

The uploads directory and its `.htaccess` file must be writable when the plugin needs to add or update these rules.

= Image delivery on Nginx =

WordPress cannot safely edit Nginx server configuration.

PDEV Image Optimizer therefore generates ready-to-copy `map` and `location` blocks in **System status**.

A server administrator must:

1. Add the generated `map` block to the appropriate `http` context.
2. Add the generated `location` block to the correct `server` context.
3. Test the Nginx configuration.
4. Reload Nginx.

Conversion and delivery are separate steps. Successfully generated WebP or AVIF files do not guarantee that visitors receive them if the required server rules are missing.

= Live image delivery test =

The Settings overview includes an optional live delivery test.

When an administrator clicks **Test image delivery**, PDEV Image Optimizer:

1. Creates a temporary one-pixel source image and optimized sidecar inside uploads.
2. Requests the original source URL with the appropriate `Accept` header.
3. Checks the returned HTTP status and `Content-Type`.
4. Immediately removes both temporary test files.

A successful result confirms that the server is actually returning `image/webp` or `image/avif`.

The test runs only when an administrator starts it manually.

= Server requirements =

PDEV Image Optimizer needs both:

* A working PHP image conversion library.
* Correct web-server configuration for automatic delivery.

Installing the plugin cannot add missing PHP extensions or override restrictions imposed by your hosting provider.

Required for image conversion:

* WordPress 6.4 or newer.
* PHP 8.0 or newer.
* Imagick or GD installed and enabled in PHP.
* The selected image library must support the selected output format.
* WebP support does not automatically mean AVIF support.
* The WordPress uploads directory must be writable by PHP.
* The server must provide enough memory and execution time for the images being processed.

Required for automatic delivery on Apache or LiteSpeed:

* Apache-compatible rewrite support (`mod_rewrite`).
* MIME support (`mod_mime`).
* Header support (`mod_headers`). Without it the rewrite rules stay inactive, so caches never store an optimized file without `Vary: Accept`.
* `.htaccess` files must be allowed and processed for the uploads directory.
* On Apache, this normally requires an appropriate `AllowOverride` setting.
* The uploads directory or its existing `.htaccess` file must be writable by PHP when the plugin manages delivery rules.
* When theme image optimization is enabled, the active theme directory must meet the same requirements.
* If the site root `.htaccess` already has rewrite rules for the uploads or theme folder (for example a media protection plugin), PDEV does not write its own `.htaccess` there, because that would switch those rules off. System status shows the generated rules to add to the root `.htaccess` below the existing rules.

Required for delivery on Nginx:

* Access to the Nginx website configuration.
* Permission to add the generated `map` block to the `http` context.
* Permission to add the generated `location` block to the correct `server` context.
* Permission to test and reload Nginx after changing the configuration.
* Server-level `add_header` directives (HSTS, CORS) are not inherited by the generated `location`; repeat them inside it. Deny rules for private upload folders must use `location ^~`.

If you use managed hosting and do not have access to these settings, ask your hosting provider:

* Whether Imagick or GD supports WebP or AVIF.
* Whether the required Apache modules are enabled.
* Whether `.htaccess` overrides are allowed.

PDEV Image Optimizer cannot bypass server restrictions imposed by the hosting provider.

= Hosting resource protection and image limits =

Image conversion can require considerably more memory than the compressed source file size suggests.

To reduce timeouts, HTTP 503 responses, PHP crashes, and shared-hosting resource-limit errors, PDEV Image Optimizer applies conservative limits before and during conversion.

Default limits for both Imagick and GD:

* Maximum source file size: **64 MB**.
* Maximum width or height: **16,384 pixels**.
* Maximum total image size: **25 megapixels**.

Additional GD protection:

* GD conversion uses a conservative **256 MB per-request memory budget**.
* The estimate includes decoded image pixels, the source file, current PHP memory usage, and a reserved safety margin.
* Your hosting provider or PHP configuration may impose a lower effective limit.

Additional Imagick protection:

* Memory limit: **128 MB**.
* Memory-map limit: **256 MB**.
* Temporary disk limit: **512 MB**.
* Processing time limit: **30 seconds**.
* Thread limit: **1 thread**.

These values are safety ceilings, not resource reservations.

The server or hosting account may enforce lower limits. Increasing a PHP or plugin limit cannot bypass CPU, RAM, process, disk, or I/O restrictions imposed by the hosting provider.

= Safe and restartable bulk optimization =

Media Library optimization starts with one WordPress attachment per request and may use two only after several fast batches.

Slow or memory-heavy batches automatically return to one attachment.

Short pauses are added between requests. Temporary HTTP 409, 429, 502, 503, and 504 responses use an increasing retry delay.

Progress is saved after every attachment, so an interrupted optimization job can continue without rescanning the whole Media Library from the beginning.

One WordPress attachment can contain:

* The original image.
* Multiple registered thumbnail sizes.

Processing one attachment can therefore still convert several physical image files.

Thumbnail regeneration always handles one attachment per request and pauses briefly before requesting the next one.

Thumbnail scanning is lighter and uses batches of up to five attachments.

If an image exceeds a safety limit, it is skipped and shown as a failed item with the reason in the conversion log and error list. Optimization continues with the next attachment.

The original image is never removed or modified.

Developers can adjust the safeguards with WordPress filters, but changes should reflect the actual limits of the hosting account.

== Installation ==

1. Install and activate **PDEV Image Optimizer**.
2. Open **Tools > Image Optimizer > Settings**.
3. Review the Overview section and follow the instruction next to every yellow or red check.
4. Choose WebP or AVIF as the output format.
5. Select the source image formats you want to convert.
6. Choose conversion quality.
7. Configure automatic optimization and optional theme image optimization.
8. Click **Save settings**.
9. On Nginx, open **System status > Nginx configuration**, copy the generated configuration blocks to your server configuration, test it, and reload Nginx.
10. Click **Test image delivery** in Overview.
11. Confirm that the response is `image/webp` or `image/avif`.
12. Open **Media library** and start optimization for existing images.

Do not enable overlapping WebP or AVIF delivery rewrite rules in multiple image optimization plugins.

== Frequently Asked Questions ==

= Is PDEV Image Optimizer free? =

Yes.

Every feature is available for free. There is no PRO version, paid feature unlock, image quota, subscription, or limited free plan.

= Does the plugin upload my images to an external service? =

No.

Images are converted locally on your WordPress server using Imagick or GD.

PDEV Image Optimizer has no image optimization API, cloud conversion service, telemetry endpoint, or analytics endpoint.

Cloudflare is contacted only when an administrator explicitly configures the optional Cloudflare integration or runs its compatibility test.

= Are original images deleted or replaced? =

No.

Original files remain untouched.

PDEV Image Optimizer creates a separate optimized sidecar next to each converted source image. WordPress continues using the original image URL.

= Does it optimize existing WordPress images? =

Yes.

The **Media library** optimization tool processes existing image attachments together with their registered WordPress thumbnail sizes.

Work is divided into small restartable requests.

A failed, oversized, or resource-intensive image is logged and skipped without stopping the remaining optimization job.

= Does it optimize new uploads automatically? =

Yes.

Automatic optimization can be enabled for newly uploaded images and the WordPress thumbnails generated from them.

= Does it support WebP? =

Yes.

WebP can be generated when the installed Imagick or GD library supports WebP encoding.

= Does it support AVIF? =

Yes, when the installed Imagick or GD build supports AVIF encoding.

Many servers support WebP but were compiled without AVIF support.

PDEV Image Optimizer cannot add AVIF support to PHP itself. If AVIF is unavailable, the PHP image library installed by your hosting provider must support it.

= Why do I see WebP or AVIF files on disk but my website still sends JPEG or PNG? =

Image conversion and image delivery are separate operations.

If optimized files exist but visitors still receive JPEG or PNG, conversion is working but the required web-server delivery rules are not.

On Apache or LiteSpeed, check:

* `.htaccess`.
* `mod_rewrite`.
* `mod_mime`.
* `mod_headers`.
* `AllowOverride`.

On Nginx, install the generated configuration and reload the server.

Also clear page, server, CDN, and browser caches before testing again.

= Which image library is used? =

Imagick is preferred when it supports the selected output format.

GD is used as a fallback.

The detailed **System status** report shows both libraries, their versions, supported image formats, and applicable resource limits.

= How can I check whether WebP or AVIF is really being delivered? =

Open **Settings > Overview** and click **Test image delivery**.

PDEV Image Optimizer creates temporary local test files, requests the original URL with the selected format in the `Accept` header, verifies the response, and immediately removes the test files.

A successful result confirms an `image/webp` or `image/avif` response.

The latest result remains visible until conversion or delivery settings change.

You can also verify a real image using your browser developer tools:

1. Open the **Network** panel.
2. Select an image request.
3. Check the response `Content-Type`.

The URL may still end in `.jpg` while the response type is `image/webp` or `image/avif`. This is expected.

= Why does the image URL still end in .jpg or .png? =

This is intentional.

PDEV Image Optimizer keeps existing WordPress URLs unchanged.

The web server serves the optimized WebP or AVIF sidecar transparently when the browser supports it.

This avoids replacing URLs stored in WordPress content, metadata, themes, or plugins.

= Why was an image skipped because of a resource or safety limit? =

The compressed file size does not indicate how much memory an image requires after decoding.

PDEV Image Optimizer skips sources:

* Larger than 64 MB.
* Wider or taller than 16,384 pixels.
* Larger than 25 megapixels.

GD and Imagick also have separate memory, time, disk, and thread safeguards described in **Hosting resource protection and image limits**.

A skipped attachment remains unchanged and is listed as an error instead of silently exhausting server resources.

= What are Thumbnail tools for? =

Thumbnail tools scan the Media Library for:

* Missing registered WordPress thumbnail files.
* Obsolete files associated with image sizes that are no longer registered.

They can create missing image sizes or fully regenerate thumbnails.

Full regeneration rebuilds sizes from the original upload. If WordPress cannot generate every registered size, the previous thumbnails and metadata are kept.

An interrupted regeneration continues from the last processed image when you click the same button again.

Thumbnail regeneration itself does not create WebP or AVIF files. Run Media Library optimization afterward.

= Can it optimize images stored in my WordPress theme? =

Yes.

Enable active theme image optimization in Settings.

The active theme directory must be readable and writable, and the web-server delivery rules must also cover that directory.

Development directories including the following are excluded from scanning:

* `node_modules`
* `vendor`
* `.git`
* `.svn`

= Are animated GIF files supported? =

Animated GIF files are detected and skipped so animation is not replaced with a static image.

A non-animated GIF can be converted when GIF is selected as a source format.

= Does the plugin use additional disk space? =

Yes.

Original files are preserved and optimized WebP or AVIF sidecars are stored next to them.

The **Storage savings** card shows the disk space used by optimized sidecars and estimates the smaller transfer size visitors may receive.

= Can I remove generated WebP and AVIF files? =

Yes.

**Optimized file cleanup** can scan PDEV-generated optimized files before deleting anything.

You can choose to remove:

* Obsolete generated files.
* All PDEV-generated optimized files.

The cleanup previews the number and size of files before deletion.

Scans save progress between batches of up to 500 directory entries. The panel requests the next batch automatically; WP-CLI also completes the preview before asking to delete files. A preview contains at most 20,000 candidates. When that limit is reached, delete the previewed batch and scan again. Unreadable directories are skipped with a warning. If files change during a scan, run another scan to refresh the preview.

Only files whose name and location identify them as PDEV-generated are removed, for example `image.jpg.pio.webp`. A real source extension must precede `.pio.`, and the file must sit inside the uploads or active theme folder, so a file you happened to name `something.pio.webp` is always left alone.

= What is removed when I uninstall the plugin? =

Uninstalling removes:

* Plugin options.
* The generated-file registry table.
* The plugin error log.
* Managed `.htaccess` delivery rules.

Generated `.pio.webp` and `.pio.avif` files remain on disk by default.

To remove them as well:

* Run **Optimized file cleanup** and choose **Scan all generated files** before uninstalling, or
* Enable **Delete generated files on uninstall** in the plugin settings.

On very large sites, uninstall-time deletion is a time-limited best effort and some generated files may remain.

Original images are never removed.

= Does it work with Cloudflare? =

Yes.

Local conversion and origin delivery work without a Cloudflare API connection.

Without a confirmed shared-cache rule, PDEV Image Optimizer uses private-cache protection so Cloudflare does not cache the wrong image format for a shared original URL.

The optional Cloudflare integration can:

* Configure a Free-compatible Cache Rule.
* Test image delivery.
* Purge cache.

Automatic Cache Rule creation requires a zone-scoped API token with:

* **Cache Settings: Edit**
* **Cache Purge: Purge**

The standard Cloudflare WordPress token preset supports cache purge but does not include **Cache Settings: Edit**.

The zone cache is purged automatically only after an optimization run that changed optimized files. On multisite, Cloudflare settings and actions are available to network administrators only.

Credentials can optionally be defined in `wp-config.php`:

`define( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_ZONE_ID', 'your-zone-id' );`

`define( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_API_TOKEN', 'your-api-token' );`

= Does the plugin send images or usage statistics anywhere? =

No.

Images are converted locally.

PDEV Image Optimizer has no telemetry or analytics endpoint.

Cloudflare is contacted only when an administrator explicitly provides credentials or runs the compatibility test.

The Ko-fi page is opened only after the user clicks its link.

= What is included in the system report? =

The system report includes:

* WordPress information.
* PHP information.
* Web-server information.
* Imagick status.
* GD status.
* Plugin settings.
* Image delivery status.
* Writable-directory checks.
* Cloudflare status.
* Optimization statistics.
* The latest live delivery test.
* Detected conflicts.
* Thumbnail status.
* Recent plugin errors.

The report excludes:

* Site URLs.
* Credentials.
* Personal data.
* Media content.
* Full server paths.

= How long are plugin errors stored? =

Only errors from the last 24 hours are shown and included in the report, with an additional maximum of 50 entries.

Paths, URLs, email addresses, and image names are redacted from the support report.

The log is removed when the plugin is uninstalled.

= Can I use WP-CLI? =

Yes. Every bulk operation is available through the `wp pdevio` command:

* `wp pdevio optimize [--force] [--attachments-only] [--theme-only]` - convert the Media Library, plus the active theme images when that option is enabled. `--force` re-optimizes every image from the start. Image operations in CLI and the admin screen share a MySQL/MariaDB connection lock. The database must support `GET_LOCK` on one server; an unavailable lock stops the operation. The lock is released when the operation finishes or its database connection closes.
* `wp pdevio convert <id>... [--force]` - convert one or more attachments by ID.
* `wp pdevio cleanup [--all] [--dry-run] [--yes]` - preview and delete generated optimized files. `--all` also removes current-format files, `--dry-run` only reports, `--yes` skips the confirmation prompt.
* `wp pdevio status` - show the output format, encoder, optimization speed, optimized and pending counts, delivery-rule status, and the last delivery test.
* `wp pdevio test-delivery` - run the live HTTP delivery test.
* `wp pdevio set [--format=<webp|avif>] [--speed=<conservative|balanced|fast>]` - change the output format or optimization speed, exactly like the Settings screen. Run without options to print the current values.

= Is there a PRO version? =

No.

Every feature is free and the plugin will remain free.

== External services ==

PDEV Image Optimizer does not use an external service for image conversion.

Cloudflare integration is optional.

When configured, PDEV Image Optimizer sends the configured Zone ID and API token to Cloudflare to manage its own Cache Rule and purge the selected zone.

The compatibility test requests one public Media Library image using different `Accept` headers and stores only technical response information.

Images are not uploaded to Cloudflare by this plugin.

Cloudflare information: [Terms](https://www.cloudflare.com/website-terms/) and [Privacy Policy](https://www.cloudflare.com/privacypolicy/).

== Screenshots ==

1. WebP and AVIF optimization settings - choose output format, source formats, conversion quality, automatic optimization, and optional theme image processing.
2. Bulk Media Library optimization - convert existing WordPress images and thumbnails with restartable progress and visible error reporting.
3. Thumbnail tools - find missing or obsolete WordPress image sizes and regenerate thumbnails when needed.
4. Cloudflare integration - configure optional cache compatibility, test delivery, and purge cache.
5. System status and diagnostics - inspect WordPress, PHP, server, Imagick, GD, WebP/AVIF support, image delivery, and recent plugin errors.

== Support ==

Support is provided **only through the official WordPress.org support forum for PDEV Image Optimizer**:

[PDEV Image Optimizer support forum](https://wordpress.org/support/plugin/pdev-image-optimizer/)

Support is not provided by email, through the author's website, Ko-fi, social media, private messages, or any other channel.

Please use the WordPress.org forum so questions and solutions remain public and useful to other users.

Before opening a support topic:

1. Open **Tools > Image Optimizer > System status**.
2. Review the detected configuration issues.
3. Copy the system report or export its JSON file.
4. Include the relevant diagnostic information in your forum post.

The support report is designed to omit URLs, credentials, personal data, full server paths, and media content.

== Changelog ==

= 1.4.2 =

* [Fixed] "Regenerate all thumbnails" now rebuilds sizes from the original upload instead of the `-scaled` or `-rotated` copy, so existing thumbnail URLs keep working and the original image stays linked to the attachment.
* [Fixed] A failed thumbnail regeneration (editor, memory or resource limit) restores the previous metadata and no longer deletes existing thumbnails. Files shared with another attachment are never removed.
* [Fixed] Thumbnail regeneration resumes from the last processed image after an interruption, retries a busy lock or transient server errors, and no longer slows down on large libraries.
* [Security] Optimized WebP/AVIF files are removed when their source image is deleted, even while another image operation is running, and Apache/Nginx rules only serve an optimized file while its source still exists.
* [Security] PDEV no longer writes rewrite rules into the uploads or theme `.htaccess` when the site root `.htaccess` has rewrite rules for that folder (for example media protection plugins); the rules are shown for manual placement instead.
* [Security] On multisite, Cloudflare actions and theme image operations require network administrator rights.
* [Fixed] Apache rewrite rules are active only when `mod_headers` is available, so caches never store an optimized variant without `Vary: Accept`. The delivery test also checks the `Vary` header.
* [Fixed] The generated Nginx location is limited to the uploads and theme folders and documents how to keep server-level headers and private-folder deny rules.
* [Fixed] Cloudflare zone cache is purged only after a run that changed optimized files; the purge permission check no longer purges the whole zone.
* [Fixed] Deleting media no longer causes a fatal error when WordPress cannot initialize its filesystem, and non-array attachment metadata from other plugins no longer causes a fatal error.
* [Fixed] Animated PNG (APNG) images are skipped instead of being converted to a static first frame.
* [Fixed] Cleanup removes stale temporary files left by an interrupted conversion and works when the uploads folder is a symlink.
* [Fixed] Multisite: cleanup and uninstall on the main site no longer touch subsite files, uninstall cleans every site, and network deactivation removes rules for every site.
* [Fixed] Uninstall no longer stops halfway on an unreadable folder.
* [Fixed] Bulk optimization retries HTTP 500 responses so the crash-skip logic can move past a failing image, and refreshes an expired REST nonce during long runs.
* [Fixed] WP-CLI `optimize` reports a lost lock as an error instead of a fatal error.
* [Performance] Media Library status uses a single aggregate query; theme image runs write their state once per batch and cache the theme status for five minutes.
* [Performance] Failure tracking skips option updates for unchanged entries and avoids reading the failure list for empty batches.
* [Performance] Automatic conversion avoids repeatedly encoding unchanged images whose optimized result was not smaller during successive metadata updates in the same upload request. Content changes and conversion errors remain retryable.
* [Performance] Cleanup scans use resumable directory batches, skip unreadable directories with a warning, and stop at the preview limit instead of walking the remaining tree. WP-CLI completes the scan before reporting or requesting deletion.
* [Performance] Media Library status reads only optimization signatures in bounded batches instead of loading all attachment metadata.

= 1.4.1 =

* [Fixed] Retried bulk starts retain their run identity and checkpoints; the last completed response can be replayed after a lost connection.
* [Fixed] Image operations and settings changes share a connection-scoped database lock, including CLI, retries, thumbnail regeneration and cleanup.
* [Fixed] Cleanup invalidates optimization state before deleting current variants, including interrupted or partially completed batches.
* [Fixed] Theme image conversion persists crash markers and per-image results so resumed batches skip repeatedly crashing files.
* [Fixed] Distribution builds reject output paths that would delete plugin sources or traverse directory links.
* [Fixed] Apache cache headers now match generated .pio.webp and .pio.avif files.
* [Fixed] Re-conversion removes an older optimized variant when the new result is not smaller than the source; failed removal is reported as an error.
* [Fixed] The Cloudflare delivery test finds current sidecar names and validates both HTTP statuses, image MIME types and Vary: Accept headers.

= 1.4.0 =

* [New] WP-CLI support. Run bulk optimization, targeted conversion, generated-file cleanup, the live delivery test, and format or speed changes from the command line with `wp pdevio` (`optimize`, `convert`, `cleanup`, `status`, `test-delivery`, `set`). The `optimize` command shares the same lock as the admin screen, so a command-line run and a browser run never process the same images at once.
* [New] Optimization speed setting (Conservative, Balanced, Fast) on the Settings screen. Bulk optimization now grows to larger batches with shorter pauses while the server keeps up, and still drops back to one image per request the moment a batch runs long or memory gets tight. Balanced is the new default. Shared hosting that sees timeouts can switch to Conservative; a VPS or dedicated server can use Fast. Filters `pdev_image_optimizer_max_batch_limit` and `pdev_image_optimizer_min_cooldown_ms` tune the ceilings further.
* [New] "Force optimize all" button on the Media Library screen re-optimizes every image from the start, next to the normal button that resumes where it left off. A "Stop optimization" button pauses a run with its progress saved; the button then reads "Continue optimization".
* [Changed] The main plugin screen is now a short summary: one line confirming that optimized images are being served, or only the checks that still need attention. The full diagnostic Overview moved to the top of the System status screen. When the live delivery test confirms visitors receive the optimized images, the summary is shown in green and a leftover competing rewrite rule from another plugin is treated as optional cleanup rather than a warning; the note about it now lives on System status.
* [Changed] Removed the database table that tracked generated files. A generated WebP or AVIF file is now identified only by its exact name (`image.jpg.pio.webp`) and its location inside the uploads or active theme folder. Cleanup and uninstall never remove a file unless a real source extension precedes `.pio.` in its name and it sits in a managed folder, so a file you happened to name `something.pio.webp` is always left alone. The old table is dropped automatically on update. New filter `pdev_image_optimizer_generated_roots` adds folders to the scan for sites that store media elsewhere.
* [Changed] Overwriting a generated file no longer depends on a database record. Any file at the reserved `.pio.webp` or `.pio.avif` path derived from a real source image is treated as PDEV's own and refreshed normally.

= 1.3.2 =

* [Fixed] AVIF bulk optimization could stop with an "HTTP 409" error on some servers and never recover. A single image whose AVIF encode outruns the server's memory or time limit was killing the PHP worker before it could report a failure, so the job never advanced past that image and every retry hit it again and left the optimization lock stranded. That image is now detected after the first crash, recorded as a failed image, and skipped so the rest of the library finishes; AVIF batches also process one image at a time, the encoder runs at a bounded speed (filter `pdev_image_optimizer_avif_speed`), a batch the web server kills mid-request no longer holds the lock for 90 seconds (kept fresh while running, reclaimed within 45 seconds otherwise), and the optimizer waits out a busy lock or a dropped connection instead of failing immediately. The crash-skip threshold is adjustable through `pdev_image_optimizer_max_attachment_attempts`.
* [Fixed] Large photos near the megapixel limit could fail with "cache resources exhausted" on Imagick. The Imagick pixel-cache limits are now large enough to process an image up to the safe megapixel cap, including its orientation pass, and stay adjustable through the `pdev_image_optimizer_imagick_resource_limits` filter.
* [New] Filter `pdev_image_optimizer_preferred_driver` (`gd` or `imagick`) forces which encoder is tried first. The capability probe still runs, so forcing a driver that cannot encode the chosen format falls back to the other one.
* [Fixed] After moving a site, migrating its database, or restoring from a backup, every previously generated file reported "a file with PDEV's reserved optimized-image name already exists and was not created by PDEV" and could not be optimized again. A valid WebP or AVIF sitting at the reserved `.pio` path is now treated as an earlier PDEV conversion and re-created normally (the hard refusal is kept only for a file that is not a valid image of the target format), and the ownership table is recreated automatically if a migration left it behind.
* [Changed] A competing WebP or AVIF rewrite rule from another plugin - often left in `.htaccess` after that plugin is removed - no longer disables PDEV delivery. PDEV now installs its own rules regardless and shows a warning that names the competing block, says whether the plugin that created it is still active, tells you which `# BEGIN` / `# END` block to delete when it is not, and points to the live delivery test.
* [Changed] Overview cleanup: removed the "View detailed status" button (it only opened System status, which repeats what Overview already shows); after a competing rewrite rule is detected, the live delivery test result now appears in the conflict block where the test button is, instead of only in the Image delivery row; and once that test passes, the loud competing-rule warning collapses to a short "delivery still works" note, leaving the details one click away.

= 1.3.1 =

* [Fixed] The 1.3.0 release package was incomplete: several class files were missing, which caused a fatal error (`Class "PDEV\ImageOptimizer\Rest\CleanupRoute" not found`) on sites that installed or updated to 1.3.0. This release ships the complete plugin.

= 1.3.0 =

* [Feature] Added registry-backed, preview-first cleanup for obsolete PDEV-generated WebP and AVIF files, with an optional "all generated files" mode that also clears the optimization state so images are regenerated.
* [Feature] Added a "Delete generated files on uninstall" setting; when enabled, the uninstaller removes registered `.pio.webp` / `.pio.avif` files (best effort, time-limited) while never touching originals.
* [Changed] Generated files now use the unambiguous `.pio.webp` and `.pio.avif` naming contract; legacy sidecars are no longer served or removed automatically.
* [Security] Cleanup accepts no browser-supplied paths and revalidates exact registry ownership immediately before deletion.
* [Fixed] The live delivery test no longer fails on a self-signed or mismatched certificate when the uploads URL is on this site's own host.

= 1.2.1 =

* [Release] First public build.

== Upgrade Notice ==

= 1.4.2 =
Fixes thumbnail regeneration deleting existing thumbnails, optimized files outliving deleted originals, media protection rules being bypassed, unnecessary full Cloudflare purges and several multisite issues. Server rules are refreshed automatically after updating.

= 1.4.1 =
Fixes interrupted and retried optimization, concurrent image operations, cleanup recovery, stale optimized variants and delivery checks. Requires MySQL/MariaDB GET_LOCK support on one database server. Save plugin settings after updating to refresh Apache/LiteSpeed rules.

= 1.4.0 =
Adds WP-CLI support (`wp pdevio`), an Optimization speed setting for faster bulk conversion, "Force optimize all" and "Stop" buttons on the Media Library screen, and a clearer main screen. The internal table that tracked generated files is removed and dropped automatically; generated files are now recognised by name and location.

= 1.3.2 =
Fixes an HTTP 409 failure during AVIF bulk optimization, a "cache resources exhausted" failure on large photos, and a "reserved optimized-image name" failure after moving or migrating a site. A competing rewrite rule from another plugin now warns instead of disabling PDEV delivery.

= 1.3.1 =
Fixes a fatal error in 1.3.0 caused by missing files in the release package. Update as soon as possible if you installed or updated to 1.3.0.
