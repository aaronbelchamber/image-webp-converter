<?php
/**
 * How an attachment is referenced elsewhere in the database, for IWC_Bulk_Converter.
 *
 * @package Image_WebP_Converter
 */

if (!defined('ABSPATH')) {
    exit;
}

trait IWC_Content_References {

    /**
     * Determine which bucket an attachment belongs in based on a read-only
     * search for its file across post_content, postmeta and options.
     */
    private static function determine_bucket(int $attachment_id): string {
        $relative_base = self::get_relative_base($attachment_id);
        if ($relative_base === '') {
            // Couldn't resolve a path to search for — safest is to treat as
            // referenced-unknown rather than risk a false "unreferenced".
            return 'serialized_only';
        }

        if (self::has_external_reference($relative_base)) {
            return 'serialized_only';
        }

        if (self::has_plain_content_reference($relative_base)) {
            return 'plain_content';
        }

        return 'unreferenced';
    }

    /**
     * The uploads-relative path without extension, e.g. "2024/05/photo" —
     * deliberately broad so it also catches references to intermediate
     * thumbnail sizes ("2024/05/photo-300x200.jpg"), not just the full-size
     * file, without needing to enumerate every registered size.
     */
    private static function get_relative_base(int $attachment_id): string {
        $file = get_post_meta($attachment_id, '_wp_attached_file', true);
        if (empty($file)) {
            return '';
        }
        return preg_replace('/\.(jpe?g|png)$/i', '', $file);
    }

    private static function has_plain_content_reference(string $relative_base): bool {
        global $wpdb;

        $patterns = self::reference_like_patterns($relative_base);
        $clause = implode(' OR ', array_fill(0, count($patterns), 'post_content LIKE %s'));

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->posts}
             WHERE post_status != 'trash'
               AND post_type NOT IN ('revision', 'attachment')
               AND ($clause)
             LIMIT 1",
            $patterns
        ));
    }

    /**
     * Whether this file is referenced anywhere outside post_content — i.e.
     * from postmeta or options, where this plugin has no safe way to rewrite
     * the reference. A match here means "hands off": the attachment is
     * reported, never converted.
     *
     * Deliberately encoding-agnostic. An earlier version of this check only
     * counted a match when is_serialized() was also true, which made it blind
     * to every page builder that stores its layout as JSON rather than a PHP
     * serialized array — Elementor (_elementor_data), Bricks, Oxygen,
     * Breakdance. Those builders also keep post_content empty, so their
     * images fell through to 'unreferenced' and had their originals moved to
     * the holding folder, breaking the page. The format a reference is stored
     * in tells us nothing about whether moving the file breaks something; the
     * only question that matters is whether the path appears at all.
     *
     * Two exclusions, both about not matching our own bookkeeping:
     *
     * - Meta owned by an attachment is skipped. Every image carries a
     *   serialized _wp_attachment_metadata containing its own path, so
     *   without this every attachment matches itself and nothing is ever
     *   eligible. Excluding all attachment-owned meta (not just this
     *   attachment's) also avoids a sibling false-positive: the base is
     *   extension-stripped, so "2024/05/photo" matches photo-2.jpg's metadata
     *   too. Page builders never store layouts on attachment posts.
     * - Transients are skipped: regenerable caches, not references.
     *
     * Orphaned meta (post_id pointing at a row that no longer exists) counts
     * as a reference — leftover builder data is exactly the case worth being
     * conservative about.
     *
     * No row limit on what's examined, but LIMIT 1 lets the query stop at the
     * first hit instead of hauling every matching blob into PHP.
     */
    private static function has_external_reference(string $relative_base): bool {
        global $wpdb;

        $patterns = self::reference_like_patterns($relative_base);
        $meta_clause = implode(' OR ', array_fill(0, count($patterns), 'm.meta_value LIKE %s'));
        $option_clause = implode(' OR ', array_fill(0, count($patterns), 'option_value LIKE %s'));

        $in_postmeta = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} m
             LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE ($meta_clause)
               AND (p.ID IS NULL OR p.post_type <> 'attachment')
             LIMIT 1",
            $patterns
        ));
        if ($in_postmeta) {
            return true;
        }

        $in_options = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->options}
             WHERE ($option_clause)
               AND substr(option_name, 1, 11) <> '_transient_'
               AND substr(option_name, 1, 16) <> '_site_transient_'
             LIMIT 1",
            $patterns
        ));

        return (bool) $in_options;
    }

    /**
     * LIKE patterns to search a stored value for this file, covering the ways
     * a path is actually written to the database.
     *
     * json_encode() escapes forward slashes by default, so a builder storing
     * its layout as JSON writes "2024\/05\/photo.jpg", not "2024/05/photo.jpg"
     * — and Elementor, Bricks, Oxygen and Breakdance all go through
     * wp_json_encode(), which does not pass JSON_UNESCAPED_SLASHES. Searching
     * only the plain form silently misses every one of them, which is the
     * same blind spot that made these images look unreferenced in the first
     * place.
     *
     * Both patterns go into a single query rather than two: it's one table
     * scan either way, and the extra comparison per row costs nothing next to
     * the scan itself.
     *
     * @return string[]
     */
    private static function reference_like_patterns(string $relative_base): array {
        global $wpdb;

        $patterns = ['%' . $wpdb->esc_like($relative_base) . '%'];

        $json_escaped = str_replace('/', '\/', $relative_base);
        if ($json_escaped !== $relative_base) {
            $patterns[] = '%' . $wpdb->esc_like($json_escaped) . '%';
        }

        return $patterns;
    }

    /**
     * Referencing posts for an attachment (used to populate the log's
     * references_updated field and the Cleanup Review screen).
     */
    private static function find_referencing_posts(string $relative_base): array {
        global $wpdb;

        // Must use the same patterns has_plain_content_reference() does: if
        // one finds a post the other doesn't, an attachment gets bucketed as
        // rewritable and then has nothing rewritten.
        $patterns = self::reference_like_patterns($relative_base);
        $clause = implode(' OR ', array_fill(0, count($patterns), 'post_content LIKE %s'));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title FROM {$wpdb->posts}
             WHERE post_status != 'trash'
               AND post_type NOT IN ('revision', 'attachment')
               AND ($clause)",
            $patterns
        ), ARRAY_A);
        return $rows ?: [];
    }
}
