# Image WebP Converter

> Built by [Aaron Belchamber](https://belchamber.us) — Business Growth & Cloud Systems Architect
> A standalone, zero-config WordPress plugin — no dependency on any other project.
> More: [Brandager.com](https://brandager.com) · [Belchamber.us](https://belchamber.us) · [Tools.Belchamber.us](https://tools.belchamber.us)

## Description
Automatically converts newly uploaded JPG/JPEG/PNG images to WEBP format on the fly, via the WordPress upload pipeline (`wp_handle_upload`) — not a directory batch-scan. This reduces image file size while preserving quality, improving page load times.

## Features
- Converts JPG, JPEG, and PNG uploads to WEBP automatically as they come in.
- Preserves transparency for PNG images — and never drops below quality 80 for transparent images specifically, to avoid jagged compression artifacts on hard alpha edges.
- Corrects EXIF orientation before converting, so photos don't end up sideways.
- Converts CMYK JPEGs to RGB through ImageMagick (Imagick) when it is installed, and skips them when it is not; skips hosts that can't decode WebP back entirely, rather than risk a broken or corrupted result.
- **Convert Existing Images**: safely bulk-convert your current Media Library. Images not yet used anywhere convert immediately; images already in a post's content are converted with their references updated automatically, originals kept for your review; anything referenced from a page builder or widget is left untouched and reported, not guessed at.
- Cleanup Review screen to move reviewed originals to a holding folder (not deleted) once you're confident.
- Adjustable quality and an on/off toggle from the WordPress admin (Settings > WebP Converter).

## Installation
1. Upload the `image-webp-converter` folder to `/wp-content/plugins/`.
2. Activate the plugin through the 'Plugins' menu in WordPress.

## Usage
Once activated, every new JPG/JPEG/PNG upload is converted to WEBP automatically — nothing else to do. To convert images already in your Media Library, go to **Settings > WebP Converter > Convert Existing Images**.

## Configuration
Quality (0–100) and the automatic-conversion toggle are set at **Settings > WebP Converter** in wp-admin. No file editing required.

## Requirements
- PHP 7.4+
- The GD extension or ImageMagick (the Imagick extension). GD is preferred where it can encode WebP; ImageMagick is used automatically where it cannot.
- ImageMagick is also what converts CMYK JPEGs; without it they are skipped.

## Support
Open an issue on this plugin's repository, or contact the developer via [belchamber.us](https://belchamber.us).

## License
GPLv2 or later — see [readme.txt](readme.txt) for the WordPress.org-format changelog and FAQ.

## Where this copy comes from

This repository is a public copy of the plugin whose development source is the
`image-webp-converter/` folder of the private repository
`belchamber-plugins-private`. It is not a git mirror: it has its own root commit
and is brought up to date by hand (`publish-plugin.ps1` in the private
repository, run by hand). The two differ. This copy is 1.7.0; the private copy is
1.7.1 and also holds `src/class-iwc-redirect.php` and its test, which this copy
does not have. Changes are made in the private repository first.

## Testing against hostile PHP environments

This plugin has four branches no single workstation can reach: a GD build that
encodes WebP but cannot decode it, CMYK JPEG handling when Imagick is absent,
a lossless path needing PHP 8.1's `IMG_WEBP_LOSSLESS`, and a PHP 7.4
`imagedestroy()` call. They are exercised by
[wp-dev-playground](../wp-dev-playground)'s PHP matrix:

```
scripts\test\run-php-matrix.cmd
```

Needs wp-dev-playground installed (`pip install -e ..\wp-dev-playground` from a checkout next to this one) and a
container runtime (`wpp doctor`). All seven variants pass as of 2026-08-27.
