<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Media → "Alt text": two tabs. "Generate" (the summary cards, the
 * first-run steps, "Generate for all" and the texts waiting for a check) and
 * "Settings" (the key, the model, the language ... and one info box). Nothing
 * is shown outside this plugin's own screens.
 */
final class ZAAT_Admin {

    const PAGE  = 'zaat';
    const GROUP = 'zaat_settings_group';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'register']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_filter('plugin_action_links_' . plugin_basename(ZAAT_FILE), [__CLASS__, 'action_links']);
    }

    public static function register() {
        register_setting(self::GROUP, ZAAT_Settings::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => ['ZAAT_Settings', 'sanitize'],
            'default'           => ZAAT_Settings::defaults(),
            'show_in_rest'      => false,
        ]);
    }

    /** Nonce of the plugin's own URL arguments (the tab of this screen, the alt text filter of the media list). */
    const VIEW_NONCE     = 'zaat_view';
    const VIEW_NONCE_ARG = '_zaatnonce';

    public static function url($args = []) {
        if ($args) {
            $args[self::VIEW_NONCE_ARG] = wp_create_nonce(self::VIEW_NONCE);
        }
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('upload.php'));
    }

    /** The media list (list mode) filtered by alt text: "missing" or "unconfirmed". */
    public static function list_url($filter) {
        return add_query_arg(['mode' => 'list', 'zaat' => $filter, self::VIEW_NONCE_ARG => wp_create_nonce(self::VIEW_NONCE)], admin_url('upload.php'));
    }

    /**
     * An argument of the plugin's URLs, or $default. Read only for a user who can upload files and with a
     * valid nonce of url(), list_url() or the filter of the media list; without it (a bookmark, an old link)
     * the screen shows its default view.
     */
    public static function query_arg($key, $default = '') {
        if (!current_user_can('upload_files') || !isset($_GET[self::VIEW_NONCE_ARG], $_GET[$key]) || !is_string($_GET[$key])) {
            return $default;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET[self::VIEW_NONCE_ARG])), self::VIEW_NONCE)) {
            return $default;
        }
        return sanitize_text_field(wp_unslash($_GET[$key]));
    }

    public static function menu() {
        add_media_page(
            __('Alternative text', 'zaone-ai-alt-text'),
            __('Alt text', 'zaone-ai-alt-text'),
            'upload_files',
            self::PAGE,
            [__CLASS__, 'render']
        );
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Open', 'zaone-ai-alt-text') . '</a>');
        return $links;
    }

    public static function service_url() {
        $locale = function_exists('get_user_locale') ? get_user_locale() : get_locale();
        if (0 === strpos((string) $locale, 'ja')) {
            return 'https://zone-web.jp/services/?utm_source=zaone-ai-alt-text&utm_medium=plugin&utm_campaign=settings';
        }
        return 'https://zone-web.jp/en/';
    }

    public static function enqueue($hook) {
        if ('media_page_' . self::PAGE !== $hook) {
            return;
        }
        wp_enqueue_style('zaat-admin', ZAAT_URL . 'assets/admin.css', [], ZAAT_VERSION);
        ZAAT_Media::common();
        wp_enqueue_script('zaat-bulk', ZAAT_URL . 'assets/admin-bulk.js', ['zaat-common'], ZAAT_VERSION, true);
    }

    /** Singular and plural of one text (from _n_noop()), for the scripts: they choose by the number. */
    private static function plural($noop) {
        return [translate_nooped_plural($noop, 1, 'zaone-ai-alt-text'), translate_nooped_plural($noop, 2, 'zaone-ai-alt-text')];
    }

    /** Words of the three scripts (passed with wp_localize_script). */
    public static function strings() {
        return [
            'generate'     => __('Generate with AI', 'zaone-ai-alt-text'),
            'regenerate'   => __('Regenerate with AI', 'zaone-ai-alt-text'),
            'working'      => __('Writing…', 'zaone-ai-alt-text'),
            'done'         => __('Written by AI. Check it and edit it if needed.', 'zaone-ai-alt-text'),
            'undo'         => __('Undo', 'zaone-ai-alt-text'),
            'markDeco'     => __('Mark as decorative (leave empty)', 'zaone-ai-alt-text'),
            'decoDone'     => __('Judged decorative: the text is left empty.', 'zaone-ai-alt-text'),
            /* translators: %s: words written in the image */
            'visible'      => __('Text in the image: %s', 'zaone-ai-alt-text'),
            'undone'       => __('Back to the previous text.', 'zaone-ai-alt-text'),
            'editNote'     => __('Already saved to the image. If you change the text, press "Update".', 'zaone-ai-alt-text'),
            'noKey'        => __('Enter the API key on the Settings tab first.', 'zaone-ai-alt-text'),
            'openSettings' => __('Open the Settings tab', 'zaone-ai-alt-text'),
            'error'        => __('Something went wrong. Reload the page and try again.', 'zaone-ai-alt-text'),
            'autoWorking'  => __('Writing alt text…', 'zaone-ai-alt-text'),
            'autoDone'     => __('Alt text written (not checked)', 'zaone-ai-alt-text'),
            'autoFailed'   => __('Alt text not written', 'zaone-ai-alt-text'),
            /* translators: %d: number of images */
            'run'          => self::plural(_n_noop('Generate for %d image', 'Generate for %d images', 'zaone-ai-alt-text')),
            'none'         => __('There are no images without alternative text here.', 'zaone-ai-alt-text'),
            /* translators: 1: number of images, 2: images left today */
            'plan'         => self::plural(_n_noop('%1$d image will be described. Today\'s limit: %2$d left.', '%1$d images will be described. Today\'s limit: %2$d left.', 'zaone-ai-alt-text')),
            /* translators: 1: number of images, 2: images left today */
            'planOver'     => self::plural(_n_noop('%1$d image has no text, but today\'s limit has %2$d left: the first %2$d will be described.', '%1$d images have no text, but today\'s limit has %2$d left: the first %2$d will be described.', 'zaone-ai-alt-text')),
            /* translators: %d: number of images */
            'cannot'       => self::plural(_n_noop('%d more image cannot be written by AI (a file type such as SVG, or content restrictions). Write those by hand.', '%d more images cannot be written by AI (file types such as SVG, or content restrictions). Write those by hand.', 'zaone-ai-alt-text')),
            /* translators: %d: number of images */
            'cardCannot'   => self::plural(_n_noop('of which %d cannot be written by AI', 'of which %d cannot be written by AI', 'zaone-ai-alt-text')),
            'limitZero'    => __('Today\'s limit has been reached. It starts again tomorrow, or you can raise it on the Settings tab.', 'zaone-ai-alt-text'),
            'loading'      => __('Counting the images…', 'zaone-ai-alt-text'),
            /* translators: 1: images done, 2: all images */
            'progress'     => self::plural(_n_noop('%1$d / %2$d image', '%1$d / %2$d images', 'zaone-ai-alt-text')),
            /* translators: %d: minutes */
            'left'         => __('about %d min left', 'zaone-ai-alt-text'),
            'leftLess'     => __('less than a minute left', 'zaone-ai-alt-text'),
            'pause'        => __('Pause', 'zaone-ai-alt-text'),
            'resume'       => __('Continue', 'zaone-ai-alt-text'),
            'stop'         => __('Stop', 'zaone-ai-alt-text'),
            'pausing'      => __('Pausing after this image…', 'zaone-ai-alt-text'),
            'paused'       => __('Paused. Press "Continue" to go on.', 'zaone-ai-alt-text'),
            'stopped'      => __('The texts written so far are kept; press the button again to continue.', 'zaone-ai-alt-text'),
            /* translators: %d: seconds */
            'retrying'     => self::plural(_n_noop('Busy: this image is sent again in %d second… ("Stop" works while waiting.)', 'Busy: this image is sent again in %d seconds… ("Stop" works while waiting.)', 'zaone-ai-alt-text')),
            'finished'     => __('Finished.', 'zaone-ai-alt-text'),
            /* translators: 1: images done, 2: all images */
            'stoppedAt'    => self::plural(_n_noop('Stopped at %1$d of %2$d image.', 'Stopped at %1$d of %2$d images.', 'zaone-ai-alt-text')),
            /* translators: 1: written, 2: decorative, 3: failed, 4: skipped */
            'summary'      => __('%1$d written, %2$d decorative, %3$d failed, %4$d skipped.', 'zaone-ai-alt-text'),
            'next'         => __('Next: read the new texts with their images under "Waiting for your check" and press "Checked".', 'zaone-ai-alt-text'),
            'blockNote'    => __('Alternative text typed directly into an Image block is separate. If it is left empty, the text of the media library is added when the page is shown (Settings).', 'zaone-ai-alt-text'),
            /* translators: 1: number of images, 2: reason */
            'why'          => __('%1$d × %2$s', 'zaone-ai-alt-text'),
            'stOk'         => __('Written', 'zaone-ai-alt-text'),
            'stDeco'       => __('Decorative', 'zaone-ai-alt-text'),
            'stFail'       => __('Failed', 'zaone-ai-alt-text'),
            'stSkip'       => __('Skipped', 'zaone-ai-alt-text'),
            'stWait'       => __('Waiting', 'zaone-ai-alt-text'),
            'stNow'        => __('Writing…', 'zaone-ai-alt-text'),
            'again'        => __('Try again', 'zaone-ai-alt-text'),
            'confirm'      => __('Checked', 'zaone-ai-alt-text'),
            'confirmed'    => __('Checked. It leaves this list next time.', 'zaone-ai-alt-text'),
            'saving'       => __('Saving…', 'zaone-ai-alt-text'),
            'saved'        => __('Saved. It counts as checked.', 'zaone-ai-alt-text'),
            /* translators: %s: file name */
            'editLabel'    => __('Alternative text of %s', 'zaone-ai-alt-text'),
            /* translators: %s: file name */
            'enlarge'      => __('Show %s larger', 'zaone-ai-alt-text'),
            'closeBig'     => __('Close', 'zaone-ai-alt-text'),
            'checking'     => __('Checking…', 'zaone-ai-alt-text'),
            'keyShape'     => __('An API key usually starts with "sk-ant-" and has no spaces. Check it (it can still be saved).', 'zaone-ai-alt-text'),
            'limitRange'   => __('Enter a number from 1 to 5000.', 'zaone-ai-alt-text'),
            /* translators: %d: number of images checked */
            'allChecked'   => self::plural(_n_noop('%d text was marked as checked.', '%d texts were marked as checked.', 'zaone-ai-alt-text')),
            'blockPanel'   => __('Alternative text by AI', 'zaone-ai-alt-text'),
            'blockBoth'    => __('Also save it to the image in the media library', 'zaone-ai-alt-text'),
            'blockBothHelp' => __('On: the text goes into this block and into the media library (used the next time the image is added). Off: this block only.', 'zaone-ai-alt-text'),
            'blockOnlyLibrary' => __('Only images from the media library can be described. Replace the image with one from the media library first.', 'zaone-ai-alt-text'),
            'useLibrary'   => __('Use the text of the media library', 'zaone-ai-alt-text'),
            /* translators: %s: the alternative text saved in the media library */
            'libraryHas'   => __('The media library already has a text for this image (no AI needed): %s', 'zaone-ai-alt-text'),
            'libraryDone'  => __('The text of the media library was put into this block.', 'zaone-ai-alt-text'),
            'labels'       => ZAAT_Media::labels(),
        ];
    }

    // -----------------------------------------------------------------
    // Screen
    // -----------------------------------------------------------------

    public static function render() {
        if (!current_user_can('upload_files')) {
            return;
        }
        $tab = sanitize_key(self::query_arg('tab', 'generate'));
        $tab = 'settings' === $tab && current_user_can('manage_options') ? 'settings' : 'generate';
        $tabs = ['generate' => __('Generate', 'zaone-ai-alt-text')];
        if (current_user_can('manage_options')) {
            $tabs['settings'] = __('Settings', 'zaone-ai-alt-text');
        }
        ?>
        <div class="wrap zaat-wrap">
            <h1><?php esc_html_e('Alternative text', 'zaone-ai-alt-text'); ?></h1>
            <p class="zaat-lead"><?php esc_html_e('Alternative text (alt) describes an image for people who cannot see it, and for image search. Claude writes it; you check it.', 'zaone-ai-alt-text'); ?></p>
            <?php settings_errors(ZAAT_Settings::OPTION); ?>
            <nav class="nav-tab-wrapper zaat-tabs" aria-label="<?php esc_attr_e('Sections of this screen', 'zaone-ai-alt-text'); ?>">
                <?php foreach ($tabs as $key => $title) : ?>
                    <a href="<?php echo esc_url(self::url('generate' === $key ? [] : ['tab' => $key])); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html($title); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php
            if ('settings' === $tab) {
                self::tab_settings();
            } else {
                self::tab_generate();
            }
            ?>
        </div>
        <?php
    }

    private static function cards() {
        $c    = ZAAT_State::counts();
        $list = admin_url('upload.php?mode=list');
        $rows = [
            ['total', __('Images', 'zaone-ai-alt-text'), $list . '&post_mime_type=image', ''],
            ['missing', __('Without alternative text', 'zaone-ai-alt-text'), self::list_url('missing'), 'zaat-card-missing'],
            ['unconfirmed', __('Written by AI, not checked', 'zaone-ai-alt-text'), self::list_url('unconfirmed'), 'zaat-card-ai'],
        ];
        echo '<ul class="zaat-cards">';
        foreach ($rows as $r) {
            $sub = '';
            if ('missing' === $r[0]) {
                $cannot = self::plural(/* translators: %d: number of images */ _n_noop('of which %d cannot be written by AI', 'of which %d cannot be written by AI', 'zaone-ai-alt-text'));
                $sub    = '<span class="zaat-card-sub" data-sub="cannot"' . ($c['cannot'] ? '' : ' hidden') . '>' . esc_html(sprintf($cannot[1 === (int) $c['cannot'] ? 0 : 1], (int) $c['cannot'])) . '</span>';
            }
            printf(
                '<li class="zaat-card %1$s"><a href="%2$s"><span class="zaat-card-num" data-count="%3$s">%4$s</span><span class="zaat-card-label">%5$s</span>%6$s</a></li>',
                esc_attr($r[3]),
                esc_url($r[2]),
                esc_attr($r[0]),
                esc_html(number_format_i18n($c[$r[0]])),
                esc_html($r[1]),
                $sub // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
            );
        }
        echo '</ul>';
    }

    private static function no_key_reason() {
        if (ZAAT_Settings::has_key()) {
            return;
        }
        echo '<span class="description zaat-reason">' . esc_html__('You can use this after step 1 (the API key on the Settings tab).', 'zaone-ai-alt-text') . '</span>';
    }

    private static function tab_generate() {
        $has_key = ZAAT_Settings::has_key();
        $queue   = ZAAT_State::queue('all', 0, 1);
        self::cards();

        if (!$has_key || !get_option('zaat_made')) {
            $first = $queue['ids'] ? $queue['ids'][0] : 0;
            ?>
            <section class="zaat-start" id="zaat-start" aria-labelledby="zaat-start-title">
                <h2 id="zaat-start-title"><?php esc_html_e('Getting started: 3 steps', 'zaone-ai-alt-text'); ?></h2>
                <ol class="zaat-steps">
                    <li class="<?php echo $has_key ? 'is-done' : ''; ?>">
                        <span class="zaat-step-no" aria-hidden="true">1</span>
                        <div class="zaat-step-body">
                            <strong><?php esc_html_e('Enter your API key', 'zaone-ai-alt-text'); ?></strong>
                            <?php if ($has_key) : ?>
                                <span class="zaat-ok"><?php esc_html_e('Done: a key is saved.', 'zaone-ai-alt-text'); ?></span>
                            <?php else : ?>
                                <p><?php esc_html_e('Claude writes the texts with your own Anthropic account. Create a key in the Anthropic Console and paste it on the Settings tab. A paid account is needed; the usage fees follow Anthropic\'s pricing.', 'zaone-ai-alt-text'); ?></p>
                                <p>
                                    <?php if (current_user_can('manage_options')) : ?>
                                        <a class="button button-primary" href="<?php echo esc_url(self::url(['tab' => 'settings'])); ?>#zaat-key"><?php esc_html_e('Enter the API key', 'zaone-ai-alt-text'); ?></a>
                                    <?php else : ?>
                                        <span class="zaat-reason"><?php esc_html_e('Ask an administrator of this site to enter the key.', 'zaone-ai-alt-text'); ?></span>
                                    <?php endif; ?>
                                    <a href="https://platform.claude.com/" target="_blank" rel="noopener"><?php esc_html_e('Anthropic Console', 'zaone-ai-alt-text'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'zaone-ai-alt-text'); ?></span></a>
                                </p>
                            <?php endif; ?>
                        </div>
                    </li>
                    <li class="zaat-step-try">
                        <span class="zaat-step-no" aria-hidden="true">2</span>
                        <div class="zaat-step-body">
                            <strong><?php esc_html_e('Try one image', 'zaone-ai-alt-text'); ?></strong>
                            <?php if ($first) : ?>
                                <?php $row = ZAAT_REST::row($first); ?>
                                <div class="zaat-try" data-id="<?php echo esc_attr((string) $first); ?>">
                                    <?php if ($row['thumb']) : ?>
                                        <img src="<?php echo esc_url($row['thumb']); ?>" alt="" width="64" height="64" class="zaat-thumb">
                                    <?php endif; ?>
                                    <div>
                                        <p class="zaat-try-name"><?php echo esc_html(sprintf(/* translators: %s: file name */ __('The newest image without text: %s', 'zaone-ai-alt-text'), $row['name'])); ?></p>
                                        <button type="button" class="button button-primary zaat-try-btn"<?php echo $has_key ? '' : ' aria-disabled="true" disabled'; ?> aria-describedby="zaat-try-reason"><?php esc_html_e('Try this image', 'zaone-ai-alt-text'); ?></button>
                                        <span id="zaat-try-reason"><?php self::no_key_reason(); ?></span>
                                        <div class="zaat-try-result" role="status" aria-live="polite"></div>
                                        <div class="zaat-try-alert" role="alert"></div>
                                    </div>
                                </div>
                            <?php else : ?>
                                <p><?php esc_html_e('Every image already has alternative text. Upload an image, then try it here or in the media details.', 'zaone-ai-alt-text'); ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                    <li>
                        <span class="zaat-step-no" aria-hidden="true">3</span>
                        <div class="zaat-step-body">
                            <strong><?php esc_html_e('Fill in the rest', 'zaone-ai-alt-text'); ?></strong>
                            <p>
                                <?php if (current_user_can('edit_others_posts')) : ?>
                                    <?php if ($has_key) : ?>
                                        <a class="button" href="#zaat-bulk"><?php esc_html_e('Generate for all', 'zaone-ai-alt-text'); ?></a>
                                    <?php else : ?>
                                        <button type="button" class="button" disabled aria-disabled="true" aria-describedby="zaat-rest-reason"><?php esc_html_e('Generate for all', 'zaone-ai-alt-text'); ?></button>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (current_user_can('manage_options')) : ?>
                                    <?php if ($has_key) : ?>
                                        <a class="button" href="<?php echo esc_url(self::url(['tab' => 'settings'])); ?>#zaat-auto"><?php esc_html_e('Turn on "automatic on upload"', 'zaone-ai-alt-text'); ?></a>
                                    <?php else : ?>
                                        <button type="button" class="button" disabled aria-disabled="true" aria-describedby="zaat-rest-reason"><?php esc_html_e('Turn on "automatic on upload"', 'zaone-ai-alt-text'); ?></button>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <span id="zaat-rest-reason"><?php self::no_key_reason(); ?></span>
                            </p>
                        </div>
                    </li>
                </ol>
            </section>
            <?php
        }

        if (current_user_can('edit_others_posts')) {
            self::bulk($queue['total'], $has_key);
        }
        self::review();
    }

    /** Pages and months that have images without text (for the filter of "Generate for all"). */
    private static function scopes() {
        $q = ZAAT_State::queue('all', 0, 500);
        $parents = [];
        $months  = [];
        foreach ($q['ids'] as $id) {
            $p = get_post($id);
            if (!$p) {
                continue;
            }
            if ($p->post_parent && !isset($parents[$p->post_parent])) {
                $parent = get_post($p->post_parent);
                if ($parent && current_user_can('read_post', $parent->ID)) {
                    $parents[$p->post_parent] = '' !== $parent->post_title ? $parent->post_title : __('(no title)', 'zaone-ai-alt-text');
                }
            }
            $m = mysql2date('Y-m', $p->post_date);
            if (!isset($months[$m])) {
                $months[$m] = mysql2date(_x('F Y', 'month of the upload', 'zaone-ai-alt-text'), $p->post_date);
            }
        }
        return [$parents, $months];
    }

    private static function bulk($total, $has_key) {
        list($parents, $months) = self::scopes();
        $left = ZAAT_Settings::remaining();
        ?>
        <section class="zaat-box zaat-bulk" id="zaat-bulk" aria-labelledby="zaat-bulk-title" tabindex="-1">
            <h2 id="zaat-bulk-title"><?php esc_html_e('Generate for all images without alternative text', 'zaone-ai-alt-text'); ?></h2>
            <p class="description"><?php esc_html_e('Images that already have alternative text are never changed here (to rewrite one, use "Regenerate with AI" on that image). Each image is sent one at a time from this page.', 'zaone-ai-alt-text'); ?></p>
            <p class="zaat-scope">
                <label for="zaat-scope"><?php esc_html_e('Images', 'zaone-ai-alt-text'); ?></label>
                <select id="zaat-scope">
                    <option value="all"><?php esc_html_e('All images', 'zaone-ai-alt-text'); ?></option>
                    <?php if ($parents) : ?>
                        <optgroup label="<?php esc_attr_e('Attached to', 'zaone-ai-alt-text'); ?>">
                            <?php foreach ($parents as $pid => $title) : ?>
                                <option value="<?php echo esc_attr('post:' . $pid); ?>"><?php echo esc_html(wp_html_excerpt($title, 60, '…')); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                    <?php if ($months) : ?>
                        <optgroup label="<?php esc_attr_e('Uploaded in', 'zaone-ai-alt-text'); ?>">
                            <?php foreach ($months as $ym => $label) : ?>
                                <option value="<?php echo esc_attr('month:' . $ym); ?>"><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
            </p>
            <p class="zaat-plan" id="zaat-plan" data-total="<?php echo esc_attr((string) $total); ?>" data-left="<?php echo esc_attr((string) $left); ?>">
                <?php
                if (0 === $total) {
                    esc_html_e('There are no images without alternative text here.', 'zaone-ai-alt-text');
                } elseif ($left <= 0) {
                    esc_html_e('Today\'s limit has been reached. It starts again tomorrow, or you can raise it on the Settings tab.', 'zaone-ai-alt-text');
                } elseif ($total > $left) {
                    /* translators: 1: number of images, 2: images left today */
                    echo esc_html(sprintf(_n('%1$d image has no text, but today\'s limit has %2$d left: the first %2$d will be described.', '%1$d images have no text, but today\'s limit has %2$d left: the first %2$d will be described.', $total, 'zaone-ai-alt-text'), $total, $left));
                } else {
                    /* translators: 1: number of images, 2: images left today */
                    echo esc_html(sprintf(_n('%1$d image will be described. Today\'s limit: %2$d left.', '%1$d images will be described. Today\'s limit: %2$d left.', $total, 'zaone-ai-alt-text'), $total, $left));
                }
                ?>
            </p>
            <?php $cannot = (int) ZAAT_State::counts()['cannot']; ?>
            <p class="zaat-cannot description"<?php echo $cannot ? '' : ' hidden'; ?>>
                <span class="zaat-cannot-text"><?php echo esc_html(sprintf(/* translators: %d: number of images */ _n('%d more image cannot be written by AI (a file type such as SVG, or content restrictions). Write those by hand.', '%d more images cannot be written by AI (file types such as SVG, or content restrictions). Write those by hand.', $cannot, 'zaone-ai-alt-text'), $cannot)); ?></span>
                <a href="<?php echo esc_url(self::list_url('missing')); ?>"><?php esc_html_e('Show the images without text in the list', 'zaone-ai-alt-text'); ?></a>
            </p>
            <?php if (current_user_can('manage_options')) : ?>
                <p class="zaat-limit-link"<?php echo $left <= 0 ? '' : ' hidden'; ?>><a href="<?php echo esc_url(self::url(['tab' => 'settings'])); ?>#zaat-limit"><?php esc_html_e('Open the Settings tab', 'zaone-ai-alt-text'); ?></a></p>
            <?php endif; ?>
            <p class="zaat-actions">
                <?php
                $n     = min($total, $left);
                $label = $n > 0 ? $n : $total;
                ?>
                <button type="button" class="button button-primary zaat-run"<?php echo ($has_key && $n > 0) ? '' : ' disabled aria-disabled="true"'; ?> aria-describedby="zaat-plan zaat-run-reason">
                    <?php
                    /* translators: %d: number of images */
                    echo esc_html(sprintf(_n('Generate for %d image', 'Generate for %d images', $label, 'zaone-ai-alt-text'), $label));
                    ?>
                </button>
                <button type="button" class="button zaat-pause" hidden><?php esc_html_e('Pause', 'zaone-ai-alt-text'); ?></button>
                <button type="button" class="button zaat-stop" hidden><?php esc_html_e('Stop', 'zaone-ai-alt-text'); ?></button>
                <span id="zaat-run-reason"><?php self::no_key_reason(); ?></span>
            </p>
            <div class="zaat-progress-wrap" hidden>
                <div class="zaat-progress" role="progressbar" aria-labelledby="zaat-progress-text" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
                <p class="zaat-progress-text" id="zaat-progress-text"></p>
                <p class="description zaat-keep-open"><?php esc_html_e('Keep this page open while it runs. If you close it, it stops; the texts written so far are kept.', 'zaone-ai-alt-text'); ?></p>
            </div>
            <div class="zaat-bulk-msg" role="status" aria-live="polite" tabindex="-1"></div>
            <div class="zaat-bulk-alert" role="alert"></div>
            <table class="widefat zaat-table zaat-bulk-table" hidden>
                <thead><tr>
                    <th scope="col" class="zaat-col-thumb"><span class="screen-reader-text"><?php esc_html_e('Image', 'zaone-ai-alt-text'); ?></span></th>
                    <th scope="col"><?php esc_html_e('File', 'zaone-ai-alt-text'); ?></th>
                    <th scope="col"><?php esc_html_e('Result', 'zaone-ai-alt-text'); ?></th>
                    <th scope="col"><?php esc_html_e('Alternative text', 'zaone-ai-alt-text'); ?></th>
                    <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'zaone-ai-alt-text'); ?></span></th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </section>
        <?php
    }

    private static function review() {
        $rows = array_map(['ZAAT_REST', 'row'], ZAAT_State::unconfirmed(50));
        ?>
        <section class="zaat-box zaat-review" aria-labelledby="zaat-review-title">
            <h2 id="zaat-review-title"><?php esc_html_e('Waiting for your check', 'zaone-ai-alt-text'); ?></h2>
            <p class="zaat-empty"<?php echo $rows ? ' hidden' : ''; ?>><?php esc_html_e('Nothing is waiting for your check.', 'zaone-ai-alt-text'); ?></p>
            <div class="zaat-review-body"<?php echo $rows ? '' : ' hidden'; ?>>
                <p class="description"><?php esc_html_e('Texts the AI wrote, newest first (up to 50). Read each one with the image (press the picture to see it larger): edit it in place (it is saved when you leave the field), or press "Checked".', 'zaone-ai-alt-text'); ?></p>
                <p><button type="button" class="button zaat-confirm-all"><?php esc_html_e('Mark all shown as checked', 'zaone-ai-alt-text'); ?></button></p>
                <div class="zaat-review-msg" role="status" aria-live="polite"></div>
                <table class="widefat zaat-table zaat-review-table" data-rows="<?php echo esc_attr(wp_json_encode($rows)); ?>">
                    <thead><tr>
                        <th scope="col" class="zaat-col-thumb"><span class="screen-reader-text"><?php esc_html_e('Image', 'zaone-ai-alt-text'); ?></span></th>
                        <th scope="col"><?php esc_html_e('File', 'zaone-ai-alt-text'); ?></th>
                        <th scope="col"><?php esc_html_e('Alternative text', 'zaone-ai-alt-text'); ?></th>
                        <th scope="col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'zaone-ai-alt-text'); ?></span></th>
                    </tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </section>
        <?php
    }

    // -----------------------------------------------------------------
    // Settings tab
    // -----------------------------------------------------------------

    private static function name($key) {
        return ZAAT_Settings::OPTION . '[' . $key . ']';
    }

    private static function key_state() {
        $st = ZAAT_Settings::key_status();
        if (!ZAAT_Settings::has_key()) {
            return '';
        }
        if (empty($st['code'])) {
            return '<span class="zaat-key-state">' . esc_html__('Not checked yet.', 'zaone-ai-alt-text') . '</span>';
        }
        $msg  = ZAAT_Settings::key_message($st['code'], isset($st['http']) ? (int) $st['http'] : 0);
        $when = !empty($st['checked_at']) ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $st['checked_at']) : '';
        return '<span class="zaat-key-state ' . ('ok' === $st['code'] ? 'is-ok' : 'is-bad') . '">' . esc_html($msg)
            /* translators: %s: date and time */
            . ($when ? ' <span class="zaat-muted">' . esc_html(sprintf(__('(checked %s)', 'zaone-ai-alt-text'), $when)) . '</span>' : '') . '</span>';
    }

    private static function tab_settings() {
        $s      = ZAAT_Settings::get();
        $source = ZAAT_Settings::key_source();
        $u      = ZAAT_Settings::usage();
        $models = [
            'claude-opus-5-5'   => __('Best with detailed photos and images with words. Recommended.', 'zaone-ai-alt-text'),
            'claude-sonnet-5-5' => __('A little less detail, quicker.', 'zaone-ai-alt-text'),
            'claude-haiku-5-5'  => __('For simple images and many images at once.', 'zaone-ai-alt-text'),
        ];
        $names = ZAAT_Settings::model_names();
        ?>
        <form method="post" action="options.php" class="zaat-form" novalidate>
            <?php settings_fields(self::GROUP); ?>
            <fieldset class="zaat-fieldset" id="zaat-key">
                <legend><?php esc_html_e('API key', 'zaone-ai-alt-text'); ?></legend>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="zaat-key-input"><?php esc_html_e('Anthropic API key', 'zaone-ai-alt-text'); ?></label></th>
                        <td>
                            <?php if ('constant' === $source) : ?>
                                <input type="password" id="zaat-key-input" class="regular-text" disabled value="" placeholder="<?php esc_attr_e('Set in wp-config.php', 'zaone-ai-alt-text'); ?>" aria-describedby="zaat-key-help">
                                <p class="description" id="zaat-key-help"><?php esc_html_e('The key is set by ZAAT_API_KEY in wp-config.php.', 'zaone-ai-alt-text'); ?></p>
                            <?php else : ?>
                                <input type="password" id="zaat-key-input" class="regular-text zaat-key" name="<?php echo esc_attr(self::name('api_key_new')); ?>" value="" autocomplete="new-password" spellcheck="false"
                                    placeholder="<?php echo 'option' === $source ? esc_attr__('Saved. Only a new key you enter here replaces it.', 'zaone-ai-alt-text') : 'sk-ant-…'; ?>" aria-describedby="zaat-key-help zaat-key-msg">
                                <button type="submit" class="button button-primary zaat-key-save"><?php esc_html_e('Save the key and check it', 'zaone-ai-alt-text'); ?></button>
                                <div class="zaat-msg" id="zaat-key-msg" role="status" aria-live="polite"></div>
                                <p class="description" id="zaat-key-help">
                                    <?php esc_html_e('Create a key in the Anthropic Console (a paid account is needed; the usage fees follow Anthropic\'s pricing).', 'zaone-ai-alt-text'); ?>
                                    <a href="https://platform.claude.com/" target="_blank" rel="noopener"><?php esc_html_e('Anthropic Console', 'zaone-ai-alt-text'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'zaone-ai-alt-text'); ?></span></a>
                                    · <a href="https://www.anthropic.com/pricing" target="_blank" rel="noopener"><?php esc_html_e('Pricing', 'zaone-ai-alt-text'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'zaone-ai-alt-text'); ?></span></a>
                                </p>
                                <?php if ('option' === $source) : ?>
                                    <label class="zaat-check"><input type="checkbox" name="<?php echo esc_attr(self::name('api_key_delete')); ?>" value="1"> <?php esc_html_e('Delete the saved key', 'zaone-ai-alt-text'); ?></label>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ('none' !== $source) : ?>
                                <p class="zaat-key-row">
                                    <button type="button" class="button zaat-check-key"><?php esc_html_e('Check the key', 'zaone-ai-alt-text'); ?></button>
                                    <span class="zaat-key-result" role="status" aria-live="polite"><?php echo wp_kses_post(self::key_state()); ?></span>
                                </p>
                            <?php endif; ?>
                            <p class="description zaat-privacy">
                                <?php esc_html_e('The image (a reduced copy) and its file name, title, caption, description and the title of the page it is attached to are sent to Anthropic (api.anthropic.com). If you handle photos of people, consider mentioning this in your privacy policy. Names of people are never written.', 'zaone-ai-alt-text'); ?>
                                <a href="https://www.anthropic.com/legal/privacy" target="_blank" rel="noopener"><?php esc_html_e('Anthropic Privacy Policy', 'zaone-ai-alt-text'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'zaone-ai-alt-text'); ?></span></a>
                            </p>
                        </td>
                    </tr>
                </table>
            </fieldset>

            <fieldset class="zaat-fieldset">
                <legend><?php esc_html_e('How the texts are written', 'zaone-ai-alt-text'); ?></legend>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Model', 'zaone-ai-alt-text'); ?></th>
                        <td><fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e('Model', 'zaone-ai-alt-text'); ?></legend>
                            <?php foreach ($models as $id => $desc) : ?>
                                <label class="zaat-radio"><input type="radio" name="<?php echo esc_attr(self::name('model')); ?>" value="<?php echo esc_attr($id); ?>" <?php checked($s['model'], $id); ?>>
                                    <strong><?php echo esc_html($names[$id]); ?></strong> — <?php echo esc_html($desc); ?> <span class="zaat-model-id"><?php echo esc_html($id); ?></span></label>
                            <?php endforeach; ?>
                        </fieldset></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="zaat-language"><?php esc_html_e('Language of the texts', 'zaone-ai-alt-text'); ?></label></th>
                        <td><select id="zaat-language" name="<?php echo esc_attr(self::name('language')); ?>">
                            <option value="site" <?php selected($s['language'], 'site'); ?>><?php esc_html_e('Same as the site', 'zaone-ai-alt-text'); ?></option>
                            <option value="ja" <?php selected($s['language'], 'ja'); ?>><?php esc_html_e('Japanese', 'zaone-ai-alt-text'); ?></option>
                            <option value="en" <?php selected($s['language'], 'en'); ?>><?php esc_html_e('English', 'zaone-ai-alt-text'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('"Same as the site": Japanese when the site language is Japanese, English otherwise.', 'zaone-ai-alt-text'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Length', 'zaone-ai-alt-text'); ?></th>
                        <td><fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e('Length', 'zaone-ai-alt-text'); ?></legend>
                            <label class="zaat-radio"><input type="radio" name="<?php echo esc_attr(self::name('length')); ?>" value="standard" <?php checked($s['length'], 'standard'); ?>> <?php esc_html_e('Standard (about 125 characters; 80 in Japanese)', 'zaone-ai-alt-text'); ?></label>
                            <label class="zaat-radio"><input type="radio" name="<?php echo esc_attr(self::name('length')); ?>" value="short" <?php checked($s['length'], 'short'); ?>> <?php esc_html_e('Short (about 60 characters; 40 in Japanese)', 'zaone-ai-alt-text'); ?></label>
                        </fieldset></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Context', 'zaone-ai-alt-text'); ?></th>
                        <td><label class="zaat-check"><input type="checkbox" name="<?php echo esc_attr(self::name('context')); ?>" value="1" <?php checked(1, (int) $s['context']); ?> aria-describedby="zaat-context-help"> <?php esc_html_e('Use the text around the image', 'zaone-ai-alt-text'); ?></label>
                            <p class="description" id="zaat-context-help"><?php esc_html_e('The title, caption and description of the image and the title of the page it is attached to are also sent. The file name is always sent. The current alternative text is never sent.', 'zaone-ai-alt-text'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Decorative images', 'zaone-ai-alt-text'); ?></th>
                        <td><fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e('Decorative images', 'zaone-ai-alt-text'); ?></legend>
                            <label class="zaat-radio"><input type="radio" name="<?php echo esc_attr(self::name('decorative')); ?>" value="empty" <?php checked($s['decorative'], 'empty'); ?>> <?php esc_html_e('Leave the text empty (recommended: screen readers skip them)', 'zaone-ai-alt-text'); ?></label>
                            <label class="zaat-radio"><input type="radio" name="<?php echo esc_attr(self::name('decorative')); ?>" value="describe" <?php checked($s['decorative'], 'describe'); ?>> <?php esc_html_e('Still write a short description', 'zaone-ai-alt-text'); ?></label>
                            <p class="description"><?php esc_html_e('Dividers, background textures and ornaments that carry no meaning.', 'zaone-ai-alt-text'); ?></p>
                        </fieldset></td>
                    </tr>
                </table>
            </fieldset>

            <fieldset class="zaat-fieldset">
                <legend><?php esc_html_e('Automatic and limits', 'zaone-ai-alt-text'); ?></legend>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('On upload', 'zaone-ai-alt-text'); ?></th>
                        <td><label class="zaat-check"><input type="checkbox" id="zaat-auto" name="<?php echo esc_attr(self::name('auto')); ?>" value="1" <?php checked(1, (int) $s['auto']); ?> aria-describedby="zaat-auto-help"> <?php esc_html_e('Write the text automatically when an image is uploaded', 'zaone-ai-alt-text'); ?></label>
                            <p class="description" id="zaat-auto-help"><?php esc_html_e('Only for images without text. It counts toward the daily limit, and the texts wait for your check like the others.', 'zaone-ai-alt-text'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Images in posts', 'zaone-ai-alt-text'); ?></th>
                        <td><label class="zaat-check"><input type="checkbox" id="zaat-fill" name="<?php echo esc_attr(self::name('fill_content')); ?>" value="1" <?php checked(1, (int) $s['fill_content']); ?> aria-describedby="zaat-fill-help"> <?php esc_html_e('Fill the empty alternative text of images in posts and pages with the text of the media library when they are shown', 'zaone-ai-alt-text'); ?></label>
                            <p class="description" id="zaat-fill-help"><?php esc_html_e('Your site\'s HTML is not rewritten: the text is only added when a page is shown. Images already placed in posts keep their own text when they have one.', 'zaone-ai-alt-text'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="zaat-limit"><?php esc_html_e('Daily limit', 'zaone-ai-alt-text'); ?></label></th>
                        <td><input type="number" id="zaat-limit" class="small-text zaat-limit" min="1" max="5000" step="1" name="<?php echo esc_attr(self::name('daily_limit')); ?>" value="<?php echo esc_attr((string) $s['daily_limit']); ?>" aria-describedby="zaat-limit-help zaat-limit-msg"> <?php esc_html_e('images a day', 'zaone-ai-alt-text'); ?>
                            <div class="zaat-msg" id="zaat-limit-msg" role="status" aria-live="polite"></div>
                            <p class="description" id="zaat-limit-help">
                                <?php
                                echo esc_html(sprintf(
                                    /* translators: 1: images today, 2: images this month, 3: input tokens, 4: output tokens */
                                    __('1 to 5000. Today: %1$d images. This month: %2$d images (about %3$s input and %4$s output tokens, approximate).', 'zaone-ai-alt-text'),
                                    (int) $u['count'],
                                    (int) $u['month_count'],
                                    number_format_i18n((int) $u['month_input']),
                                    number_format_i18n((int) $u['month_output'])
                                ));
                                ?>
                            </p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('When the plugin is deleted', 'zaone-ai-alt-text'); ?></th>
                        <td><label class="zaat-check"><input type="checkbox" name="<?php echo esc_attr(self::name('delete_state')); ?>" value="1" <?php checked(1, (int) $s['delete_state']); ?>> <?php esc_html_e('Also delete the records of this plugin (which texts the AI wrote)', 'zaone-ai-alt-text'); ?></label>
                            <p class="description"><?php esc_html_e('The alternative texts themselves are never deleted: they stay with your images.', 'zaone-ai-alt-text'); ?></p></td>
                    </tr>
                </table>
            </fieldset>
            <?php submit_button(__('Save settings', 'zaone-ai-alt-text')); ?>
        </form>

        <div class="zaat-info">
            <h2><?php esc_html_e('Need help with AI on your site?', 'zaone-ai-alt-text'); ?></h2>
            <p><?php esc_html_e('ZA-ONE builds websites and small AI automations for shops and companies: answering forms, sorting inquiries, writing texts like these.', 'zaone-ai-alt-text'); ?></p>
            <p><a class="button" href="<?php echo esc_url(self::service_url()); ?>" target="_blank" rel="noopener"><?php esc_html_e('About ZA-ONE', 'zaone-ai-alt-text'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'zaone-ai-alt-text'); ?></span></a></p>
        </div>
        <?php
    }
}
