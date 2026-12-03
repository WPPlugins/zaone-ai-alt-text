<?php
/**
 * Removes what ZA-ONE AI Alt Text stored: its options, each by name (the API
 * key included), the transient and the scheduled events always; the records of
 * each image (meta _zaat_state) when "Also delete the records" is on (on by
 * default). The alternative texts themselves (_wp_attachment_image_alt) are
 * never deleted. On Multisite, on every site.
 */
if (!defined('ABSPATH') || !defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$zaat_cleanup = function () {
    $zaat_settings = get_option('zaat_settings');
    if (!is_array($zaat_settings) || !isset($zaat_settings['delete_state']) || !empty($zaat_settings['delete_state'])) {
        delete_post_meta_by_key('_zaat_state');
    }
    foreach (['zaat_settings', 'zaat_api_key', 'zaat_usage', 'zaat_key_status', 'zaat_made'] as $zaat_option) {
        delete_option($zaat_option);
    }
    delete_transient('zaat_counts');
    // A lock of one image ("zaat_lock_" + attachment ID) is deleted when its request ends; one is left only if a
    // request stopped half-way. The images whose lock is held are listed in zaat_locked_ids (ZAAT_State::LOCKS).
    foreach ((array) get_option('zaat_locked_ids', []) as $zaat_id) {
        if ((int) $zaat_id > 0) {
            delete_option('zaat_lock_' . (int) $zaat_id);
        }
    }
    delete_option('zaat_locked_ids');
    wp_unschedule_hook('zaat_auto_alt');
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $zaat_site_id) {
        switch_to_blog((int) $zaat_site_id);
        $zaat_cleanup();
        restore_current_blog();
    }
} else {
    $zaat_cleanup();
}
