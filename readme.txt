=== JW WebP Upload ===
Contributors: jogjaweb
Tags: webp, images, media, optimization, performance
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts every JPEG and PNG upload to WebP and deletes the original file to save disk space. No settings screen.

== Description ==

JW WebP Upload turns each JPEG and PNG you upload into a WebP image and removes the original file, so the media library takes far less disk space. There is nothing to configure: activate it and new uploads are converted.

The conversion happens before WordPress creates the attachment, so the attachment, every generated size and every later lookup only ever see the WebP file. It covers the Media Library, the block editor, the REST API, WooCommerce product images (including CSV import) and `wp media import`.

**What it does**

* Converts JPEG and PNG uploads to WebP (quality 82) and deletes the original.
* Caps the longest side at WordPress' big-image threshold (2560 px), so core never keeps an extra unscaled original.
* Applies the EXIF orientation first, so phone photos are not left sideways. EXIF data, GPS included, is not carried over.
* Keeps transparency in PNG files.
* Leaves GIF (animation), SVG, WebP, AVIF and non-image files alone.
* Keeps the original when WebP would not be smaller, when the server cannot write WebP, or when anything fails.

**Convert the images you already have**

A WP-CLI command converts the existing library: it writes WebP files and fresh sizes, rewrites the URLs stored in posts, post meta, options and term meta (serialized data included), and only then deletes the old files. An interrupted run resumes where it stopped.

`wp jw-webp-upload status`
`wp jw-webp-upload convert --dry-run`
`wp jw-webp-upload convert --confirm=example.com --limit=50`

This is irreversible: take a database and uploads backup first.

**Developer hooks**

* `jw_wu_source_types` – MIME types to convert (default `image/jpeg`, `image/png`).
* `jw_wu_should_convert` – return false to skip one upload.
* `jw_wu_quality` – WebP quality, 1 to 100 (default 82).
* `jw_wu_max_dimension` – longest side in pixels (default: the big-image threshold).

== Installation ==

1. Upload the `jw-webp-upload` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate the plugin through the Plugins screen.
3. Upload an image. It is stored as WebP.

Your server needs an image editor that can write WebP: Imagick, or GD built with WebP support. Without one the plugin does nothing and uploads behave as before.

== Frequently Asked Questions ==

= Is the original image kept? =

No. Once converted, the original file is deleted. Back up first if you need the source files.

= Why did one PNG stay a PNG? =

The original is kept when its WebP copy would not be smaller (typical for tiny flat-colour PNGs). When the server uses GD, greyscale and palette PNGs are also left alone, because GD cannot write WebP from them. Imagick has no such limit.

= Are my existing images converted? =

Not automatically. Run `wp jw-webp-upload convert` (see the description). It is irreversible, so back up first.

= Do I need to do something after converting the library? =

Purge your page cache and object cache, then check a few pages. URLs that live outside the database (a CDN, another site, a hard-coded theme file) are not rewritten.

= Large photos run out of memory. =

Converting needs memory. The plugin asks WordPress to raise the limit for image work, so keep `memory_limit` and `WP_MAX_MEMORY_LIMIT` at 256M or more. Imagick uses less PHP memory than GD.

== Changelog ==

= 1.0.0 =
* Converts JPEG and PNG uploads to WebP and deletes the original file.
* Caps the longest side at the big-image threshold, applies EXIF orientation and keeps PNG transparency.
* Adds `wp jw-webp-upload status|convert` to convert images that are already in the media library, with URL rewriting, resume, `--dry-run`, `--ids`, `--limit` and a `--confirm` guard.
* Adds filters `jw_wu_source_types`, `jw_wu_should_convert`, `jw_wu_quality` and `jw_wu_max_dimension`.

== Upgrade Notice ==

= 1.0.0 =
First release.
