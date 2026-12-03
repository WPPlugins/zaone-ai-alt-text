<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The media screens: the "Alt text" column and filter of the list, the row
 * action, the buttons in the media details (script admin-media.js) and the
 * automatic text on upload (from the uploader, and a single scheduled event
 * for uploads that do not go through it), and the empty alternative text
 * of images in posts filled when the page is shown (the saved HTML is not
 * changed).
 */
final class ZAAT_Media {

    const CRON = 'zaat_auto_alt';

    public static function init() {
        add_action(self::CRON, [__CLASS__, 'run_auto'], 10, 2);
        add_action('add_attachment', [__CLASS__, 'on_upload']);
        add_filter('wp_content_img_tag', [__CLASS__, 'fill_img_alt'], 10, 3);
        if (!is_admin()) {
            return;
        }
        add_filter('manage_media_columns', [__CLASS__, 'columns']);
        add_action('manage_media_custom_column', [__CLASS__, 'column'], 10, 2);
        add_action('restrict_manage_posts', [__CLASS__, 'filter_select']);
        add_action('pre_get_posts', [__CLASS__, 'filter_query']);
        add_filter('media_row_actions', [__CLASS__, 'row_action'], 10, 2);
        add_action('wp_enqueue_media', [__CLASS__, 'enqueue']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_screens']);
    }

    public static function deactivate() {
        wp_unschedule_hook(self::CRON);
    }

    // -----------------------------------------------------------------
    // Automatic on upload
    // -----------------------------------------------------------------

    public static function on_upload($id) {
        // Only uploads by people who may upload to the media library (not forms or other visitors' uploads).
        if (!current_user_can('upload_files') || !ZAAT_Settings::get()['auto'] || !ZAAT_Settings::has_key() || !wp_attachment_is_image($id)) {
            return;
        }
        /**
         * Whether "automatic on upload" may write the text of this image.
         *
         * @param bool $allowed Default true.
         * @param int  $id      Attachment ID.
         */
        if (!apply_filters('zaat_auto_alt_allowed', true, (int) $id)) {
            return;
        }
        wp_schedule_single_event(time() + 60, self::CRON, [(int) $id, 0]);
    }

    public static function run_auto($id, $retry = 0) {
        $id = (int) $id;
        if (!ZAAT_Settings::get()['auto'] || '' !== trim(ZAAT_State::alt($id)) || '' !== ZAAT_State::status($id)) {
            return; // Already written (by the uploader, the owner or before), or turned off.
        }
        $r = ZAAT_State::generate($id, false, 'both');
        if (is_wp_error($r)) {
            $data = $r->get_error_data();
            if (!empty($data['retry']) && !$retry) {
                wp_schedule_single_event(time() + 60, self::CRON, [$id, 1]);
            }
        }
    }

    // -----------------------------------------------------------------
    // Images in posts: an empty alt is filled from the media library when shown
    // -----------------------------------------------------------------

    /**
     * wp_content_img_tag (WordPress 6.0+). Only <img> with the class
     * wp-image-ID (the Image block) and no or an empty alt; the text of the
     * media library is set with WP_HTML_Tag_Processor (escaped). Images with
     * a class of zaat_fill_alt_skip_classes (the background of the Cover
     * block: decorative) are left alone. The stored HTML is not changed.
     */
    public static function fill_img_alt($img, $context = '', $attachment_id = 0) {
        if (!is_string($img) || !ZAAT_Settings::get()['fill_content'] || !class_exists('WP_HTML_Tag_Processor')) {
            return $img;
        }
        $p = new WP_HTML_Tag_Processor($img);
        if (!$p->next_tag('img')) {
            return $img;
        }
        $class = $p->get_attribute('class');
        $class = is_string($class) ? $class : '';
        $id    = (int) $attachment_id;
        if ($id < 1 && preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m)) {
            $id = (int) $m[1];
        }
        if ($id < 1 || !preg_match('/(?:^|\s)wp-image-' . $id . '(?:\s|$)/', $class)) {
            return $img;
        }
        /**
         * Classes of <img> whose empty alt is never filled (decorative by design).
         *
         * @param string[] $classes Default ['wp-block-cover__image-background'].
         */
        $skip = (array) apply_filters('zaat_fill_alt_skip_classes', ['wp-block-cover__image-background']);
        $have = preg_split('/\s+/', strtolower(trim($class)));
        foreach ($skip as $c) {
            if (is_string($c) && '' !== $c && in_array(strtolower($c), $have, true)) {
                return $img;
            }
        }
        $cur = $p->get_attribute('alt');
        if (is_string($cur) && '' !== trim($cur)) {
            return $img;
        }
        $alt = trim(ZAAT_State::alt($id));
        if ('' === $alt || !ZAAT_State::is_image_attachment($id)) {
            return $img;
        }
        $p->set_attribute('alt', $alt);
        return $p->get_updated_html();
    }

    // -----------------------------------------------------------------
    // Scripts
    // -----------------------------------------------------------------

    /** The data every script of the plugin shares (no key, no model ID). */
    public static function data() {
        $s = ZAAT_Settings::get();
        return [
            'hasKey'   => ZAAT_Settings::has_key(),
            'auto'     => (bool) $s['auto'],
            'settings' => current_user_can('manage_options') ? ZAAT_Admin::url(['tab' => 'settings']) : '',
            'i18n'     => ZAAT_Admin::strings(),
        ];
    }

    private static $enqueued = false;

    public static function enqueue() {
        if (self::$enqueued || !current_user_can('upload_files')) {
            return;
        }
        self::$enqueued = true;
        wp_enqueue_style('zaat-admin', ZAAT_URL . 'assets/admin.css', [], ZAAT_VERSION);
        self::common();
        wp_enqueue_script('zaat-media', ZAAT_URL . 'assets/admin-media.js', ['zaat-common', 'jquery'], ZAAT_VERSION, true);
    }

    /** The helpers both admin scripts share (assets/admin-common.js), with the data of the plugin. */
    public static function common() {
        if (!wp_script_is('zaat-common', 'registered')) {
            wp_register_script('zaat-common', ZAAT_URL . 'assets/admin-common.js', ['wp-api-fetch'], ZAAT_VERSION, true);
            wp_localize_script('zaat-common', 'zaatData', self::data());
        }
    }

    /** The list of media and the edit screen of an image do not always load the media modal. */
    public static function enqueue_screens($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ('upload.php' === $hook || ($screen && 'post' === $screen->base && 'attachment' === $screen->post_type)) {
            self::enqueue();
        }
    }

    // -----------------------------------------------------------------
    // List of media
    // -----------------------------------------------------------------

    public static function columns($cols) {
        $out = [];
        foreach ($cols as $k => $v) {
            $out[$k] = $v;
            if ('title' === $k) {
                $out['zaat_alt'] = __('Alt text', 'zaone-ai-alt-text');
            }
        }
        if (!isset($out['zaat_alt'])) {
            $out['zaat_alt'] = __('Alt text', 'zaone-ai-alt-text');
        }
        return $out;
    }

    public static function column($col, $id) {
        if ('zaat_alt' !== $col) {
            return;
        }
        if (!ZAAT_State::is_image($id)) {
            echo '<span class="zaat-muted" aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('Not an image', 'zaone-ai-alt-text') . '</span>';
            return;
        }
        $display = ZAAT_State::display($id);
        echo '<div class="zaat-col" data-id="' . esc_attr((string) $id) . '">';
        self::badge($display, ZAAT_State::alt($id));
        if ('missing' === $display && (!ZAAT_Image::supported($id) || 'unsupported' === ZAAT_State::status($id))) {
            echo '<span class="zaat-col-alt">' . esc_html__('AI cannot read this file type: write the text by hand.', 'zaone-ai-alt-text') . '</span>';
        }
        echo '</div>';
    }

    public static function labels() {
        return [
            'has'        => __('Has text', 'zaone-ai-alt-text'),
            'missing'    => __('Missing', 'zaone-ai-alt-text'),
            'ai'         => __('Written by AI, not checked', 'zaone-ai-alt-text'),
            'decorative' => __('Decorative', 'zaone-ai-alt-text'),
        ];
    }

    public static function badge($display, $alt = '') {
        $labels = self::labels();
        echo '<span class="zaat-badge zaat-badge-' . esc_attr($display) . '"><span class="zaat-dot" aria-hidden="true"></span>' . esc_html($labels[$display]) . '</span>';
        if ('' !== trim($alt)) {
            echo '<span class="zaat-col-alt">' . esc_html(wp_html_excerpt($alt, 80, '…')) . '</span>';
        }
    }

    public static function row_action($actions, $post) {
        if (ZAAT_State::is_image($post->ID) && 'missing' === ZAAT_State::display($post->ID) && ZAAT_State::can_work_on($post->ID) && ZAAT_Image::supported($post->ID)) {
            $actions['zaat'] = '<button type="button" class="button-link zaat-row-generate" data-id="' . esc_attr((string) $post->ID) . '"'
                . (ZAAT_Settings::has_key() ? '' : ' aria-disabled="true"') . '>' . esc_html__('Generate with AI', 'zaone-ai-alt-text') . '</button>';
        }
        return $actions;
    }

    private static function is_media_list() {
        global $pagenow;
        return is_admin() && 'upload.php' === $pagenow;
    }

    public static function filter_select($post_type) {
        if (!self::is_media_list() || 'attachment' !== $post_type) {
            return;
        }
        $cur = sanitize_key(ZAAT_Admin::query_arg('zaat'));
        $opt = [
            ''            => __('Alt text: all', 'zaone-ai-alt-text'),
            'missing'     => __('Alt text: missing', 'zaone-ai-alt-text'),
            'unconfirmed' => __('Alt text: written by AI, not checked', 'zaone-ai-alt-text'),
        ];
        wp_nonce_field(ZAAT_Admin::VIEW_NONCE, ZAAT_Admin::VIEW_NONCE_ARG, false);
        echo '<label for="zaat-filter" class="screen-reader-text">' . esc_html__('Filter by alt text', 'zaone-ai-alt-text') . '</label>';
        echo '<select name="zaat" id="zaat-filter">';
        foreach ($opt as $v => $label) {
            echo '<option value="' . esc_attr($v) . '"' . selected($cur, $v, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
    }

    public static function filter_query($q) {
        if (!self::is_media_list() || !$q->is_main_query()) {
            return;
        }
        $f = sanitize_key(ZAAT_Admin::query_arg('zaat'));
        if ('missing' !== $f && 'unconfirmed' !== $f) {
            return;
        }
        $ours = 'missing' === $f ? ZAAT_State::missing_query() : ZAAT_State::unconfirmed_query();
        $old  = $q->get('meta_query');
        // Together with the other filters of the list (type, date, a meta query of another plugin).
        $q->set('meta_query', is_array($old) && $old ? ['relation' => 'AND', $old, $ours] : $ours); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the owner chose this filter
        if (!$q->get('post_mime_type')) {
            $q->set('post_mime_type', 'image');
        }
    }
}
