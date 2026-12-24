<?php
/**
 * Paths, URLs and files of one attachment, for IWC_Bulk_Converter.
 *
 * @package Image_WebP_Converter
 */

if (!defined('ABSPATH')) {
    exit;
}

trait IWC_Attachment_Files {

    /**
     * Absolute path -> public URL, or '' when the path isn't inside the
     * uploads directory.
     *
     * Separators are normalised on both sides before comparing: get_attached_file()
     * and wp_get_upload_dir()['basedir'] don't always agree on slash direction
     * (Windows hosts, sites setting the UPLOADS constant, symlinked uploads).
     * The previous str_replace() approach silently returned the untouched
     * filesystem path when they disagreed, so every later str_replace() against
     * post content matched nothing while still reporting success — the originals
     * then got moved out from under content still pointing at them.
     *
     * Returning '' rather than a best guess is deliberate: callers treat it as
     * "this reference cannot be rewritten" and refuse the destructive step.
     */
    private static function path_to_url(string $path): string {
        $upload_dir = wp_get_upload_dir();
        $basedir = wp_normalize_path($upload_dir['basedir']);
        $normalized = wp_normalize_path($path);

        if ($basedir === '' || strpos($normalized, trailingslashit($basedir)) !== 0) {
            return '';
        }

        return trailingslashit($upload_dir['baseurl']) . ltrim(substr($normalized, strlen($basedir)), '/');
    }

    /**
     * Map every old file belonging to this attachment to the file that
     * replaces it, so content references to *any* size can be rewritten —
     * not just the full-size one.
     *
     * This matters because get_relative_base() deliberately searches without
     * an extension, so a post embedding "photo-300x200.jpg" counts as a
     * reference. Rewriting only the full-size URL left those posts matched
     * but untouched, and the thumbnail was then moved to the holding folder
     * anyway — a broken image with a "converted successfully" log row.
     *
     * Old sizes with no regenerated counterpart (and the pre-scaled
     * original_image, which never has one) fall back to the new full-size
     * file: a larger-than-ideal image still renders, a moved one does not.
     */
    private static function build_path_map(
        string $original_path,
        string $webp_path,
        array $old_metadata,
        array $new_metadata
    ): array {
        $map = [$original_path => $webp_path];
        $old_dir = trailingslashit(dirname($original_path));
        $new_dir = trailingslashit(dirname($webp_path));

        if (!empty($old_metadata['original_image'])) {
            $map[$old_dir . $old_metadata['original_image']] = $webp_path;
        }

        $new_sizes = isset($new_metadata['sizes']) && is_array($new_metadata['sizes'])
            ? $new_metadata['sizes']
            : [];
        $old_sizes = isset($old_metadata['sizes']) && is_array($old_metadata['sizes'])
            ? $old_metadata['sizes']
            : [];

        foreach ($old_sizes as $size_name => $size) {
            if (empty($size['file'])) {
                continue;
            }
            $map[$old_dir . $size['file']] = !empty($new_sizes[$size_name]['file'])
                ? $new_dir . $new_sizes[$size_name]['file']
                : $webp_path;
        }

        return $map;
    }

    /**
     * The path map expressed as old URL => new URL, longest old URL first so
     * a shorter URL that happens to be a substring of a longer one can never
     * corrupt it. Pairs whose old path isn't resolvable to a URL are dropped
     * — see path_to_url().
     */
    private static function build_url_map(array $path_map): array {
        $url_map = [];
        foreach ($path_map as $old_path => $new_path) {
            $old_url = self::path_to_url($old_path);
            $new_url = self::path_to_url($new_path);
            if ($old_url === '' || $new_url === '' || $old_url === $new_url) {
                continue;
            }
            $url_map[$old_url] = $new_url;

            // Block markup carries its attributes as JSON in the delimiter
            // comment -- <!-- wp:cover {"url":"https:\/\/..."} --> -- where
            // json_encode() has escaped every slash. A Cover block's
            // background URL lives only there, so without this pass it was
            // found by the reference scan and then left untouched.
            $old_escaped = str_replace('/', '\/', $old_url);
            if ($old_escaped !== $old_url) {
                $url_map[$old_escaped] = str_replace('/', '\/', $new_url);
            }
        }

        uksort($url_map, static function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });

        return $url_map;
    }

    /**
     * Every physical file belonging to this attachment (full-size + every
     * existing intermediate thumbnail), read before metadata regeneration
     * overwrites the size list.
     */
    private static function collect_attachment_files(int $attachment_id, string $original_path, ?array $metadata = null): array {
        $files = [$original_path];
        if ($metadata === null) {
            $metadata = wp_get_attachment_metadata($attachment_id);
        }
        if (!is_array($metadata)) {
            return $files;
        }
        $dir = trailingslashit(dirname($original_path));

        // WordPress 5.3+ downscales large uploads and keeps the untouched
        // full-resolution file as original_image, with get_attached_file()
        // pointing at the -scaled version. Missing it left the single largest
        // file on disk behind forever, uncounted in the space-saved figure.
        if (!empty($metadata['original_image'])) {
            $files[] = $dir . $metadata['original_image'];
        }

        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size) {
                if (!empty($size['file'])) {
                    $files[] = $dir . $size['file'];
                }
            }
        }

        return array_values(array_unique($files));
    }

    /** Total bytes on disk for a set of files, skipping any that are gone. */
    private static function total_size(array $files): int {
        $total = 0;
        foreach ($files as $file) {
            $size = @filesize($file);
            if ($size !== false) {
                $total += (int) $size;
            }
        }
        return $total;
    }

    /**
     * Move a set of files into wp-content/uploads/iwc-trash/{Y}/{m}/..,
     * mirroring their original relative path. Returns the destination
     * directory used.
     */
    private static function move_files_to_holding_folder(array $files): string {
        $upload_dir = wp_get_upload_dir();
        $basedir = wp_normalize_path($upload_dir['basedir'] ?? '');
        if ($basedir === '') {
            return '';
        }
        $holding_root = trailingslashit($basedir) . 'iwc-trash';

        if (!file_exists(trailingslashit($holding_root) . 'index.php')) {
            wp_mkdir_p($holding_root);
            @file_put_contents(trailingslashit($holding_root) . 'index.php', "<?php\n// Silence is golden.\n");
        }

        // The holding folder mirrors the uploads path, so without this the
        // originals stay publicly fetchable at a guessable URL — the index.php
        // above only stops directory listing. Apache only; nginx hosts need
        // the equivalent location block, which the readme documents.
        if (!file_exists(trailingslashit($holding_root) . '.htaccess')) {
            @file_put_contents(
                trailingslashit($holding_root) . '.htaccess',
                "# Originals kept for review — not for public serving.\n"
                . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
            );
        }

        $destination_dir = '';
        foreach ($files as $file) {
            if (!file_exists($file)) {
                continue;
            }
            $normalized_file = wp_normalize_path($file);
            if (strpos($normalized_file, trailingslashit($basedir)) === 0) {
                $relative = ltrim(substr($normalized_file, strlen($basedir)), '/\\');
            } else {
                $relative = basename($normalized_file);
            }
            $destination = trailingslashit($holding_root) . $relative;
            $destination_dir = dirname($destination);
            wp_mkdir_p($destination_dir);

            if (!@rename($file, $destination)) {
                if (@copy($file, $destination)) {
                    @unlink($file);
                }
            }
        }

        // Fall back to the holding root when nothing was actually moved (every
        // file already gone), so _iwc_backup_path still points somewhere real
        // rather than being stored as an empty string.
        return $destination_dir !== '' ? $destination_dir : $holding_root;
    }
}
