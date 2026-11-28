# Changelog

All notable changes to JW WebP Upload are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-11-28

### Added

- Converts JPEG and PNG uploads to WebP (quality 82) on `wp_handle_upload` and `wp_handle_sideload` and deletes the original file.
- Caps the longest side at WordPress' big-image threshold so core never keeps an unscaled original, applies EXIF orientation and keeps PNG transparency.
- Leaves GIF, WebP, AVIF, SVG and non-image files alone, and keeps the original when WebP is not smaller, the server cannot write WebP or the conversion fails.
- Filters `jw_wu_source_types`, `jw_wu_should_convert`, `jw_wu_quality` and `jw_wu_max_dimension`.
- `wp jw-webp-upload status|convert` converts images that are already in the media library: new WebP file and sizes, serialization-aware rewrite of stored URLs (posts, post meta, options, term meta), then deletion of the old files. Resumable, with `--dry-run`, `--ids`, `--limit` and a `--confirm=<site address>` guard.

[1.0.0]: https://github.com/nugweb/jw-webp-upload/releases/tag/v1.0.0
