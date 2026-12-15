# Refaxination

Finds orphaned files in the WordPress uploads folder and compresses the images that are still in use.

## Description

Refaxination indexes `wp-content/uploads` and looks up every file in the database: attachments, post content, post meta, options and a few third-party plugins. Files that nothing references are marked as orphans and can be moved to a quarantine folder.

Everything runs through WP-CLI, so large sites don't hit HTTP timeouts. The admin screen only shows results and history, and builds the commands for you.

## Requirements

- PHP 8.2+
- WordPress 6.2+ or ClassicPress 2.0+ (ClassicPress 2 is built on WordPress 6.2)
- WP-CLI

## WP-CLI commands

```bash
# Index the files
wp refaxination scan files
wp refaxination scan files --batch=100

# Find references in the database
wp refaxination scan refs
wp refaxination scan refs --batch=100

# Report
wp refaxination report
wp refaxination report --format=json
wp refaxination report --format=csv

# Compress images in place
wp refaxination compress engines
wp refaxination compress run --dry-run
wp refaxination compress run --status=referenced,library_only --quality=90
wp refaxination compress run --max-width=2000 --max-height=2000
wp refaxination compress restore --all
wp refaxination compress purge-quarantine --older-than=30
```

## ClassicPress

Refaxination runs on ClassicPress 2.0 and later (the main file has a `Requires CP: 2.0` header) and is listed in the [ClassicPress Plugin Directory](https://directory.classicpress.net/). On ClassicPress, install it with the ClassicPress Directory Integration plugin ("Install CP Plugins" menu), which also delivers the updates: because of the `Requires CP` header, ClassicPress doesn't take updates for it from WordPress.org.

Each tag publishes `refaxination-vX.Y.Z.zip` (unpacks to `refaxination/`) to the GitHub Release, which the ClassicPress directory reads, and the same build to WordPress.org.

## Image compression

`wp refaxination compress run` never changes the format or the file name: a JPEG stays a JPEG, a PNG stays a PNG, a GIF stays a GIF and a WebP stays a WebP.

PNG, GIF and lossless WebP are re-encoded without loss, and the decoded pixels must match the original. JPEG keeps the quality it was saved with (read from its quantisation tables) and its chroma subsampling, up to `--quality` (default 100, so JPEG quality never drops unless you ask). Lossy WebP is saved at `--quality`.

`--max-width` and `--max-height` (either or both) scale the main file of an image down to fit, keeping its aspect ratio: with a 2000x2000 limit, a 5000x1000 image becomes 2000x400. Smaller images are never upscaled, thumbnails and animated GIFs are never resized, and the attachment's width and height in WordPress are updated (and put back by `compress restore`). The pixel check does not apply to resized images, and EXIF keeps the original pixel dimensions.

EXIF, XMP, IPTC, ICC and text metadata are copied back byte for byte. A file is replaced only if it shrinks by at least `--min-saving` percent (default 1), and the original stays in quarantine in `uploads/refaxination-originals/`, where `compress restore` can bring it back.

By default only images in use (`referenced`, `library_only`) are processed. `--status` changes that. Files in the cleanup quarantine (`moved`) are never touched.

Each file goes to the first engine that can handle it:

| Engine | Requirement | Handles |
|--------|-------------|---------|
| libvips | `php-vips` (`jcupitt/vips`) with PHP FFI, installed by the site | JPEG, PNG without palette, WebP. Never GIF, because it re-quantises the palette. |
| Imagick | `imagick` extension | JPEG, PNG, GIF (animated too), WebP |
| GD | `gd` extension | 4:2:0 JPEG, 8-bit PNG without alpha, static GIF, WebP without alpha |

Files no available engine can process without loss (APNG, animated WebP, CMYK JPEG, 16-bit PNG when only GD is present) are skipped and listed at the end of the run.

## Database tables

| Table | Purpose |
|-------|---------|
| `wp_refaxination_files` | Indexed files with status and MIME type |
| `wp_refaxination_references` | Where each file is referenced |
| `wp_refaxination_operations` | Operation history and progress |
| `wp_refaxination_moves` | Log of quarantine moves, kept on uninstall |
| `wp_refaxination_compressions` | Log of compressions and their quarantined originals, kept on uninstall |

## Scanners

- WordPress attachments
- Post content
- Post meta
- WordPress options
- ACF (Advanced Custom Fields)
- Yoast SEO
- The SEO Framework
- SSP (Seriously Simple Podcasting)

## Changelog

### 1.1.3

* ClassicPress Plugin Directory support: `Requires CP: 2.0` header, one release workflow that publishes `refaxination-vX.Y.Z.zip` to the GitHub Release and the same build to WordPress.org, shorter plugin description
* CI activates the plugin and runs the scans on the latest ClassicPress

### 1.1.0

* Image compression: `wp refaxination compress run|restore|engines|purge-quarantine`. Same format and file name, metadata kept byte for byte, lossless PNG/GIF/WebP with pixel checks, JPEG at its original quality.
* libvips (php-vips with FFI), Imagick and GD engines, chosen per file
* Originals kept in quarantine in `uploads/refaxination-originals/`
* Admin split into Cleanup and Compression tabs, each with its own summary and command builder
* ClassicPress 2.x support (minimum WordPress lowered to 6.2, admin works without the block editor scripts)
* Fix: the file scan now skips `refaxination-orphans/` and `refaxination-originals/`
* Fix: operation duration no longer includes the site timezone offset

### 1.0.1

* Add Brazilian Portuguese (pt_BR) translation
* Load plugin textdomain so bundled translations are applied

### 1.0.0

* Initial release
* Filesystem and database scanning
* Admin dashboard with tabs for Dashboard, Files, and Operations
* WP-CLI integration for scan and report commands
* Support for ACF, Yoast SEO, and The SEO Framework
* Quarantine manager with full audit log
