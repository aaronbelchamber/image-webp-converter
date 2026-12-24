<?php
/**
 * The Imagick and GD encoders behind iwc_convert_image_file_to_webp().
 *
 * @package Image_WebP_Converter
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Encode via ImageMagick.
 *
 * Reaches hosts the GD path cannot: a PHP built with a GD that has no WebP
 * delegate, on a server where ImageMagick handles WebP perfectly well. Those
 * installations previously converted nothing at all and said nothing about it.
 *
 * Deliberately mirrors the GD path's decisions rather than inventing its own —
 * same colourspace correction, same orientation baking, same alpha quality
 * floor, same lossless-versus-lossy comparison — so which library happened to
 * be available does not change what the site ends up serving.
 *
 * One genuine difference: ImageMagick carries the ICC profile across, where GD
 * discards it. That costs a few hundred bytes and is the correct behaviour;
 * dropping a profile silently shifts colour on wide-gamut images.
 */
function iwc_convert_with_imagick(string $source_path, string $mime_type, string $webp_path, int $quality): bool {
    try {
        $imagick = new Imagick();
        $imagick->readImage($source_path);

        if ($imagick->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
            $imagick->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        }

        iwc_imagick_apply_orientation($imagick);

        $has_alpha = $mime_type === 'image/png' && $imagick->getImageAlphaChannel();
        if ($has_alpha) {
            $quality = max($quality, IWC_MIN_QUALITY_FOR_ALPHA);
        }

        $imagick->setImageFormat('webp');
        $imagick->setImageCompressionQuality($quality);

        $written = iwc_imagick_write_smallest($imagick, $webp_path, $mime_type === 'image/png');

        $imagick->clear();
        $imagick->destroy();

        return $written;
    } catch (\Throwable $e) {
        // Any ImageMagick failure is treated exactly like a refused
        // conversion: the caller keeps the original untouched.
        return false;
    }
}

/**
 * Bake the EXIF orientation into the pixels and clear the tag.
 *
 * WEBP does not carry orientation the way browsers honour it for JPEG, so an
 * image left relying on the tag displays rotated. Clearing it afterwards
 * matters as much as applying it: a WEBP that is both already-rotated and
 * still tagged gets rotated a second time by anything that reads the tag.
 */
function iwc_imagick_apply_orientation(Imagick $imagick): void {
    if (method_exists($imagick, 'autoOrient')) {
        $imagick->autoOrient();
        return;
    }

    // ImageMagick older than 6.5.9 has no autoOrient(); the five orientations
    // that actually occur in the wild are handled by hand.
    $transparent = new ImagickPixel('none');
    switch ($imagick->getImageOrientation()) {
        case Imagick::ORIENTATION_TOPRIGHT:
            $imagick->flopImage();
            break;
        case Imagick::ORIENTATION_BOTTOMRIGHT:
            $imagick->rotateImage($transparent, 180);
            break;
        case Imagick::ORIENTATION_BOTTOMLEFT:
            $imagick->flipImage();
            break;
        case Imagick::ORIENTATION_RIGHTTOP:
            $imagick->rotateImage($transparent, 90);
            break;
        case Imagick::ORIENTATION_LEFTBOTTOM:
            $imagick->rotateImage($transparent, -90);
            break;
    }
    $imagick->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
}

/**
 * Write the image, keeping whichever of lossy and lossless is smaller.
 *
 * Same reasoning as the GD path: which one wins depends on the picture, not on
 * the format, and nothing about the file says which up front. Restricted to
 * PNG sources by the caller so the doubled encode never lands on JPEGs, where
 * lossless would faithfully preserve compression artefacts at great expense
 * and lose every time.
 */
function iwc_imagick_write_smallest(Imagick $imagick, string $webp_path, bool $allow_lossless): bool {
    if (!$imagick->writeImage($webp_path)) {
        return false;
    }

    /** This filter is shared with the GD path — see iwc_encode_webp(). */
    if (!$allow_lossless || !apply_filters('iwc_try_lossless', true, $imagick->getImageCompressionQuality())) {
        return true;
    }

    $lossy_bytes = @filesize($webp_path);
    $lossless_path = $webp_path . '.lossless.tmp';

    try {
        $imagick->setOption('webp:lossless', 'true');
        $imagick->writeImage($lossless_path);
    } catch (\Throwable $e) {
        @unlink($lossless_path);
        return true; // The lossy encode already succeeded; keep it.
    }

    $lossless_bytes = @filesize($lossless_path);
    if ($lossless_bytes !== false && $lossy_bytes !== false && $lossless_bytes < $lossy_bytes
        && @rename($lossless_path, $webp_path)) {
        return true;
    }

    @unlink($lossless_path);
    return true;
}

/**
 * Encode via GD. The original path, unchanged in behaviour.
 */
function iwc_convert_with_gd(string $source_path, string $mime_type, string $webp_path, int $quality, bool $is_cmyk_jpeg): bool {
    if ($is_cmyk_jpeg) {
        $image = iwc_load_cmyk_jpeg_as_rgb($source_path);
        if ($image !== false) {
            iwc_apply_exif_orientation($image, $source_path);
        }
    } elseif ($mime_type === 'image/jpeg') {
        $image = @imagecreatefromjpeg($source_path);
        if ($image !== false) {
            iwc_apply_exif_orientation($image, $source_path);
        }
    } else {
        $image = @imagecreatefrompng($source_path);
        if ($image !== false) {
            imagepalettetotruecolor($image);
            // No drawing happens between load and encode, so this flag has
            // no visible effect today either way — but `false` is the
            // correct, defensively-safe setting for an exact alpha copy.
            // Leave it false even if someone adds a resize/crop step later;
            // `true` would start alpha-compositing new pixels onto an
            // opaque background and corrupt transparency.
            imagealphablending($image, false);
            imagesavealpha($image, true);

            if (iwc_png_has_alpha($source_path)) {
                $quality = max($quality, IWC_MIN_QUALITY_FOR_ALPHA);
            }
        }
    }

    if ($image === false) {
        return false;
    }

    // Only PNG sources are worth a lossless attempt. A JPEG is already lossy,
    // so re-encoding it losslessly means faithfully preserving compression
    // artefacts at great expense — it loses on size every time.
    $ok = iwc_encode_webp($image, $webp_path, $quality, $mime_type === 'image/png');
    // imagedestroy() is a deprecated no-op as of PHP 8.0 (GD images are
    // garbage-collected automatically) but still does real cleanup on the
    // PHP 7.4 minimum this plugin supports — guard the call so PHP 8+ hosts
    // don't log a deprecation notice for a call that's still correct there.
    if (PHP_VERSION_ID < 80000) {
        imagedestroy($image);
    }

    // Cleanup of a failed encode and the is-it-actually-smaller decision both
    // live in the caller, so the two backends cannot drift apart on them.
    return $ok;
}

/**
 * Encode a loaded GD image to $webp_path, keeping whichever of lossy and
 * lossless comes out smaller.
 *
 * Which one wins depends on the picture, and nothing about the file says
 * which up front. A logo, icon, screenshot or flat graphic — most of what
 * arrives as a PNG on a website — compresses dramatically smaller lossless,
 * frequently smaller than the source PNG itself. A photograph saved as PNG is
 * the opposite, where lossless can be several times larger. So both are
 * encoded and the smaller is kept.
 *
 * For transparent images this is what makes them convertible at all: at the
 * alpha quality floor they routinely encode larger than the PNG they would
 * replace, and get rejected outright by the size guard.
 *
 * Restricted to PNG sources by the caller, so the doubled encode cost never
 * lands on the JPEG uploads that make up the bulk of most libraries.
 *
 * IMG_WEBP_LOSSLESS needs PHP 8.1; on 7.4 and 8.0 this is a plain lossy
 * encode.
 */
function iwc_encode_webp($image, string $webp_path, int $quality, bool $allow_lossless): bool {
    /**
     * Filters whether a lossless encode is attempted alongside the lossy one.
     *
     * @param bool $try_lossless Whether to try lossless. Default true.
     * @param int  $quality      The lossy quality that would otherwise be used.
     */
    $try_lossless = $allow_lossless
        && defined('IMG_WEBP_LOSSLESS')
        && apply_filters('iwc_try_lossless', true, $quality);

    if (!$try_lossless) {
        return (bool) @imagewebp($image, $webp_path, $quality);
    }

    if (!@imagewebp($image, $webp_path, $quality)) {
        return false;
    }
    $lossy_bytes = @filesize($webp_path);

    $lossless_path = $webp_path . '.lossless.tmp';
    if (!@imagewebp($image, $lossless_path, IMG_WEBP_LOSSLESS)) {
        @unlink($lossless_path);
        return true; // The lossy encode already succeeded; keep it.
    }

    $lossless_bytes = @filesize($lossless_path);

    if ($lossless_bytes !== false && $lossy_bytes !== false && $lossless_bytes < $lossy_bytes) {
        if (@rename($lossless_path, $webp_path)) {
            return true;
        }
    }

    @unlink($lossless_path);
    return true;
}

/**
 * Decide whether a freshly-written .webp is actually worth keeping, deleting
 * it and reporting failure if not.
 *
 * WEBP is not unconditionally smaller. Re-encoding an already well-optimised
 * JPEG, or a flat-colour PNG that PNG's own compression handles well, often
 * produces a *larger* file — so converting unconditionally could grow a
 * page's weight while reporting a saving. The caller treats false the same as
 * any other skipped conversion: the original is left exactly as it was.
 *
 * Filterable for sites that want WEBP for consistency regardless of size.
 */
function iwc_accept_webp_output(string $source_path, string $webp_path): bool {
    /**
     * Filters whether a converted WEBP must be smaller than its source to be kept.
     *
     * @param bool   $require_smaller Whether to require a size reduction. Default true.
     * @param string $source_path     Absolute path to the source image.
     * @param string $webp_path       Absolute path to the generated WEBP.
     */
    if (!apply_filters('iwc_require_smaller_output', true, $source_path, $webp_path)) {
        return true;
    }

    $webp_bytes = @filesize($webp_path);
    $source_bytes = @filesize($source_path);

    if ($webp_bytes === false || $webp_bytes === 0) {
        @unlink($webp_path);
        return false;
    }

    // An unreadable source is not evidence the conversion was bad; keep it.
    if ($source_bytes === false || $source_bytes === 0) {
        return true;
    }

    if ($webp_bytes >= $source_bytes) {
        @unlink($webp_path);
        return false;
    }

    return true;
}

/**
 * Rotate/flip a loaded JPEG GD image in place to match its EXIF Orientation
 * tag, so the pixels are correct before encoding (WEBP doesn't reliably
 * carry the orientation tag the way browsers honor it for JPEG). No-op if
 * ext-exif isn't available or the file has no orientation data.
 */
function iwc_apply_exif_orientation(&$image, string $source_path): void {
    if (!function_exists('exif_read_data')) {
        return;
    }

    $exif = @exif_read_data($source_path);
    if (!$exif || empty($exif['Orientation'])) {
        return;
    }

    switch ((int) $exif['Orientation']) {
        case 2:
            imageflip($image, IMG_FLIP_HORIZONTAL);
            break;
        case 3:
            $image = imagerotate($image, 180, 0);
            break;
        case 4:
            imageflip($image, IMG_FLIP_VERTICAL);
            break;
        case 5:
            imageflip($image, IMG_FLIP_VERTICAL);
            $image = imagerotate($image, -90, 0);
            break;
        case 6:
            $image = imagerotate($image, -90, 0);
            break;
        case 7:
            imageflip($image, IMG_FLIP_HORIZONTAL);
            $image = imagerotate($image, -90, 0);
            break;
        case 8:
            $image = imagerotate($image, 90, 0);
            break;
    }
}
