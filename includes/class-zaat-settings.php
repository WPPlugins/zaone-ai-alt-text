<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The settings (one option zaat_settings), the API key (the constant
 * ZAAT_API_KEY first, else the option zaat_api_key, never autoloaded), the
 * daily count (zaat_usage, never autoloaded) and the "saved" summary.
 */
final class ZAAT_Settings {

    const OPTION     = 'zaat_settings';
    const KEY_OPTION = 'zaat_api_key';
    const USAGE      = 'zaat_usage';
    const KEY_STATUS = 'zaat_key_status';
    const LIMIT_MAX  = 5000;

    /** Whether the key was handled in this request (sanitize can run twice). */
    private static $key_done = false;

    public static function defaults() {
        return [
            'model'        => ZAAT_Prompt::DEFAULT_MODEL,
            'language'     => 'site',
            'length'       => 'standard',
            'context'      => 1,
            'auto'         => 0,
            'decorative'   => 'empty',
            'daily_limit'  => 200,
            'delete_state' => 1,
            'fill_content' => 1,
        ];
    }

    public static function activate() {
        add_option(self::OPTION, self::defaults());
    }

    public static function get() {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? array_merge(self::defaults(), array_intersect_key($s, self::defaults())) : self::defaults();
        $s['model']       = ZAAT_Prompt::normalize_model((string) $s['model']);
        $s['daily_limit'] = self::sanitize_limit($s['daily_limit']);
        return $s;
    }

    /** Model ID → name on the screen (no prices). */
    public static function model_names() {
        return [
            'claude-opus-5-5'   => __('Standard (most accurate)', 'zaone-ai-alt-text'),
            'claude-sonnet-5-5' => __('Fast', 'zaone-ai-alt-text'),
            'claude-haiku-5-5'  => __('Fastest and lightest', 'zaone-ai-alt-text'),
        ];
    }

    public static function lang() {
        return ZAAT_Prompt::language(self::get()['language'], get_locale());
    }

    // -----------------------------------------------------------------
    // API key
    // -----------------------------------------------------------------

    /** Used on the server only. Never shown, logged or returned. */
    public static function api_key() {
        if (defined('ZAAT_API_KEY') && is_string(constant('ZAAT_API_KEY')) && '' !== constant('ZAAT_API_KEY')) {
            return (string) constant('ZAAT_API_KEY');
        }
        return (string) get_option(self::KEY_OPTION, '');
    }

    /** 'constant' / 'option' / 'none'. */
    public static function key_source() {
        if (defined('ZAAT_API_KEY') && is_string(constant('ZAAT_API_KEY')) && '' !== constant('ZAAT_API_KEY')) {
            return 'constant';
        }
        return '' !== (string) get_option(self::KEY_OPTION, '') ? 'option' : 'none';
    }

    public static function has_key() {
        return 'none' !== self::key_source();
    }

    /** A loose check of the shape only (saving is allowed anyway). */
    public static function key_looks_valid($key) {
        return 1 === preg_match('/^sk-ant-[A-Za-z0-9_-]+$/', (string) $key);
    }

    public static function key_status() {
        $s = get_option(self::KEY_STATUS, []);
        return is_array($s) ? $s : [];
    }

    // -----------------------------------------------------------------
    // Daily count
    // -----------------------------------------------------------------

    public static function usage() {
        return ZAAT_Prompt::usage_roll(get_option(self::USAGE, []), wp_date('Y-m-d'), wp_date('Y-m'));
    }

    public static function add_usage($input, $output) {
        // Read again right before writing (another image may have been counted while this one was sent).
        wp_cache_delete(self::USAGE, 'options');
        $u = ZAAT_Prompt::usage_add(self::usage(), $input, $output);
        update_option(self::USAGE, $u, false);
        if (!get_option('zaat_made')) {
            update_option('zaat_made', 1, false);
        }
    }

    public static function remaining() {
        return max(0, self::get()['daily_limit'] - (int) self::usage()['count']);
    }

    public static function sanitize_limit($v) {
        $n = is_numeric($v) ? (int) $v : 0;
        if ($n < 1) {
            return 1;
        }
        return min(self::LIMIT_MAX, $n);
    }

    // -----------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------

    public static function sanitize($in, $report = true) {
        $in  = is_array($in) ? $in : [];
        $def = self::defaults();
        $old = self::get();
        $out = [];

        $model        = isset($in['model']) && is_string($in['model']) ? $in['model'] : $old['model'];
        $out['model'] = ZAAT_Prompt::normalize_model($model);
        foreach (['language' => ['site', 'ja', 'en'], 'length' => ['standard', 'short'], 'decorative' => ['empty', 'describe']] as $k => $allowed) {
            $v       = isset($in[$k]) && is_string($in[$k]) ? $in[$k] : $old[$k];
            $out[$k] = in_array($v, $allowed, true) ? $v : $def[$k];
        }
        foreach (['context', 'auto', 'delete_state', 'fill_content'] as $k) {
            $out[$k] = empty($in[$k]) ? 0 : 1;
        }
        $warn = [];
        if (isset($in['daily_limit'])) {
            $raw = is_scalar($in['daily_limit']) ? trim((string) $in['daily_limit']) : '';
            if (!is_numeric($raw)) {
                // Left empty or not a number: keep the number that was saved before.
                $out['daily_limit'] = $old['daily_limit'];
                /* translators: %d: the daily limit that stays */
                $warn['zaat_limit'] = sprintf(__('The daily limit was empty or not a number, so it stays at %d.', 'zaone-ai-alt-text'), $out['daily_limit']);
            } else {
                $out['daily_limit'] = self::sanitize_limit($raw);
            }
            if (!isset($warn['zaat_limit']) && (string) $out['daily_limit'] !== $raw) {
                /* translators: 1: the number that was typed, 2: the number that was saved */
                $warn['zaat_limit'] = sprintf(__('The daily limit must be from 1 to 5000, so %1$s was saved as %2$d.', 'zaone-ai-alt-text'), '' === $raw ? '""' : $raw, $out['daily_limit']);
            }
        } else {
            $out['daily_limit'] = $old['daily_limit'];
        }

        $key_msg = self::save_key($in, $warn);

        if ($report && function_exists('add_settings_error')) {
            // The messages are shown as HTML by WordPress: everything is escaped here (the key message may add one link).
            $key_html = '' === $key_msg[0] ? '' : ' ' . (empty($key_msg[2]) ? esc_html($key_msg[0]) : $key_msg[0]);
            self::add_message('zaat_saved', esc_html(self::summary($out)) . $key_html, $key_msg[1] ? 'success' : 'warning');
            foreach ($warn as $code => $msg) {
                self::add_message($code, esc_html($msg), 'warning');
            }
        }
        return $out;
    }

    /**
     * The key fields are never stored in zaat_settings.
     *
     * @return array [message to add to the summary, is it good news, (optional) the message is already HTML].
     */
    private static function save_key($in, &$warn) {
        if (self::$key_done) {
            return ['', true];
        }
        $new = isset($in['api_key_new']) && is_string($in['api_key_new']) ? sanitize_text_field($in['api_key_new']) : '';
        $del = !empty($in['api_key_delete']);
        if ('' === $new && !$del) {
            return ['', true];
        }
        self::$key_done = true;
        if ('' !== $new) {
            if (!self::key_looks_valid($new)) {
                $warn['zaat_key_shape'] = __('The API key does not look right: it usually starts with "sk-ant-" and has no spaces. It was saved anyway; check it and enter it again if needed.', 'zaone-ai-alt-text');
            }
            update_option(self::KEY_OPTION, $new, false);
            delete_option(self::KEY_STATUS);
            if ('constant' === self::key_source()) {
                return [__('The key in wp-config.php (ZAAT_API_KEY) is used instead of the one you entered.', 'zaone-ai-alt-text'), true];
            }
            $r = ZAAT_Client::check_key();
            $m = esc_html(self::key_message($r));
            if ('ok' === $r) {
                $m .= ' <a href="' . esc_url(add_query_arg(['page' => 'zaat'], admin_url('upload.php'))) . '#zaat-start">' . esc_html__('Next: try one image on the "Generate" tab', 'zaone-ai-alt-text') . ' &rarr;</a>';
            }
            return [$m, 'ok' === $r, true];
        }
        delete_option(self::KEY_OPTION);
        delete_option(self::KEY_STATUS);
        return [__('The API key was deleted.', 'zaone-ai-alt-text'), true];
    }

    /** The result of the key check, for the summary and the settings screen. */
    public static function key_message($code, $http = 0) {
        switch ($code) {
            case 'ok':
                return __('The API key works.', 'zaone-ai-alt-text');
            case 'auth':
                return __('The API key is wrong. Copy it again from the Anthropic Console and save it.', 'zaone-ai-alt-text');
            case 'permission':
                return __('This key cannot be used. Check the balance and permissions of your Anthropic account.', 'zaone-ai-alt-text');
            case 'connection':
                return __('The key could not be checked (no connection). Try "Check the key" again later.', 'zaone-ai-alt-text');
            default:
                /* translators: %d: HTTP status code */
                return sprintf(__('The key could not be checked (HTTP %d). Try "Check the key" again later.', 'zaone-ai-alt-text'), (int) $http);
        }
    }

    private static function add_message($code, $message, $type) {
        foreach (get_settings_errors(self::OPTION) as $e) {
            if ($e['code'] === $code) {
                return;
            }
        }
        add_settings_error(self::OPTION, $code, $message, $type);
    }

    /** "Saved (standard model, Japanese, standard length, automatic on)." */
    public static function summary($s) {
        $models = self::model_names();
        $langs  = [
            /* translators: %s: the language of the site, Japanese or English */
            'site' => sprintf(__('site language (%s)', 'zaone-ai-alt-text'), 'ja' === ZAAT_Prompt::language('site', get_locale()) ? __('Japanese', 'zaone-ai-alt-text') : __('English', 'zaone-ai-alt-text')),
            'ja'   => __('Japanese', 'zaone-ai-alt-text'),
            'en'   => __('English', 'zaone-ai-alt-text'),
        ];
        return sprintf(
            /* translators: 1: model name, 2: language, 3: length, 4: automatic on/off, 5: daily limit */
            __('Saved (%1$s, %2$s, %3$s, %4$s, up to %5$d images a day).', 'zaone-ai-alt-text'),
            $models[ZAAT_Prompt::normalize_model($s['model'])],
            $langs[$s['language']],
            'short' === $s['length'] ? __('short', 'zaone-ai-alt-text') : __('standard length', 'zaone-ai-alt-text'),
            $s['auto'] ? __('automatic on upload: on', 'zaone-ai-alt-text') : __('automatic on upload: off', 'zaone-ai-alt-text'),
            (int) $s['daily_limit']
        );
    }
}
