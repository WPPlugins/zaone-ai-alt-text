<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "Generate with AI" button in the settings of the Image block
 * (assets/editor.js, no build step).
 */
final class ZAAT_Editor {

    public static function init() {
        add_action('enqueue_block_editor_assets', [__CLASS__, 'enqueue']);
    }

    public static function enqueue() {
        if (!current_user_can('upload_files')) {
            return;
        }
        wp_enqueue_script(
            'zaat-editor',
            ZAAT_URL . 'assets/editor.js',
            ['wp-hooks', 'wp-compose', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-api-fetch', 'wp-data', 'wp-core-data'],
            ZAAT_VERSION,
            true
        );
        wp_localize_script('zaat-editor', 'zaatData', ZAAT_Media::data());
    }
}
