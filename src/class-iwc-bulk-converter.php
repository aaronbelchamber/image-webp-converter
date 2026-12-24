<?php
/**
 * Bulk conversion engine for existing Media Library images.
 *
 * Scans eligible JPG/PNG attachments, buckets them by how (if at all) they
 * are referenced elsewhere in the database, and converts the buckets that
 * are provably safe to touch automatically. Anything referenced from
 * postmeta or options (page builders, widgets, customizer settings) is left
 * untouched and just reported — see class-iwc-admin.php for how that's
 * surfaced.
 *
 * Note on naming: the third bucket is still keyed 'serialized_only' for wire
 * compatibility with the AJAX response and assets/bulk-convert.js, but it no
 * longer means "serialized" — see has_external_reference() for what it
 * actually tests now. Worth renaming end-to-end at the next breaking change.
 *
 * @package Image_WebP_Converter
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/trait-iwc-content-references.php';
require_once __DIR__ . '/trait-iwc-attachment-files.php';

class IWC_Bulk_Converter {

    use IWC_Content_References;
    use IWC_Attachment_Files;

    /** Attachments bucketed per scan request. */
    const SCAN_BATCH_SIZE = 100;

    /** Hard ceiling on the batch size, whatever a caller asks for. */
    const SCAN_BATCH_MAX = 500;

    /**
     * Scan the Media Library for eligible JPG/PNG attachments not yet
     * converted, and bucket each by reference type.
     *
     * @return array{
     *   unreferenced: int[],
     *   plain_content: int[],
     *   serialized_only: int[],
     * }
     */
    public static function scan(): array {
        $buckets = self::empty_buckets();
        $after_id = 0;

        do {
            $batch = self::scan_batch($after_id);
            foreach ($buckets as $key => $_) {
                $buckets[$key] = array_merge($buckets[$key], $batch['buckets'][$key]);
            }
            $after_id = $batch['last_id'];
        } while (!$batch['done']);

        return $buckets;
    }

    private static function empty_buckets(): array {
        return [
            'unreferenced'    => [],
            'plain_content'   => [],
            'serialized_only' => [],
        ];
    }

    /**
     * How many attachments a full scan still has to look at. Used only to
     * show a total alongside scan progress.
     */
    public static function count_eligible(): int {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment'
               AND p.post_mime_type IN ('image/jpeg', 'image/png')
               AND m.meta_id IS NULL",
            '_iwc_converted'
        ));
    }

    /**
     * Bucket one page of attachments, resuming after $after_id.
     *
     * Bucketing costs several unindexed LIKE scans per attachment, so doing
     * the whole library in one request was a guaranteed timeout on anything
     * past a few hundred images — the caller now drives this in pages and
     * keeps its own progress.
     *
     * Paged by ID cursor rather than LIMIT/OFFSET: OFFSET has to walk and
     * discard every preceding row on each page, and the result set shifts
     * underneath it as attachments get marked converted, which silently skips
     * rows. A cursor is stable under both.
     *
     * @return array{buckets: array, last_id: int, scanned: int, done: bool}
     */
    public static function scan_batch(int $after_id = 0, int $limit = self::SCAN_BATCH_SIZE): array {
        global $wpdb;

        $limit = max(1, min(self::SCAN_BATCH_MAX, $limit));

        $attachment_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment'
               AND p.post_mime_type IN ('image/jpeg', 'image/png')
               AND m.meta_id IS NULL
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            '_iwc_converted',
            max(0, $after_id),
            $limit
        ));

        $buckets = self::empty_buckets();
        $last_id = max(0, $after_id);

        foreach ($attachment_ids as $attachment_id) {
            $attachment_id = (int) $attachment_id;
            $buckets[self::determine_bucket($attachment_id)][] = $attachment_id;
            $last_id = max($last_id, $attachment_id);
        }

        $scanned = count($attachment_ids);

        return [
            'buckets' => $buckets,
            'last_id' => $last_id,
            'scanned' => $scanned,
            'done'    => $scanned < $limit,
        ];
    }

    /**
     * Convert a single attachment. $bucket is the caller's hint (from an
     * earlier scan) about which handling to use, but it is never trusted
     * blindly for the destructive 'unreferenced' path — see the re-check
     * right before that branch below. Scan and conversion happen in
     * separate HTTP requests, so content can change in between; trusting a
     * stale or client-supplied bucket for a destructive action would defeat
     * the safety guarantee this whole feature is built on.
     */
    public static function convert_attachment(int $attachment_id, string $bucket, int $quality): array {
        if (get_post_meta($attachment_id, '_iwc_converted', true)) {
            return ['status' => 'skipped', 'message' => __('Already converted', 'image-webp-converter')];
        }

        if (!in_array($bucket, ['unreferenced', 'plain_content'], true)) {
            return ['status' => 'skipped', 'message' => __('Not an eligible bucket', 'image-webp-converter')];
        }

        $mime_type = get_post_mime_type($attachment_id);
        if (!in_array($mime_type, ['image/jpeg', 'image/png'], true)) {
            return ['status' => 'skipped', 'message' => __('Not an eligible image type', 'image-webp-converter')];
        }

        $original_path = get_attached_file($attachment_id);
        if (empty($original_path) || !file_exists($original_path)) {
            return ['status' => 'error', 'message' => __('Original file not found', 'image-webp-converter')];
        }

        $relative_base = self::get_relative_base($attachment_id);
        $log_id = IWC_Logger::log_start($attachment_id, $original_path, $bucket);

        // Read everything that describes the pre-conversion state before any
        // of it is mutated: metadata is regenerated below, and get_attached_file()
        // starts returning the .webp path, so neither can be recovered later.
        $old_metadata = wp_get_attachment_metadata($attachment_id);
        $old_metadata = is_array($old_metadata) ? $old_metadata : [];
        $old_files = self::collect_attachment_files($attachment_id, $original_path, $old_metadata);
        $old_files_json = wp_json_encode($old_files);
        $bytes_before = self::total_size($old_files);

        $webp_path = iwc_resolve_webp_target_path($original_path);
        if (!iwc_convert_image_file_to_webp($original_path, $mime_type, $webp_path, $quality)) {
            IWC_Logger::log_result($log_id, ['status' => 'error', 'message' => __('Conversion failed or was skipped by a safety guard', 'image-webp-converter')]);
            return ['status' => 'error', 'message' => __('Conversion failed or was skipped by a safety guard', 'image-webp-converter')];
        }

        update_attached_file($attachment_id, $webp_path);
        wp_update_post(['ID' => $attachment_id, 'post_mime_type' => 'image/webp']);

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $metadata = wp_generate_attachment_metadata($attachment_id, $webp_path);

        // Regenerating against a WEBP produces no image_meta — WEBP can't
        // carry the EXIF/IPTC WordPress reads, and the JPEG that could is
        // about to be moved aside. Carry the existing record forward so the
        // camera data, credit and copyright already stored for this
        // attachment survive the conversion.
        if (is_array($metadata) && empty($metadata['image_meta']) && !empty($old_metadata['image_meta'])) {
            $metadata['image_meta'] = $old_metadata['image_meta'];
        }

        wp_update_attachment_metadata($attachment_id, $metadata);

        $new_metadata = is_array($metadata) ? $metadata : [];
        $bytes_after = self::total_size(
            self::collect_attachment_files($attachment_id, $webp_path, $new_metadata)
        );
        update_post_meta($attachment_id, '_iwc_converted', current_time('mysql'));

        // Re-verify "unreferenced" right now, at the moment of the
        // destructive action, rather than trusting the bucket the caller
        // passed in — it reflects a scan that may be stale by the time this
        // batch actually runs. If anything has since referenced this file,
        // fall through to the safer plain_content handling below instead of
        // moving the original out from under it.
        // "Nothing references this" is only as trustworthy as the places the
        // scan can look. When a plugin is present that keeps image URLs in its
        // own tables — TranslatePress, WPML, Slider Revolution, MailPoet — the
        // scan is blind to them, so the destructive branch is withheld and the
        // originals are kept for review instead. See IWC_Compat.
        $is_still_unreferenced = $bucket === 'unreferenced'
            && !IWC_Compat::has_custom_table_risk()
            && !self::has_external_reference($relative_base)
            && !self::has_plain_content_reference($relative_base);

        if ($is_still_unreferenced) {
            $moved_to = self::move_files_to_holding_folder($old_files);
            update_post_meta($attachment_id, '_iwc_backup_path', $moved_to);
            IWC_Logger::log_result($log_id, [
                'status'         => 'trashed',
                'new_path'       => $webp_path,
                'bytes_after'    => $bytes_after,
                'old_files_json' => $old_files_json,
            ]);
            return ['status' => 'trashed', 'bytes_saved' => max(0, $bytes_before - $bytes_after)];
        }

        // plain_content bucket: rewrite every size's URL in referencing posts,
        // but leave the original files in place until manually reviewed.
        $referencing_posts = self::find_referencing_posts($relative_base);
        $url_map = self::build_url_map(
            self::build_path_map($original_path, $webp_path, $old_metadata, $new_metadata)
        );

        $updated = [];
        $unresolved = [];
        foreach ($referencing_posts as $post) {
            $post_obj = get_post($post['ID']);
            if (!$post_obj) {
                continue;
            }
            $new_content = $url_map === []
                ? $post_obj->post_content
                : str_replace(array_keys($url_map), array_values($url_map), $post_obj->post_content);

            if ($new_content === $post_obj->post_content) {
                // Matched the reference scan but nothing was rewritable — the
                // reference is in a form this pass can't express (a relative
                // path, an encoded URL, a CDN host), or path_to_url() couldn't
                // resolve the uploads directory at all.
                $unresolved[] = ['post_id' => (int) $post['ID'], 'post_title' => $post['post_title']];
                continue;
            }

            $result = wp_update_post(['ID' => $post['ID'], 'post_content' => $new_content], true);
            if (!is_wp_error($result) && $result > 0) {
                $updated[] = ['post_id' => (int) $post['ID'], 'post_title' => $post['post_title']];
            } else {
                $unresolved[] = ['post_id' => (int) $post['ID'], 'post_title' => $post['post_title']];
            }
        }

        // Only offer the originals for cleanup when every reference we found
        // was actually rewritten. A post that matched the scan but came back
        // unchanged is a signal something wasn't understood — moving its
        // originals would break it, and the Cleanup Review screen rendered
        // that case identically to a genuine no-op, so the user had no way to
        // tell. 'references_failed' rows are reported, never finalised.
        $status = $unresolved === [] ? 'pending_cleanup' : 'references_failed';

        IWC_Logger::log_result($log_id, [
            'status'             => $status,
            'new_path'           => $webp_path,
            'bytes_after'        => $bytes_after,
            'references_updated' => wp_json_encode($updated),
            'message'            => $unresolved === []
                ? ''
                : wp_json_encode($unresolved),
            'old_files_json'     => $old_files_json,
        ]);

        return [
            'status'             => $status,
            'references_updated' => count($updated),
            'references_failed'  => count($unresolved),
        ];
    }

    /**
     * Move the original files for a 'pending_cleanup' log row into the
     * holding folder now, and mark it 'trashed'. Used by the Cleanup Review
     * screen's "Move Selected to Trash" action.
     */
    public static function finalize_cleanup(int $log_id): bool {
        $rows = IWC_Logger::get_by_ids([$log_id]);
        if (empty($rows)) {
            return false;
        }
        $row = $rows[0];
        if ($row->status !== 'pending_cleanup') {
            return false;
        }

        $old_files = json_decode((string) $row->old_files_json, true);
        if (!is_array($old_files)) {
            $old_files = [$row->original_path];
        }

        $moved_to = self::move_files_to_holding_folder($old_files);
        update_post_meta((int) $row->attachment_id, '_iwc_backup_path', $moved_to);
        IWC_Logger::log_result($log_id, ['status' => 'trashed']);

        return true;
    }
}
