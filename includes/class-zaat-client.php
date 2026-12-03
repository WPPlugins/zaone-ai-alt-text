<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The only place that connects outside the site: the Anthropic API
 * (https://api.anthropic.com/v1/messages to describe an image and
 * https://api.anthropic.com/v1/models to check the key). Nothing is sent
 * before the site owner has saved a key, and only when a button is pressed,
 * "Generate for all" runs or "Automatically on upload" is on.
 */
final class ZAAT_Client {

    const MESSAGES_URL = 'https://api.anthropic.com/v1/messages';
    const MODELS_URL   = 'https://api.anthropic.com/v1/models?limit=1';

    /**
     * Describe one image.
     *
     * @return array|WP_Error alt, decorative, visible_text, usage, model.
     */
    public static function describe($id) {
        $key = ZAAT_Settings::api_key();
        if ('' === $key) {
            return self::error('no_key');
        }
        $s = ZAAT_Settings::get();
        if (ZAAT_Prompt::limit_reached(ZAAT_Settings::usage(), $s['daily_limit'])) {
            return self::error('limit');
        }
        $image = ZAAT_Image::prepare($id);
        if (is_wp_error($image)) {
            return new WP_Error($image->get_error_code(), $image->get_error_message(), ['status' => 422]);
        }
        $lang = ZAAT_Settings::lang();
        $req  = ZAAT_Prompt::build_request($s['model'], $lang, $s['length'], $image, ZAAT_State::context($id, (bool) $s['context']), $s['decorative']);
        unset($image);

        $res = wp_remote_post(self::MESSAGES_URL, [
            'timeout' => 60,
            'headers' => ZAAT_Prompt::build_headers($key, $s['model']),
            'body'    => wp_json_encode($req),
        ]);
        unset($key, $req);

        $http    = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
        $decoded = is_wp_error($res) ? null : json_decode((string) wp_remote_retrieve_body($res), true);
        $r       = ZAAT_Prompt::parse($http, $decoded, ZAAT_Prompt::hard_limit($lang, $s['length']));
        if (200 === $http) {
            ZAAT_Settings::add_usage($r['usage'][0], $r['usage'][1]);
        }
        if (!$r['ok']) {
            return self::error($r['error'], $http);
        }
        return [
            'alt'          => $r['alt'],
            'decorative'   => $r['decorative'],
            'visible_text' => $r['visible_text'],
            'usage'        => ['input' => $r['usage'][0], 'output' => $r['usage'][1]],
            'model'        => ZAAT_Prompt::normalize_model($s['model']),
        ];
    }

    /** GET /v1/models (uses no tokens). Keeps the result in zaat_key_status. */
    public static function check_key() {
        $key = ZAAT_Settings::api_key();
        if ('' === $key) {
            delete_option(ZAAT_Settings::KEY_STATUS);
            return 'none';
        }
        $res  = wp_remote_get(self::MODELS_URL, [
            'timeout' => 20,
            'headers' => ZAAT_Prompt::build_headers($key),
        ]);
        unset($key);
        $http = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
        $code = ZAAT_Prompt::key_result($http);
        update_option(ZAAT_Settings::KEY_STATUS, ['ok' => 'ok' === $code, 'code' => $code, 'http' => $http, 'checked_at' => time()], false);
        return $code;
    }

    /**
     * A WP_Error with "what happened + what to do next" for the site owner.
     * data: status, retry (wait and send the same image again), stop (stop "Generate for all").
     */
    public static function error($code, $http = 0) {
        $retry = false;
        $stop  = false;
        $status = 502;
        switch ($code) {
            case 'no_key':
                $msg  = __('No API key is saved yet. Enter it on the Settings tab.', 'zaone-ai-alt-text');
                $stop = true;
                $status = 400;
                break;
            case 'limit':
                $limit = ZAAT_Settings::get()['daily_limit'];
                /* translators: %d: daily limit */
                $msg  = sprintf(_n('Today\'s limit of %d image has been reached. It starts again tomorrow, or you can raise it on the Settings tab.', 'Today\'s limit of %d images has been reached. It starts again tomorrow, or you can raise it on the Settings tab.', $limit, 'zaone-ai-alt-text'), $limit);
                $stop = true;
                $status = 429;
                break;
            case 'auth':
                $msg  = __('The API key is wrong. Enter it again on the Settings tab.', 'zaone-ai-alt-text');
                $stop = true;
                break;
            case 'permission':
                $msg  = __('This key cannot be used. Check the balance and permissions of your Anthropic account.', 'zaone-ai-alt-text');
                $stop = true;
                break;
            case 'model':
                $msg  = __('This model cannot be used with your key. Choose another model on the Settings tab.', 'zaone-ai-alt-text');
                $stop = true;
                break;
            case 'busy':
            case 'connection':
                $msg   = __('The service is busy or could not be reached. Wait a moment and press the button again.', 'zaone-ai-alt-text');
                $retry = true;
                $status = 503;
                break;
            case 'invalid':
                $msg = __('The image could not be sent (type or size). Try another size of the image, or write the text yourself.', 'zaone-ai-alt-text');
                break;
            case 'refusal':
                $msg = __('This image could not be processed (content restrictions). Write the text yourself.', 'zaone-ai-alt-text');
                break;
            case 'max_tokens':
            case 'bad_json':
                $msg = __('The answer could not be read. Press the button again, or write the text yourself.', 'zaone-ai-alt-text');
                break;
            default:
                /* translators: %d: HTTP status code */
                $msg = sprintf(__('Something went wrong (HTTP %d). Wait a moment and try again.', 'zaone-ai-alt-text'), (int) $http);
        }
        return new WP_Error('zaat_' . $code, $msg, ['status' => $status, 'retry' => $retry, 'stop' => $stop]);
    }
}
