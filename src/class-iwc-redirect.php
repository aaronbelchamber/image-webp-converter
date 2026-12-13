<?php
/**
 * Self-healing 404s for replace mode: an old .jpg/.png URL that a bulk
 * conversion could not find and rewrite every reference to.
 *
 * The conversion log already records, per attachment, every file that
 * existed before conversion (old_files_json) and the WebP that replaced the
 * full-size original (new_path). A 404 for one of those old files is
 * redirected to new_path — the same "point everything at the new full-size
 * file" fallback build_path_map() already uses in IWC_Bulk_Converter for
 * thumbnails with no exact regenerated counterpart, so a redirected
 * thumbnail request can render larger than the original size rather than
 * not render at all.
 *
 * Nothing here is a substitute for the reference scan; it is a safety net
 * for what the scan cannot reach — CDN caches, external links, hardcoded
 * theme CSS. A 404 with no match is logged rather than silently swallowed,
 * so those cases stay visible instead of disappearing into the server log.
 *
 * @package Image_WebP_Converter
 */

if (!defined('ABSPATH')) {
    exit;
}

class IWC_Redirect {

    public static function register(): void {
        add_action('template_redirect', [__CLASS__, 'maybe_redirect']);
    }

    /** Opt-in, and only meaningful in replace mode — sidecar mode never moves a URL. */
    public static function is_active(): bool {
        return IWC_Sidecar::mode() === IWC_Sidecar::MODE_REPLACE
            && (bool) get_option(IWC_OPTION_REDIRECT_MAP, false);
    }

    public static function maybe_redirect(): void {
        if (!self::is_active() || !is_404()) {
            return;
        }

        $path = self::requested_path();
        if ($path === '' || !preg_match('/\.(jpe?g|png)$/i', $path)) {
            return;
        }

        $target = self::find_redirect_target($path);
        if ($target !== '') {
            wp_safe_redirect($target, 301);
            exit;
        }

        IWC_Logger::log_miss(self::current_url());
    }

    /**
     * The current request's path translated into an uploads-relative
     * filesystem path, or '' for anything outside the uploads directory —
     * mirrors IWC_Sidecar::url_to_path()'s scope-narrowing for the same
     * reason: guessing a path outside uploads risks matching an unrelated
     * file.
     */
    private static function requested_path(): string {
        $upload_dir = wp_get_upload_dir();
        $basedir = wp_normalize_path($upload_dir['basedir'] ?? '');
        $baseurl = $upload_dir['baseurl'] ?? '';
        if ($basedir === '' || $baseurl === '') {
            return '';
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $request_path = parse_url($request_uri, PHP_URL_PATH);
        if (!is_string($request_path) || $request_path === '') {
            return '';
        }

        $upload_path = parse_url($baseurl, PHP_URL_PATH);
        if (!is_string($upload_path) || $upload_path === '') {
            return '';
        }
        $upload_path = trailingslashit($upload_path);

        if (strpos($request_path, $upload_path) !== 0) {
            return '';
        }

        return wp_normalize_path(trailingslashit($basedir) . substr($request_path, strlen($upload_path)));
    }

    /**
     * The conversion-log row whose original_path or old_files_json contains
     * $path, if any, translated to the URL of the file that replaced it.
     * Only 'trashed' rows are eligible: that is the only status under which
     * IWC_Bulk_Converter actually moves the old files aside (via
     * move_files_to_holding_folder(), either at conversion time or later
     * through the Cleanup Review screen's finalize_cleanup()). A
     * 'pending_cleanup' or 'references_failed' row's old files are still
     * sitting exactly where they were, so no 404 can happen for them yet.
     */
    private static function find_redirect_target(string $path): string {
        global $wpdb;
        $table = $wpdb->prefix . 'iwc_conversion_log';
        $normalized_path = wp_normalize_path($path);
        $windows_path = str_replace('/', '\\', $normalized_path);

        // Fast path: direct match on original_path (trying raw, normalized, and windows slash variations).
        $direct_target = $wpdb->get_var($wpdb->prepare(
            "SELECT new_path FROM $table
             WHERE (original_path = %s OR original_path = %s OR original_path = %s)
               AND status = 'trashed'
               AND new_path IS NOT NULL
             ORDER BY completed_at DESC
             LIMIT 1",
            $path,
            $normalized_path,
            $windows_path
        ));

        if ($direct_target) {
            return self::path_to_url((string) $direct_target);
        }

        // Secondary path: intermediate sizes/thumbnails whose paths are inside old_files_json.
        // Pre-filter with a targeted SQL LIKE on filename to avoid an unindexed full table scan.
        $filename = basename($normalized_path);
        if ($filename !== '') {
            $like_pattern = '%' . $wpdb->esc_like($filename) . '%';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT old_files_json, new_path FROM $table
                 WHERE old_files_json LIKE %s
                   AND status = 'trashed'
                   AND new_path IS NOT NULL
                 ORDER BY completed_at DESC
                 LIMIT 5",
                $like_pattern
            ));

            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $old_files = json_decode((string) $row->old_files_json, true);
                    if (!is_array($old_files)) {
                        continue;
                    }
                    foreach ($old_files as $old_file) {
                        if (wp_normalize_path($old_file) === $normalized_path) {
                            return self::path_to_url((string) $row->new_path);
                        }
                    }
                }
            }
        }

        return '';
    }

    /** Filesystem path -> public URL, for uploads only. '' when unresolvable. */
    private static function path_to_url(string $path): string {
        $upload_dir = wp_get_upload_dir();
        $basedir = wp_normalize_path($upload_dir['basedir'] ?? '');
        $normalized = wp_normalize_path($path);

        if ($basedir === '' || strpos($normalized, trailingslashit($basedir)) !== 0) {
            return '';
        }

        return trailingslashit($upload_dir['baseurl']) . ltrim(substr($normalized, strlen($basedir)), '/');
    }

    private static function current_url(): string {
        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        return home_url(wp_unslash($request_uri));
    }
}
