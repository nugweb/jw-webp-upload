# JW WebP Upload

Converts every JPEG and PNG upload to WebP and deletes the original file, so the media library
takes less disk space. It has no settings screen. Theme-agnostic and reusable across projects.

- Requires WordPress 6.5+, PHP 7.4+ and an image editor that can write WebP (Imagick, or GD built with WebP)
- PHP namespace `JW\WebpUpload`, prefix `jw_wu_` (hooks)
- License GPL-2.0-or-later

## Installation

1. Download `jw-webp-upload.zip` from the [latest release](https://github.com/nugweb/jw-webp-upload/releases/latest),
   or clone this repository into `wp-content/plugins/jw-webp-upload`.
2. In WordPress open **Plugins > Add New > Upload Plugin**, choose the zip and activate it
   (or activate it from the Plugins screen if you cloned it).
3. Upload an image. It is stored as WebP.

Check that the server can write WebP:

```bash
wp eval 'var_dump( wp_image_editor_supports( array( "mime_type" => "image/webp" ) ) );'
```

If that prints `false`, the plugin does nothing and uploads behave as before.

## How it works

The plugin hooks `wp_handle_upload` and `wp_handle_sideload`, which run right after the file lands
in `wp-content/uploads` and before WordPress creates the attachment. It writes a WebP copy, deletes
the original and hands WordPress the WebP path, so the attachment, every generated size and every
later lookup only see the WebP file. That covers the Media Library, the block editor, the REST API,
WooCommerce product images (including CSV import) and `wp media import`.

- **No original is kept.** The upload is gone once it has been converted. Back up first if you need the
  source files.
- **Quality 82.** Filter `jw_wu_quality`.
- **Longest side is capped at WordPress' big-image threshold (2560 px).** The plugin scales the image
  itself, so core never creates a `-scaled` copy and keeps the unscaled file as a second original.
  Filter `jw_wu_max_dimension` (keep it at or below the threshold).
- **EXIF orientation is applied** before conversion, and EXIF data (GPS included) is not carried over.
- **Alpha is kept** for transparent PNGs.

## What is left alone

| File | Why |
|---|---|
| GIF | Converting would drop the animation |
| SVG, PDF, video, audio | Not raster images WordPress edits |
| WebP, AVIF | Already modern formats |
| A PNG or JPEG whose WebP copy is not smaller | Typical for tiny flat-colour PNGs; converting would only cost space |
| Greyscale and palette PNGs, when the server uses GD | GD cannot write WebP from them (core reports success and leaves an empty file). Imagick has no such limit |
| Any upload where conversion fails | The upload is kept exactly as it came in |

Uploading converts new images only. Images that are already in the library stay as they are until you
run the command below.

## Converting images that are already in the library

A WP-CLI command converts the existing JPEG and PNG media, deletes the originals and rewrites the
URLs that point to them. **It is irreversible: take a database and uploads backup first.**

```bash
wp jw-webp-upload status                     # how many images, how much disk space
wp jw-webp-upload convert --dry-run          # list only, nothing changes
wp jw-webp-upload convert --confirm=shop.example.com --limit=50    # try a small batch first
wp jw-webp-upload convert --confirm=shop.example.com --yes         # the rest
```

`--confirm` must be the site address exactly as `status` prints it; it stops a run against the wrong
site. `--ids=12,34` converts only those attachments.

For every image, in batches of 20:

1. A WebP file and fresh sizes are written, and the attachment (file, MIME type, metadata) is switched to them.
2. Stored URLs are rewritten from the old files and sizes to the new ones. That covers post content and
   excerpts, post meta, options and term meta, including serialized data and JSON with escaped slashes.
   URLs match on the path under `uploads/`, so `http`, `https` and any host are all caught.
   Images used by ID (featured images, product galleries, the site logo) need no rewrite.
3. Only then are the old files deleted: the original, every old size, the `-scaled` pair and edited-image backups.

An interrupted run loses nothing: the files still to delete are parked in the `jw_wu_pending` option
and the next run finishes that batch first. Images whose WebP would not be smaller, or that fail to
convert, are reported and left as they were.

After a run, purge the page cache (W3 Total Cache) and the object cache, and check a few pages. URLs that
live outside the database (a CDN, an external site, a hard-coded theme file) are not rewritten.

## Hooks

```php
// Convert more types (default: image/jpeg, image/png).
add_filter( 'jw_wu_source_types', fn( $types ) => $types );

// Skip one upload. $upload has file, url and type.
add_filter( 'jw_wu_should_convert', fn( $convert, $upload ) => $convert, 10, 2 );

// WebP quality 1-100 (default 82).
add_filter( 'jw_wu_quality', fn( $quality, $file ) => 80, 10, 2 );

// Longest side in pixels (default: the big-image threshold, 2560).
add_filter( 'jw_wu_max_dimension', fn( $max, $size, $file ) => $max, 10, 3 );
```

## Notes for the server

- Large photos need memory while they are converted. The plugin asks WordPress to raise the limit for
  image work (`WP_MAX_MEMORY_LIMIT`), so keep `memory_limit` and `WP_MAX_MEMORY_LIMIT` at 256M or more.
- If the server cannot write WebP the plugin does nothing and uploads behave as before. Check with
  `wp eval 'var_dump( wp_image_editor_supports( array( "mime_type" => "image/webp" ) ) );'`.
- Page caches and CDNs that already hold the old JPEG/PNG URLs keep serving them until purged.

## Development

```bash
composer install
composer lint        # WordPress Coding Standards (phpcs.xml.dist)
composer lint:fix    # fix what phpcbf can
```

The code follows the WordPress Coding Standards and PHPCompatibilityWP for PHP 7.4+. The same check
runs on every push and pull request (`.github/workflows/lint.yml`).

## Releasing

1. Update `Version` in `jw-webp-upload.php` and `Stable tag` in `readme.txt`, and add the entry to `CHANGELOG.md` and the `readme.txt` changelog.
2. Commit, then tag and push: `git tag v1.0.1 && git push origin main v1.0.1`.
3. The `Release` workflow checks that the tag matches the plugin version, builds `jw-webp-upload.zip`
   (dev files are left out through `.gitattributes`) and attaches it to a GitHub release.

## Issues and contributions

Bug reports and pull requests are welcome at <https://github.com/nugweb/jw-webp-upload>. Run `composer lint`
before opening a pull request.

## License

Copyright (C) 2026 JogjaWeb. Released under the GNU General Public License v2.0 or later; see
[LICENSE](LICENSE).
