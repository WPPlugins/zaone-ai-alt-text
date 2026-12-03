<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which file of an image is sent (a reduced size, to keep the request
 * small), and turning it into base64. Only JPEG, PNG, GIF and WebP are sent.
 * The type is read from the file itself, not from its name.
 */
final class ZAAT_Image {

    const TYPES      = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    const MIN_SIDE   = 512;
    const MAX_SIDE   = 1200;
    const ORIG_SIDE  = 8000;
    const ORIG_BYTES = 4194304; // 4 MB
    const RESIZE_TO  = 1024;
    /** The API takes at most 10 MB of base64 data for one image. */
    const B64_MAX    = 10000000;

    /** Image types that are worth putting in the queue (AVIF may have a JPEG size). */
    const QUEUE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

    /**
     * Decide from the attachment metadata, without reading files.
     *
     * @param array  $meta       _wp_attachment_metadata (width, height, sizes).
     * @param string $orig_mime  Type of the original file.
     * @param int    $orig_bytes Size of the original file.
     * @return array kind: size (with file, mime) / original / resize / unsupported.
     */
    public static function choose($meta, $orig_mime, $orig_bytes) {
        $meta  = is_array($meta) ? $meta : [];
        $best  = null;
        $any   = null;
        $sizes = isset($meta['sizes']) && is_array($meta['sizes']) ? $meta['sizes'] : [];
        foreach ($sizes as $name => $sz) {
            if (!is_array($sz) || empty($sz['file']) || empty($sz['width']) || empty($sz['height'])) {
                continue;
            }
            $mime = isset($sz['mime-type']) ? (string) $sz['mime-type'] : '';
            if (!in_array($mime, self::TYPES, true)) {
                continue;
            }
            $long = max((int) $sz['width'], (int) $sz['height']);
            $cand = ['kind' => 'size', 'name' => (string) $name, 'file' => (string) $sz['file'], 'mime' => $mime, 'long' => $long];
            if ($long >= self::MIN_SIDE && $long <= self::MAX_SIDE && (null === $best || $long > $best['long'])) {
                $best = $cand;
            }
            if (null === $any || $long > $any['long']) {
                $any = $cand;
            }
        }
        if ($best) {
            return $best;
        }
        $orig_long = max(isset($meta['width']) ? (int) $meta['width'] : 0, isset($meta['height']) ? (int) $meta['height'] : 0);
        if (in_array($orig_mime, self::TYPES, true)) {
            if ($orig_long > 0 && $orig_long <= self::ORIG_SIDE && (int) $orig_bytes <= self::ORIG_BYTES) {
                return ['kind' => 'original', 'mime' => $orig_mime, 'long' => $orig_long];
            }
            return ['kind' => 'resize', 'mime' => $orig_mime, 'long' => $orig_long];
        }
        // AVIF, HEIC ... : a JPEG / PNG size of any size is still better than nothing.
        if ($any) {
            return $any;
        }
        return ['kind' => 'unsupported'];
    }

    /**
     * The real type of a file: its first bytes, then the type WordPress noted, then the extension.
     */
    public static function real_mime($path, $noted = '') {
        $mime = function_exists('wp_get_image_mime') ? (string) wp_get_image_mime($path) : '';
        if ('' === $mime) {
            $mime = (string) $noted;
        }
        if ('' === $mime) {
            $type = wp_check_filetype($path);
            $mime = (string) $type['type'];
        }
        return $mime;
    }

    private static function unsupported_error() {
        return new WP_Error('zaat_unsupported', __('This file type is not supported. Only JPEG, PNG, GIF and WebP images can be described.', 'zaone-ai-alt-text'), ['status' => 422]);
    }

    /**
     * Read the chosen file. A size made by WordPress is sent as it is; the
     * original is never sent as it is: it is always saved again (long side at
     * most 1024px), so the camera data (EXIF, GPS) is left out.
     *
     * @return array|WP_Error media_type, data (base64).
     */
    public static function prepare($id) {
        $file = get_attached_file($id);
        if (!$file || !file_exists($file)) {
            return new WP_Error('zaat_no_file', __('The image file was not found on the server. Upload the image again.', 'zaone-ai-alt-text'));
        }
        $mime   = self::real_mime($file, (string) get_post_mime_type($id));
        $meta   = wp_get_attachment_metadata($id);
        $choice = self::choose($meta, $mime, (int) filesize($file));

        if ('unsupported' === $choice['kind']) {
            return self::unsupported_error();
        }
        if ('size' === $choice['kind']) {
            $path = path_join(dirname($file), $choice['file']);
            if (file_exists($path)) {
                $real = self::real_mime($path, $choice['mime']);
                if (!in_array($real, self::TYPES, true)) {
                    return self::unsupported_error();
                }
                $out = self::encode($path, $real);
                // The API takes at most 10 MB of base64 for one image.
                if (is_array($out) && strlen($out['data']) > self::B64_MAX) {
                    return self::resized($path, $real);
                }
                return $out;
            }
            $choice = self::choose(['width' => isset($meta['width']) ? $meta['width'] : 0, 'height' => isset($meta['height']) ? $meta['height'] : 0], $mime, (int) filesize($file));
            if ('unsupported' === $choice['kind']) {
                return self::unsupported_error();
            }
        }
        if (!in_array($mime, self::TYPES, true)) {
            return self::unsupported_error();
        }
        return self::resized($file, 'original' === $choice['kind'] ? $mime : 'image/jpeg');
    }

    /** Prefer GD: it always leaves the camera data out when it saves again. */
    public static function prefer_gd($editors) {
        $editors = (array) $editors;
        if (in_array('WP_Image_Editor_GD', $editors, true)) {
            $editors = array_values(array_unique(array_merge(['WP_Image_Editor_GD'], $editors)));
        }
        return $editors;
    }

    /**
     * A temporary copy saved again (long side at most 1024px; smaller images
     * keep their size), deleted right after it is read — also when it fails.
     */
    private static function resized($file, $mime = 'image/jpeg') {
        if (!wp_image_editor_supports()) {
            return new WP_Error('zaat_no_editor', __('Images cannot be made smaller on this server, so they cannot be sent (GD or Imagick is needed).', 'zaone-ai-alt-text'));
        }
        $fail = new WP_Error('zaat_resize', __('The image is too large to send and could not be made smaller on this server.', 'zaone-ai-alt-text'));
        add_filter('wp_image_editors', [__CLASS__, 'prefer_gd']);
        $editor = wp_get_image_editor($file);
        remove_filter('wp_image_editors', [__CLASS__, 'prefer_gd']);
        if (is_wp_error($editor)) {
            return $fail;
        }
        if (!in_array($mime, self::TYPES, true) || !$editor->supports_mime_type($mime)) {
            $mime = 'image/jpeg';
        }
        $size = $editor->get_size();
        $long = max((int) $size['width'], (int) $size['height']);
        if ($long > self::RESIZE_TO) {
            $editor->resize(self::RESIZE_TO, self::RESIZE_TO, false);
        } elseif (!($editor instanceof WP_Image_Editor_GD) && $long > 1) {
            // Other editors keep the camera data unless they resize: one pixel less.
            $editor->resize(max(1, (int) $size['width'] - 1), max(1, (int) $size['height'] - 1), false);
        }
        $ext   = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        $base  = wp_tempnam('zaat-resize');
        $tmp   = $base . '.' . $ext[$mime];
        $saved = null;
        try {
            $saved = $editor->save($tmp, $mime);
            if (is_wp_error($saved) || empty($saved['path'])) {
                return $fail;
            }
            $out = self::encode($saved['path'], $mime);
            if (is_array($out) && strlen($out['data']) > self::B64_MAX) {
                return $fail;
            }
            return $out;
        } finally {
            foreach ([$base, $tmp, is_array($saved) && !empty($saved['path']) ? $saved['path'] : ''] as $f) {
                if ('' !== $f && file_exists($f)) {
                    wp_delete_file($f);
                }
            }
        }
    }

    private static function encode($path, $mime) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of the media library
        $bin = file_get_contents($path);
        if (false === $bin || '' === $bin) {
            return new WP_Error('zaat_no_file', __('The image file was not found on the server. Upload the image again.', 'zaone-ai-alt-text'));
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the API takes the image as base64
        return ['media_type' => $mime, 'data' => base64_encode($bin)];
    }

    /** Whether the type can be sent at all (for the buttons). */
    public static function supported($id) {
        $mime = (string) get_post_mime_type($id);
        if (in_array($mime, self::TYPES, true)) {
            return true;
        }
        if ('image/avif' === $mime || 'image/heic' === $mime) {
            return 'unsupported' !== self::choose(wp_get_attachment_metadata($id), $mime, 0)['kind'];
        }
        return false;
    }
}
