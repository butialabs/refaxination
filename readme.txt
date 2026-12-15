=== Refaxination ===
Contributors: butialabs
Tags: media, files, uploads, orphaned, audit
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds orphaned files in Uploads and compresses images in use without changing their format or metadata. Runs through WP-CLI.

== Description ==

Refaxination indexes `wp-content/uploads` and looks up every file in the database to find the ones nothing references anymore.

It checks:

* WordPress attachments and post content
* Post meta and options
* ACF (Advanced Custom Fields)
* Yoast SEO
* The SEO Framework
* Seriously Simple Podcasting

Orphaned files can be moved to a quarantine folder and moved back later. Every move is logged.

Images that are still in use can be compressed in place. The format and the file name never change (a JPEG stays a JPEG, a PNG stays a PNG, a GIF stays a GIF, a WebP stays a WebP), and EXIF, XMP, IPTC and ICC data are kept byte for byte. PNG, GIF and lossless WebP stay lossless; JPEG keeps its own quality. The original goes to a quarantine folder before a file is replaced. The plugin uses libvips (php-vips with FFI), Imagick or GD, whichever the server has.

The heavy work runs through WP-CLI to avoid timeouts. The admin screen shows the results and builds the commands.

== Installation ==

1. Upload the `refaxination` folder to `/wp-content/plugins/`
2. Activate the plugin in the Plugins menu
3. Open Tools → Refaxination to see the dashboard
4. Run the scans with WP-CLI (see below)

Requirements: PHP 8.2+, WordPress 6.2+ or ClassicPress 2.0+, and WP-CLI.

== WP-CLI Commands ==

Scan the filesystem for files:

`wp refaxination scan files`

Scan the database for references:

`wp refaxination scan refs`

Generate a report:

`wp refaxination report`

Run with `--batch=100` to process in batches (recommended for large sites):

`wp refaxination scan files --batch=100`

List the image engines available on the server:

`wp refaxination compress engines`

Preview the compression, then run it:

`wp refaxination compress run --dry-run`

`wp refaxination compress run --quality=90`

Scale main images down to fit 2000x2000, keeping the aspect ratio:

`wp refaxination compress run --max-width=2000 --max-height=2000`

Put the originals back, or empty the quarantine once you are happy:

`wp refaxination compress restore --all`

`wp refaxination compress purge-quarantine --older-than=30`

== Frequently Asked Questions ==

= Does it delete files on its own? =

No. Scans only read. Files are moved or compressed only when you run `quarantine` or `compress run`, and both can be undone with `restore` and `compress restore`. The only command that deletes anything is `compress purge-quarantine`, which removes the originals kept in quarantine by the compression when you ask for it.

= Is it safe to run on a live site? =

The scans don't change files or content. For quarantine and compression, run with `--dry-run` first and keep a backup of the site.

= Where do moved files go? =

To `uploads/refaxination-orphans/`, keeping the folder structure. Each move is logged in `wp_refaxination_moves`, which stays after uninstall unless `REFAXINATION_UNINSTALL_DROP_MOVES` is defined in wp-config.php. `wp refaxination restore` puts them back.

= Does compression change the format or remove EXIF? =

No. The file keeps its format and name, and EXIF, XMP, IPTC and ICC data are copied back byte for byte. If they don't match, the original stays.

= Which images are compressed? =

By default the ones in use (referenced and library only). `--status` changes that. Files in the cleanup quarantine are never touched, and a file is replaced only when it gets smaller.

= Does it work on ClassicPress? =

Yes, on ClassicPress 2.0 and later, which is built on WordPress 6.2. The plugin doesn't use blocks, and the admin screen works without the block editor scripts. On ClassicPress, install and update it from the ClassicPress Plugin Directory with the ClassicPress Directory Integration plugin.

== Changelog ==

= 1.1.3 =
* Listed in the ClassicPress Plugin Directory (`Requires CP: 2.0` header, release zip for the directory)
* Shorter plugin description

= 1.1.2 =
* Compression can scale main images down to a maximum width and height, keeping the aspect ratio (`--max-width`, `--max-height`)

= 1.1.0 =
* Image compression (`wp refaxination compress`): same format and file name, metadata kept, lossless PNG/GIF/WebP, JPEG at its original quality
* libvips, Imagick and GD engines, chosen per file
* Originals kept in quarantine in `uploads/refaxination-originals/` and restorable
* ClassicPress 2.x support (minimum WordPress lowered to 6.2)
* Fix: the file scan skips the plugin's own quarantine folders
* Fix: operation duration no longer includes the timezone offset

= 1.0.1 =
* Added Brazilian Portuguese (pt_BR) translation
* Load plugin textdomain so bundled translations are applied

= 1.0.0 =
* Initial release
* Filesystem and database scanning
* Admin dashboard with tabs for Dashboard, Files, and Operations
* WP-CLI integration for scan and report commands
* Support for ACF, Yoast SEO, and The SEO Framework
* Quarantine manager with full audit log
