<?php
/*
 * Plugin Name:       ZA-ONE AI Alt Text
 * Description:       Write alternative text for the images in your media library with Claude: one image at a time, automatically on upload, or for all images without text. You check, edit or undo every text.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            ZA-ONE
 * Author URI:        https://zone-web.jp
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zaone-ai-alt-text
 * Domain Path:       /languages
 *
 * ZA-ONE AI Alt Text is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ZAAT_VERSION', '1.0.0');
define('ZAAT_FILE', __FILE__);
define('ZAAT_DIR', plugin_dir_path(__FILE__));
define('ZAAT_URL', plugin_dir_url(__FILE__));

require_once ZAAT_DIR . 'includes/class-zaat-prompt.php';
require_once ZAAT_DIR . 'includes/class-zaat-settings.php';
require_once ZAAT_DIR . 'includes/class-zaat-image.php';
require_once ZAAT_DIR . 'includes/class-zaat-client.php';
require_once ZAAT_DIR . 'includes/class-zaat-state.php';
require_once ZAAT_DIR . 'includes/class-zaat-rest.php';
require_once ZAAT_DIR . 'includes/class-zaat-media.php';
require_once ZAAT_DIR . 'includes/class-zaat-admin.php';
require_once ZAAT_DIR . 'includes/class-zaat-editor.php';

register_activation_hook(__FILE__, ['ZAAT_Settings', 'activate']);
register_deactivation_hook(__FILE__, ['ZAAT_Media', 'deactivate']);

/**
 * ZA-ONE AI Alt Text — bootstrap.
 *
 * The only external service is the Anthropic API (api.anthropic.com), with
 * the site owner's own key, and only from includes/class-zaat-client.php.
 */
function zaat_boot() {
    ZAAT_State::init();
    ZAAT_REST::init();
    ZAAT_Media::init();
    ZAAT_Editor::init();
    if (is_admin()) {
        ZAAT_Admin::init();
    }
}
add_action('plugins_loaded', 'zaat_boot');
