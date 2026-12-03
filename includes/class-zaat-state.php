<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The record of each image (meta _zaat_state, internal: not in REST) and
 * the counts of the summary cards. The alternative text itself stays in
 * WordPress' own _wp_attachment_image_alt, so it remains when the plugin is
 * turned off or deleted.
 *
 * _zaat_state: status (ai / confirmed / decorative / failed / unsupported), alt (the text
 * the AI wrote), model, at (UTC), prev_alt (only while "Undo" is possible),
 * input_tokens, output_tokens, visible_text, error.
 */
final class ZAAT_State {

    const META      = '_zaat_state';
    const ALT       = '_wp_attachment_image_alt';
    const COUNTS    = 'zaat_counts';
    /** The images whose lock (zaat_lock_<ID>) is held right now, so that uninstall can remove a lock left by a stopped request. */
    const LOCKS     = 'zaat_locked_ids';
    const LOCKS_MAX = 200;

    /** True while this plugin writes the alternative text (not the owner). */
    private static $writing = false;

    /** Add the image to LOCKS (at most LOCKS_MAX, the newest kept) or take it out. */
    private static function remember_lock($id, $held) {
        $ids = array_values(array_diff(array_map('intval', (array) get_option(self::LOCKS, [])), [(int) $id]));
        if ($held) {
            $ids[] = (int) $id;
            $ids   = array_slice($ids, -self::LOCKS_MAX);
        }
        if ($ids) {
            update_option(self::LOCKS, $ids, false);
        } else {
            delete_option(self::LOCKS);
        }
    }

    public static function init() {
        add_action('updated_post_meta', [__CLASS__, 'alt_changed'], 10, 4);
        add_action('added_post_meta', [__CLASS__, 'alt_changed'], 10, 4);
        add_action('deleted_post_meta', [__CLASS__, 'meta_deleted'], 10, 4);
        add_action('updated_post_meta', [__CLASS__, 'sizes_changed'], 10, 3);
        add_action('added_post_meta', [__CLASS__, 'sizes_changed'], 10, 3);
        add_action('add_attachment', [__CLASS__, 'flush']);
        add_action('delete_attachment', [__CLASS__, 'flush']);
        add_action('edit_attachment', [__CLASS__, 'flush']);
        add_action('trashed_post', [__CLASS__, 'flush']);
        add_action('untrashed_post', [__CLASS__, 'flush']);
    }

    /** An image attachment of the media library (for the routes that change one). */
    public static function is_image_attachment($id) {
        return 'attachment' === get_post_type($id) && self::is_image($id);
    }

    /**
     * Whether the current user may work on this image: read it (an image attached to a private post
     * needs the right to read that post) and edit it. The lists of the screens and the routes that
     * show or change one image use this.
     */
    public static function can_work_on($id) {
        $id = (int) $id;
        return $id > 0 && current_user_can('read_post', $id) && current_user_can('edit_post', $id);
    }

    /** Any image of the media library (SVG too: it is shown and counted, but not sent). */
    public static function is_image($id) {
        return 0 === strpos((string) get_post_mime_type($id), 'image/');
    }

    public static function get($id) {
        $s = get_post_meta($id, self::META, true);
        return is_array($s) ? $s : [];
    }

    public static function status($id) {
        $s = self::get($id);
        return isset($s['status']) ? (string) $s['status'] : '';
    }

    private static function put($id, $state) {
        self::$writing = true;
        update_post_meta($id, self::META, $state);
        self::$writing = false;
        self::flush();
    }

    private static function write_alt($id, $alt) {
        self::$writing = true;
        update_post_meta($id, self::ALT, wp_slash($alt));
        self::$writing = false;
    }

    public static function alt($id) {
        return (string) get_post_meta($id, self::ALT, true);
    }

    /** has / missing / ai / decorative — for the column and the screens. */
    public static function display($id) {
        $alt = trim(self::alt($id));
        $st  = self::status($id);
        if ('' === $alt) {
            return 'decorative' === $st ? 'decorative' : 'missing';
        }
        return 'ai' === $st ? 'ai' : 'has';
    }

    /** The context sent with the image (the current alternative text is never part of it). */
    public static function context($id, $use) {
        $file = get_attached_file($id);
        $ctx  = ['filename' => ZAAT_Prompt::readable_filename($file ? $file : get_the_title($id))];
        if (!$use) {
            return $ctx;
        }
        $post = get_post($id);
        if ($post) {
            $ctx['title']       = $post->post_title;
            $ctx['caption']     = $post->post_excerpt;
            $ctx['description'] = $post->post_content;
            if ($post->post_parent) {
                $parent = get_post($post->post_parent);
                if ($parent && ('publish' === $parent->post_status || current_user_can('read_post', $parent->ID))) {
                    $ctx['page_title'] = $parent->post_title;
                }
            }
        }
        // The default title of an upload is the file name: no need to send it twice.
        if (isset($ctx['title']) && ZAAT_Prompt::readable_filename($ctx['title']) === $ctx['filename']) {
            unset($ctx['title']);
        }
        return $ctx;
    }

    /**
     * Describe one image and write the result.
     *
     * @param int    $id
     * @param bool   $force Replace an existing alternative text.
     * @param string $apply 'both' (media library) or 'attribute' (only returned, for the image block).
     * @return array|WP_Error
     */
    public static function generate($id, $force = false, $apply = 'both') {
        $id = (int) $id;
        if (!self::is_image($id)) {
            return new WP_Error('zaat_not_image', __('This is not an image of the media library.', 'zaone-ai-alt-text'), ['status' => 404]);
        }
        $before = self::alt($id);
        if ('both' === $apply && !$force && '' !== trim($before)) {
            return self::exists_error();
        }
        if (!ZAAT_Image::supported($id)) {
            if ('both' === $apply && '' === trim($before)) {
                self::mark_unsupported($id);
            }
            return new WP_Error('zaat_unsupported', __('This file type is not supported. Only JPEG, PNG, GIF and WebP images can be described.', 'zaone-ai-alt-text'), ['status' => 422]);
        }
        // One request per image at a time (two tabs, the uploader and the scheduled event).
        $lock = 'zaat_lock_' . $id;
        if (!add_option($lock, time(), '', false)) {
            $since = (int) get_option($lock);
            if ($since > time() - 90) {
                return new WP_Error('zaat_busy_item', __('This image is being written right now. Wait a moment; it appears here when it is done.', 'zaone-ai-alt-text'), ['status' => 409]);
            }
            update_option($lock, time(), false); // Left over (older than 90 seconds): take it over.
        }
        self::remember_lock($id, true);
        try {
            $r = ZAAT_Client::describe($id);
            if (!is_wp_error($r) && 'both' === $apply && !$force) {
                // Somebody wrote a text while the answer was on its way: keep theirs.
                wp_cache_delete($id, 'post_meta');
                if ('' !== trim(self::alt($id))) {
                    return self::exists_error();
                }
            }
        } finally {
            delete_option($lock);
            self::remember_lock($id, false);
        }
        if (is_wp_error($r)) {
            $data = $r->get_error_data();
            if ('zaat_unsupported' === $r->get_error_code() && 'both' === $apply && '' === trim($before)) {
                self::mark_unsupported($id);
            } elseif ('both' === $apply && '' === trim($before) && empty($data['retry']) && empty($data['stop']) && in_array(self::status($id), ['', 'failed'], true)) {
                // Remember the failure of an image without text (for the list); never overwrite a good record.
                self::put($id, ['status' => 'failed', 'error' => substr($r->get_error_code(), 5), 'at' => gmdate('c')]);
            }
            return $r;
        }
        $s          = ZAAT_Settings::get();
        $decorative = (bool) $r['decorative'];
        // Decorative: empty by default; "Still write a short description" keeps the model's text.
        $alt    = $decorative && 'empty' === $s['decorative'] ? '' : $r['alt'];
        $status = '' === $alt ? 'decorative' : 'ai';
        $out = [
            'alt'          => $alt,
            'decorative'   => $decorative,
            'visible_text' => $r['visible_text'],
            'status'       => $status,
            'prev_alt'     => $before,
            'usage'        => $r['usage'],
        ];
        if ('both' !== $apply) {
            $out['status'] = '';
            return $out;
        }
        $old = self::get($id);
        // Regenerating an unconfirmed text: "Undo" still goes back to the text before the AI.
        $prev = ('ai' === self::display($id) || 'decorative' === self::display($id)) && isset($old['prev_alt']) ? (string) $old['prev_alt'] : $before;
        self::write_alt($id, $alt);
        self::put($id, [
            'status'        => $status,
            'alt'           => $alt,
            'model'         => $r['model'],
            'at'            => gmdate('c'),
            'prev_alt'      => $prev,
            'input_tokens'  => (int) $r['usage']['input'],
            'output_tokens' => (int) $r['usage']['output'],
            'visible_text'  => $r['visible_text'],
        ]);
        $out['prev_alt'] = $prev;
        return $out;
    }

    private static function exists_error() {
        return new WP_Error('zaat_exists', __('This image already has alternative text. To replace it, use "Regenerate with AI" on the image.', 'zaone-ai-alt-text'), ['status' => 409]);
    }

    /** A type the AI cannot read (SVG, AVIF without a JPEG size ...): left out of the queue from now on. */
    public static function mark_unsupported($id) {
        if (in_array(self::status($id), ['', 'failed'], true)) {
            self::put($id, ['status' => 'unsupported', 'error' => 'unsupported', 'at' => gmdate('c')]);
        }
    }

    /** New sizes (regenerated thumbnails): an image marked unsupported that now has a size the AI reads goes back to the queue. */
    public static function sizes_changed($meta_id, $id, $key) {
        if ('_wp_attachment_metadata' !== $key || 'unsupported' !== self::status($id) || !ZAAT_Image::supported($id)) {
            return;
        }
        delete_post_meta($id, self::META);
        self::flush();
    }

    /** Back to the text before the AI (one step). */
    public static function undo($id) {
        $s = self::get($id);
        if (!isset($s['prev_alt'])) {
            return new WP_Error('zaat_no_undo', __('There is nothing to undo for this image.', 'zaone-ai-alt-text'), ['status' => 409]);
        }
        $prev = (string) $s['prev_alt'];
        self::write_alt($id, $prev);
        if ('' === trim($prev)) {
            self::$writing = true;
            delete_post_meta($id, self::META);
            self::$writing = false;
            self::flush();
        } else {
            unset($s['prev_alt']);
            $s['status'] = 'confirmed';
            $s['at']     = gmdate('c');
            self::put($id, $s);
        }
        return ['alt' => $prev, 'status' => self::display($id)];
    }

    public static function confirm($id) {
        $s = self::get($id);
        if ('' === trim(self::alt($id))) {
            return new WP_Error('zaat_empty', __('This image has no alternative text to confirm. Write one, or mark it as decorative.', 'zaone-ai-alt-text'), ['status' => 409]);
        }
        $s['status'] = 'confirmed';
        $s['at']     = gmdate('c');
        unset($s['prev_alt']); // Checked by the owner: "Undo" would throw their decision away.
        self::put($id, $s);
        return ['alt' => self::alt($id), 'status' => self::display($id)];
    }

    public static function decorative($id) {
        $s      = self::get($id);
        $before = self::alt($id);
        if (!(in_array(self::display($id), ['ai', 'decorative'], true) && isset($s['prev_alt']))) {
            $s['prev_alt'] = $before;
        }
        $s['status'] = 'decorative';
        $s['alt']    = '';
        $s['at']     = gmdate('c');
        unset($s['error']);
        self::write_alt($id, '');
        self::put($id, $s);
        return ['alt' => '', 'status' => 'decorative', 'prev_alt' => (string) $s['prev_alt']];
    }

    /** The owner changed the text (media screen, block, REST of WordPress): it is confirmed. */
    public static function alt_changed($meta_id, $id, $key, $value) {
        if (self::$writing) {
            return;
        }
        if (self::ALT === $key || self::META === $key) {
            self::flush();
        }
        if (self::ALT !== $key) {
            return;
        }
        $s = self::get($id);
        if (empty($s['status']) || 'confirmed' === $s['status']) {
            return;
        }
        $value = trim((string) $value);
        $ai    = isset($s['alt']) ? trim((string) $s['alt']) : '';
        if ($value === $ai) {
            return;
        }
        if ('' === $value && 'failed' === $s['status']) {
            return;
        }
        $s['status'] = 'confirmed';
        $s['at']     = gmdate('c');
        unset($s['error'], $s['prev_alt']); // The owner's own text: "Undo" must not bring the old one back.
        self::put($id, $s);
    }

    public static function meta_deleted($meta_ids, $id, $key, $value) {
        if (!self::$writing && (self::ALT === $key || self::META === $key)) {
            self::flush();
        }
    }

    // -----------------------------------------------------------------
    // Counts (cached for 5 minutes, cleared when images or texts change)
    // -----------------------------------------------------------------

    public static function flush() {
        delete_transient(self::COUNTS);
    }

    private static function status_like($status) {
        return 's:6:"status";s:' . strlen($status) . ':"' . $status . '"';
    }

    /** meta_query: no alternative text, not marked decorative. */
    public static function missing_query($skip_refused = false) {
        $q = [
            'relation' => 'AND',
            [
                'relation' => 'OR',
                ['key' => self::ALT, 'compare' => 'NOT EXISTS'],
                ['key' => self::ALT, 'value' => '', 'compare' => '='],
            ],
            [
                'relation' => 'OR',
                ['key' => self::META, 'compare' => 'NOT EXISTS'],
                ['key' => self::META, 'value' => self::status_like('decorative'), 'compare' => 'NOT LIKE'],
            ],
        ];
        if ($skip_refused) {
            $q[] = [
                'relation' => 'OR',
                ['key' => self::META, 'compare' => 'NOT EXISTS'],
                [
                    'relation' => 'AND',
                    ['key' => self::META, 'value' => 's:5:"error";s:7:"refusal"', 'compare' => 'NOT LIKE'],
                    ['key' => self::META, 'value' => self::status_like('unsupported'), 'compare' => 'NOT LIKE'],
                ],
            ];
        }
        return $q;
    }

    public static function unconfirmed_query() {
        return [
            'relation' => 'AND',
            ['key' => self::META, 'value' => self::status_like('ai'), 'compare' => 'LIKE'],
            ['key' => self::ALT, 'value' => '', 'compare' => '!='],
        ];
    }

    public static function base_args($mimes = null) {
        return [
            'post_type'      => 'attachment',
            'post_status'    => ['inherit', 'private'],
            'post_mime_type' => null === $mimes ? 'image' : $mimes,
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => false,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];
    }

    private static function count_for($meta_query = null) {
        $args = self::base_args();
        if ($meta_query) {
            $args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- counted once and cached for 5 minutes
        }
        $q = new WP_Query($args);
        return (int) $q->found_posts;
    }

    /**
     * total / missing / unconfirmed, and of the missing ones: todo (what
     * "Generate for all" takes, the same query) and cannot (SVG and other
     * types, content restrictions).
     */
    public static function counts() {
        $c = get_transient(self::COUNTS);
        if (is_array($c) && isset($c['total'], $c['missing'], $c['unconfirmed'], $c['todo'], $c['cannot'])) {
            return $c;
        }
        $missing = self::count_for(self::missing_query());
        $todo    = self::queue('all', 0, 1, false)['total']; // Numbers only, the same for every user (cached).
        $c = [
            'total'       => self::count_for(),
            'missing'     => $missing,
            'unconfirmed' => self::count_for(self::unconfirmed_query()),
            'todo'        => $todo,
            'cannot'      => max(0, $missing - $todo),
        ];
        set_transient(self::COUNTS, $c, 5 * MINUTE_IN_SECONDS);
        return $c;
    }

    /**
     * Images without text that can be described, newest first, 100 at a time.
     *
     * @param string $scope    all / post:ID / month:YYYY-MM.
     * @param bool   $for_user Only the images the current user can read and edit (can_work_on). The
     *                         whole list is checked, so that the total, the offset and the pages agree.
     */
    public static function queue($scope, $offset = 0, $per = 100, $for_user = true) {
        $args                   = self::base_args(ZAAT_Image::QUEUE_TYPES);
        $args['posts_per_page'] = $per;
        $args['offset']         = max(0, (int) $offset);
        $args['meta_query']     = self::missing_query(true); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the queue is read 100 at a time
        if (preg_match('/^post:(\d+)$/', (string) $scope, $m)) {
            $args['post_parent'] = (int) $m[1];
        } elseif (preg_match('/^month:(\d{4})-(\d{2})$/', (string) $scope, $m)) {
            $args['date_query'] = [['year' => (int) $m[1], 'month' => (int) $m[2]]];
        }
        if ($for_user) {
            $offset = max(0, (int) $offset);
            $ids    = self::workable_ids($args);
            // Types the AI cannot read (an AVIF without a JPEG size ...) are marked once and left out.
            for ($i = 0; $i < 3; $i++) {
                $bad = array_filter(array_slice($ids, $offset, $per), function ($id) {
                    return !ZAAT_Image::supported($id);
                });
                if (!$bad) {
                    break;
                }
                foreach ($bad as $id) {
                    self::mark_unsupported($id);
                }
                $ids = array_values(array_diff($ids, $bad));
            }
            return ['ids' => array_slice($ids, $offset, $per), 'total' => count($ids)];
        }
        // Types the AI cannot read (an AVIF without a JPEG size ...) are marked once and left out.
        for ($i = 0; $i < 3; $i++) {
            $q   = new WP_Query($args);
            $bad = array_filter(array_map('intval', $q->posts), function ($id) {
                return !ZAAT_Image::supported($id);
            });
            if (!$bad) {
                break;
            }
            foreach ($bad as $id) {
                self::mark_unsupported($id);
            }
        }
        return ['ids' => array_map('intval', $q->posts), 'total' => (int) $q->found_posts];
    }

    /** Newest texts written by the AI and not confirmed yet, of the images the current user can read and edit. */
    public static function unconfirmed($limit = 50) {
        $args               = self::base_args();
        $args['meta_query'] = self::unconfirmed_query(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- 50 rows on the plugin screen
        return self::workable_ids($args, $limit);
    }

    /**
     * The IDs of an attachment query (base_args) that the current user can work on (can_work_on),
     * newest first, read 200 at a time; stops at $limit (0: all).
     */
    private static function workable_ids($args, $limit = 0) {
        $args['fields']                 = 'ids';
        $args['posts_per_page']         = 200;
        $args['no_found_rows']          = true;
        $args['orderby']                = ['date' => 'DESC', 'ID' => 'DESC']; // The same order on every read.
        $args['update_post_meta_cache'] = false;
        $args['update_post_term_cache'] = false;
        $out  = [];
        $seen = 0;
        do {
            $args['offset'] = $seen;
            $q              = new WP_Query($args);
            $chunk          = array_map('intval', $q->posts);
            $seen          += count($chunk);
            // The images and the posts they are attached to, in one query each (the checks read both).
            _prime_post_caches($chunk, false, false);
            $parents = [];
            foreach ($chunk as $id) {
                $post = get_post($id);
                if ($post && $post->post_parent) {
                    $parents[] = (int) $post->post_parent;
                }
            }
            if ($parents) {
                _prime_post_caches(array_unique($parents), false, false);
            }
            foreach ($chunk as $id) {
                if (self::can_work_on($id)) {
                    $out[] = $id;
                    if ($limit > 0 && count($out) >= $limit) {
                        return $out;
                    }
                }
            }
        } while (200 === count($chunk));
        return $out;
    }
}
