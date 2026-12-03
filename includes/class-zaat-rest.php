<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST routes zaone-alt/v1 for the buttons of this plugin. Every route has a
 * permission check; answers never contain the key, the raw API answer or
 * file paths.
 */
final class ZAAT_REST {

    const NS = 'zaone-alt/v1';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function routes() {
        $id = [
            'id' => ['type' => 'integer', 'required' => true, 'minimum' => 1, 'sanitize_callback' => 'absint'],
        ];
        register_rest_route(self::NS, '/generate', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'generate'],
            'permission_callback' => [__CLASS__, 'can_generate'],
            'args'                => $id + [
                'force' => ['type' => 'boolean', 'default' => false],
                'apply' => ['type' => 'string', 'enum' => ['both', 'attribute'], 'default' => 'both'],
            ],
        ]);
        foreach (['undo', 'confirm', 'decorative'] as $action) {
            register_rest_route(self::NS, '/' . $action, [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, $action],
                'permission_callback' => [__CLASS__, 'can_edit'],
                'args'                => $id,
            ]);
        }
        register_rest_route(self::NS, '/queue', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'queue'],
            'permission_callback' => function () {
                return current_user_can('upload_files') && current_user_can('edit_others_posts');
            },
            'args'                => [
                'scope'  => ['type' => 'string', 'default' => 'all', 'pattern' => '^(all|post:\d+|month:\d{4}-\d{2})$'],
                'offset' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
            ],
        ]);
        register_rest_route(self::NS, '/check-key', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'check_key'],
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
        ]);
        register_rest_route(self::NS, '/stats', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'stats'],
            'permission_callback' => function () {
                return current_user_can('upload_files');
            },
        ]);
    }

    /** undo / confirm / decorative change the media library and answer with the image: read_post and edit_post. */
    public static function can_edit($req) {
        $id = (int) $req['id'];
        if ($id < 1 || !current_user_can('upload_files') || !ZAAT_State::is_image_attachment($id)) {
            return false;
        }
        return ZAAT_State::can_work_on($id);
    }

    /** generate: with apply=attribute only the block is written (not the media library), so someone else's image may be used. */
    public static function can_generate($req) {
        $id = (int) $req['id'];
        if ($id < 1 || !current_user_can('upload_files') || !ZAAT_State::is_image_attachment($id)) {
            return false;
        }
        // The registered argument of this route (enum both / attribute, validated before this check).
        if ('attribute' === (string) $req['apply']) {
            return current_user_can('read_post', $id);
        }
        return ZAAT_State::can_work_on($id);
    }

    public static function generate($req) {
        $r = ZAAT_State::generate((int) $req['id'], (bool) $req['force'], (string) $req['apply']);
        if (is_wp_error($r)) {
            return $r;
        }
        $r['remaining'] = ZAAT_Settings::remaining();
        $r['row']       = self::row((int) $req['id']);
        return rest_ensure_response($r);
    }

    public static function undo($req) {
        return self::done(ZAAT_State::undo((int) $req['id']), (int) $req['id']);
    }

    public static function confirm($req) {
        return self::done(ZAAT_State::confirm((int) $req['id']), (int) $req['id']);
    }

    public static function decorative($req) {
        return self::done(ZAAT_State::decorative((int) $req['id']), (int) $req['id']);
    }

    private static function done($r, $id) {
        if (is_wp_error($r)) {
            return $r;
        }
        $r['row'] = self::row($id);
        return rest_ensure_response($r);
    }

    /** One image for the rows of the screens: no paths, only what is shown. */
    public static function row($id) {
        $thumb = wp_get_attachment_image_url($id, 'thumbnail');
        $big   = wp_get_attachment_image_url($id, 'medium');
        $file  = function_exists('wp_get_original_image_path') ? wp_get_original_image_path($id) : false;
        $file  = $file ? $file : get_attached_file($id);
        $st    = ZAAT_State::get($id);
        return [
            'id'           => $id,
            'name'         => $file ? wp_basename($file) : get_the_title($id),
            'thumb'        => $thumb ? $thumb : '',
            'medium'       => $big ? $big : '',
            'alt'          => ZAAT_State::alt($id),
            'display'      => ZAAT_State::display($id),
            'can_undo'     => isset($st['prev_alt']),
            'visible_text' => isset($st['visible_text']) ? (string) $st['visible_text'] : '',
            'edit'         => current_user_can('edit_post', $id) ? get_edit_post_link($id, 'raw') : '',
        ];
    }

    public static function queue($req) {
        // Only the images this user can read and edit (an image of a private post needs read_post: edit_others_posts is not enough).
        $q     = ZAAT_State::queue((string) $req['scope'], (int) $req['offset'], 100, true);
        $items = [];
        foreach ($q['ids'] as $id) {
            $items[] = self::row($id);
        }
        return rest_ensure_response(['items' => $items, 'total' => $q['total'], 'remaining' => ZAAT_Settings::remaining()]);
    }

    public static function check_key() {
        $code = ZAAT_Client::check_key();
        if ('none' === $code) {
            return new WP_Error('zaat_no_key', __('No API key is saved yet. Enter it on the Settings tab.', 'zaone-ai-alt-text'), ['status' => 400]);
        }
        $st = ZAAT_Settings::key_status();
        return rest_ensure_response(['ok' => 'ok' === $code, 'message' => ZAAT_Settings::key_message($code, isset($st['http']) ? (int) $st['http'] : 0)]);
    }

    public static function stats() {
        $u = ZAAT_Settings::usage();
        return rest_ensure_response(ZAAT_State::counts() + ['today' => (int) $u['count'], 'remaining' => ZAAT_Settings::remaining()]);
    }
}
