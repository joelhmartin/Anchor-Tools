<?php
/**
 * Anchor Tools module: Anchor Universal Popups.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/includes/class-up-schedule.php';

class Anchor_Universal_Popups_Module {
    const CPT = 'anchor_popup';
    const TAX = 'anchor_popup_group';
    const LEGACY_CPT = 'up_popup';
    const MIGRATION_FLAG = 'anchor_universal_popups_migrated';
    const SHORTCODE_MIGRATION_FLAG = 'anchor_universal_popups_shortcode_migrated';
    const NONCE = 'anchor_popup_nonce';

    /** @var string[] Video providers present on this request, for preconnect hints. */
    private $preconnect_providers = [];

    public function __construct(){
        add_action('init', [$this, 'register_cpt']);
        add_action('init', [$this, 'register_groups']);
        add_action('add_meta_boxes', [$this, 'add_metaboxes']);
        add_action('save_post', [$this, 'save_meta']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_action('wp_enqueue_scripts', [$this, 'frontend_assets']);
        add_filter('style_loader_tag', [$this, 'async_style_tag'], 10, 4);
        add_filter('rocket_rucss_safelist', [$this, 'rucss_safelist']);
        add_shortcode('up_popup', [$this, 'shortcode_render']);
        add_shortcode('anchor_popup', [$this, 'shortcode_render']);
        add_filter('manage_' . self::CPT . '_posts_columns', [$this, 'admin_columns']);
        add_action('manage_' . self::CPT . '_posts_custom_column', [$this, 'admin_column_content'], 10, 2);
        add_filter('post_row_actions', [$this, 'row_actions'], 10, 2);
        add_action('admin_post_anchor_popup_duplicate', [$this, 'handle_duplicate']);
    }

    public function register_groups(){
        Anchor_Groups::register( self::TAX, self::CPT, [
            'name'          => __( 'Popup Groups', 'anchor-schema' ),
            'singular_name' => __( 'Popup Group', 'anchor-schema' ),
            'menu_name'     => __( 'Groups', 'anchor-schema' ),
        ] );
    }

    public function register_cpt(){
        $this->maybe_migrate_legacy_posts();
        $this->maybe_migrate_shortcode_mode();
        register_post_type(self::CPT, [
            'labels' => [
                'name' => 'Anchor Universal Popups',
                'singular_name' => 'Anchor Universal Popup',
                'add_new_item' => 'Add New Anchor Popup',
                'edit_item' => 'Edit Anchor Popup',
                'menu_name' => 'Anchor Universal Popups',
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => apply_filters('anchor_universal_popups_parent_menu', true),
            'menu_icon' => 'dashicons-welcome-widgets-menus',
            'supports' => ['title'],
        ]);
    }

    /**
     * Human-readable schedule state for a popup. Computed, never stored.
     * Returns [ string $state, string $label ].
     */
    private function schedule_status($post_id){
        $tz    = wp_timezone();
        $start = Anchor_UP_Schedule::to_epoch(get_post_meta($post_id, 'up_schedule_start', true), $tz);
        $end   = Anchor_UP_Schedule::to_epoch(get_post_meta($post_id, 'up_schedule_end', true), $tz);
        $state = Anchor_UP_Schedule::state($start, $end, time());

        switch ($state) {
            case 'pending':
                $label = sprintf('Scheduled · starts %s', wp_date('M j', $start));
                break;
            case 'active':
                $label = $end !== null
                    ? sprintf('Active · ends %s', wp_date('M j', $end))
                    : 'Active';
                break;
            case 'expired':
                $label = sprintf('Expired %s', wp_date('M j', $end));
                break;
            case 'invalid':
                $label = 'Invalid range';
                break;
            default:
                $label = '—';
        }
        return [$state, $label];
    }

    public function admin_columns($columns) {
        $new = [];
        foreach ($columns as $k => $v) {
            $new[$k] = $v;
            if ($k === 'title') {
                $new['up_shortcode'] = 'Shortcode';
                $new['up_mode'] = 'Mode';
                $new['up_schedule'] = 'Schedule';
            }
        }
        return $new;
    }

    public function admin_column_content($column, $post_id) {
        if ($column === 'up_shortcode') {
            echo '<code>[anchor_popup id="' . esc_html($post_id) . '"]</code>';
        } elseif ($column === 'up_mode') {
            $mode = get_post_meta($post_id, 'up_mode', true);
            if (in_array($mode, ['youtube', 'vimeo'], true)) $mode = 'video';
            echo esc_html(ucfirst($mode ?: 'html'));
        } elseif ($column === 'up_schedule') {
            list($state, $label) = $this->schedule_status($post_id);
            $dim = in_array($state, ['expired', 'invalid'], true);
            printf(
                '<span style="%s">%s</span>',
                $dim ? 'color:#b32d2e;' : '',
                esc_html($label)
            );
        }
    }

    public function row_actions($actions, $post) {
        if ($post->post_type !== self::CPT || !current_user_can('edit_posts')) {
            return $actions;
        }
        $dup_url = wp_nonce_url(
            admin_url('admin-post.php?action=anchor_popup_duplicate&post_id=' . $post->ID),
            'anchor_popup_duplicate_' . $post->ID
        );
        $actions['duplicate'] = '<a href="' . esc_url($dup_url) . '">' . esc_html__('Duplicate', 'anchor-schema') . '</a>';
        return $actions;
    }

    public function handle_duplicate() {
        $post_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;
        if (!$post_id || !wp_verify_nonce($_GET['_wpnonce'] ?? '', 'anchor_popup_duplicate_' . $post_id)) {
            wp_die(esc_html__('Invalid request.', 'anchor-schema'));
        }
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Permission denied.', 'anchor-schema'));
        }
        $source = get_post($post_id);
        if (!$source || $source->post_type !== self::CPT) {
            wp_die(esc_html__('Popup not found.', 'anchor-schema'));
        }
        $new_id = wp_insert_post([
            'post_type'   => self::CPT,
            'post_status' => 'draft',
            'post_title'  => $source->post_title . ' (Copy)',
        ]);
        if (is_wp_error($new_id)) {
            wp_die(esc_html($new_id->get_error_message()));
        }
        foreach (array_keys($this->defaults()) as $key) {
            $value = get_post_meta($post_id, "up_$key", true);
            if ($value !== '' && $value !== false) {
                update_post_meta($new_id, "up_$key", $value);
            }
        }
        wp_safe_redirect(admin_url('post.php?action=edit&post=' . $new_id));
        exit;
    }

    private function maybe_migrate_legacy_posts(){
        if ( get_option(self::MIGRATION_FLAG) ) {
            return;
        }
        global $wpdb;
        $updated = $wpdb->update(
            $wpdb->posts,
            ['post_type' => self::CPT],
            ['post_type' => self::LEGACY_CPT]
        );
        if ( false !== $updated ) {
            update_option(self::MIGRATION_FLAG, 1);
        }
    }

    /**
     * One-time migration: the dedicated "Shortcode" mode was removed in favor of
     * HTML (which now runs do_shortcode). Convert any shortcode-mode popups to
     * HTML mode, folding the saved shortcode into the HTML field.
     */
    private function maybe_migrate_shortcode_mode(){
        if ( get_option(self::SHORTCODE_MIGRATION_FLAG) ) {
            return;
        }
        $ids = get_posts([
            'post_type'      => self::CPT,
            'post_status'    => 'any',
            'numberposts'    => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [[ 'key' => 'up_mode', 'value' => 'shortcode' ]],
        ]);
        foreach ( $ids as $pid ) {
            $shortcode = (string) get_post_meta($pid, 'up_shortcode', true);
            $html      = (string) get_post_meta($pid, 'up_html', true);
            if ( $shortcode !== '' ) {
                $merged = ( $html === '' ) ? $shortcode : ( $html . "\n" . $shortcode );
                update_post_meta($pid, 'up_html', $merged);
            }
            update_post_meta($pid, 'up_mode', 'html');
        }
        update_option(self::SHORTCODE_MIGRATION_FLAG, 1, false);
    }

    private function defaults(){
        return [
            // content
            'mode' => 'html',               // html, video, shortcode (legacy: youtube, vimeo)
            'video_url' => '',              // full YouTube/Vimeo URL
            'video_id' => '',               // id for youtube or vimeo (derived from URL or legacy)
            'aspect_ratio' => '16:9',       // thumbnail aspect ratio
            'thumb_size' => 'maxres',       // maxres (1280x720), high (480x360), medium (320x180), default (120x90)
            'custom_thumb' => '',           // custom thumbnail URL from media library (overrides auto-fetched)
            'tile_style' => 'card',         // card, minimal, overlay, cinematic, row
            'card_title' => '',             // text shown on the card; blank = the video's own title
            'card_subtitle' => '',          // second line on row tiles
            'theme' => 'dark',              // dark, light, auto
            'show_title' => '1',            // 0 or 1
            'title_position' => 'bottom-left', // top-left, top-center, top-right, center, bottom-left, bottom-center, bottom-right
            'show_duration' => '0',         // 0 or 1
            'show_channel' => '0',          // 0 or 1
            'hover_effect' => 'lift',       // lift, zoom, glow, none
            'play_button_style' => 'circle', // circle, square, youtube, minimal, none
            'border_radius' => '12',        // 0-32
            'popup_style' => 'modal',       // modal, theater, fullscreen, drawer-right, drawer-left, drawer-bottom, flyin-bottom, flyin-bottom-left, flyin-bottom-right
            'modal_max_width' => '',        // e.g. 1200px or 80%, blank = default 960px
            'theater_max_width' => '',      // e.g. 90% or 1600px, blank = default 90%
            'theater_max_height' => '',     // e.g. 90% or 900px, blank = default 90%
            'flyin_max_width' => '',        // e.g. 420px or 30%, blank = default 400px
            'lock_scroll' => '1',           // 0 or 1 — freeze the page behind screen-covering popups
            'autoplay' => '0',              // 0 or 1 for video popups
            'video_end' => 'default',       // default (player's end screen), hold (stay on the last frame), close (fade out + close)
            'entrance_effect' => 'zoom',    // none, fade, zoom (fade + zoom), slide-up — modal/theater only. Popups with no saved choice get zoom.
            'html' => '',
            'shortcode' => '',              // shortcode content to be rendered with do_shortcode()
            'close_color' => '#ffffff',     // close icon color
            'css'  => '',
            'js'   => '',

            // trigger
            'trigger_type' => 'page_load',  // page_load, class, id, scroll
            'trigger_value' => '',          // class without dot, or id without hash
            'delay_ms' => 0,                // used for page_load
            'scroll_mode' => 'depth',       // depth (% of page scrolled) or element (target % in view)
            'scroll_percent' => 50,         // 0-100; page-scroll % (depth) or visible threshold (element)
            'scroll_target' => '',          // CSS selector for element mode, e.g. #section-3 or .cta

            // frequency
            'frequency_mode' => 'session',  // session or cooldown
            'cooldown_minutes' => 1440,     // used when frequency_mode=cooldown, 1440 = 24h

            // scope (where this popup's code is shipped — the include side)
            'scope_mode' => 'all',          // all (site-wide), include (specific URLs), post_types
            'include_urls' => '',           // comma separated list, full or relative (scope_mode=include)
            'scope_post_types' => '',       // comma separated post type slugs (scope_mode=post_types)

            // exclusions
            'exclude_urls' => '',           // comma separated list, full or relative
            'exclude_cats' => '',           // comma separated list of slugs or IDs

            // schedule (optional date range; '' on either side means unbounded)
            'schedule_start' => '',         // local 'Y-m-d\TH:i', blank = live immediately
            'schedule_end'   => '',         // local 'Y-m-d\TH:i', blank = runs forever
        ];
    }

    private function get_meta($post_id){
        $d = $this->defaults();
        $meta = [];
        foreach ($d as $k => $v){
            $meta[$k] = get_post_meta($post_id, "up_$k", true);
            if ($meta[$k] === '') $meta[$k] = $v;
        }
        $meta['popup_style'] = $this->normalize_popup_style($meta['popup_style'], $meta['title_position']);
        return $meta;
    }

    private function normalize_popup_style($popup_style, $position = ''){
        $popup_style = sanitize_key((string) $popup_style);
        $position = sanitize_key((string) $position);

        $allowed = [
            'modal',
            'theater',
            'fullscreen',
            'drawer-right',
            'drawer-left',
            'drawer-bottom',
            'flyin-bottom',
            'flyin-bottom-left',
            'flyin-bottom-right',
        ];

        if (in_array($popup_style, $allowed, true)) {
            return $popup_style;
        }

        $flyin_left_positions = ['bottom-left', 'top-left'];
        $flyin_right_positions = ['bottom-right', 'top-right'];
        $flyin_center_positions = ['bottom-center', 'top-center', 'center'];

        if (in_array($popup_style, ['flyin', 'fly-in', 'flyin-bottom-center', 'flyin-center'], true)) {
            if (in_array($position, $flyin_left_positions, true)) {
                return 'flyin-bottom-left';
            }
            if (in_array($position, $flyin_right_positions, true)) {
                return 'flyin-bottom-right';
            }
            if (in_array($position, $flyin_center_positions, true)) {
                return 'flyin-bottom';
            }
            return 'flyin-bottom';
        }

        if (in_array($popup_style, ['flyin-left', 'flyin-bottom-left'], true)) {
            return 'flyin-bottom-left';
        }
        if (in_array($popup_style, ['flyin-right', 'flyin-bottom-right'], true)) {
            return 'flyin-bottom-right';
        }
        if (in_array($popup_style, ['flyin-bottom', 'flyin-bottom-center'], true)) {
            return 'flyin-bottom';
        }

        return $this->defaults()['popup_style'];
    }

    /**
     * Parse a video URL to extract provider and ID.
     * @return array|null ['provider' => 'youtube'|'vimeo', 'id' => '...'] or null
     */
    private function parse_video_url($url) {
        $url = trim((string) $url);
        if ($url === '') return null;

        // YouTube patterns
        if (preg_match('~(?:youtu\.be/|youtube\.com/(?:watch\\?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{6,})~', $url, $matches)) {
            return ['provider' => 'youtube', 'id' => $matches[1]];
        }

        // Vimeo patterns
        if (preg_match('~vimeo\.com/(?:video/)?([0-9]+)~', $url, $matches)) {
            return ['provider' => 'vimeo', 'id' => $matches[1]];
        }

        return null;
    }

    /**
     * Reconstruct URL from provider and ID for legacy compatibility.
     */
    private function reconstruct_video_url($provider, $id) {
        if ($provider === 'youtube' && $id) {
            return 'https://www.youtube.com/watch?v=' . $id;
        }
        if ($provider === 'vimeo' && $id) {
            return 'https://vimeo.com/' . $id;
        }
        return '';
    }

    /**
     * Fetch video metadata (thumbnail, title) for a given provider and ID.
     * @return array ['thumb' => '...', 'title' => '...']
     */
    private function fetch_video_meta($provider, $id, $thumb_size = 'maxres') {
        if (!$provider || !$id) return ['thumb' => '', 'title' => '', 'duration' => '', 'channel' => ''];

        if ($provider === 'youtube') {
            return $this->fetch_youtube_meta($id, $thumb_size);
        }
        if ($provider === 'vimeo') {
            return $this->fetch_vimeo_meta($id, $thumb_size);
        }

        return ['thumb' => '', 'title' => '', 'duration' => '', 'channel' => ''];
    }

    private function fetch_youtube_meta($id, $thumb_size = 'maxres') {
        $cache_key = 'up_yt_' . $thumb_size . '_' . $id;
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        // YouTube direct-URL filenames per size
        $yt_filenames = [
            'maxres'   => 'maxresdefault.jpg',
            'standard' => 'sddefault.jpg',
            'high'     => 'hqdefault.jpg',
            'medium'   => 'mqdefault.jpg',
            'default'  => 'default.jpg',
        ];
        $fallback_file = $yt_filenames[ $thumb_size ] ?? 'maxresdefault.jpg';

        $meta = [
            'thumb' => 'https://img.youtube.com/vi/' . $id . '/' . $fallback_file,
            'title' => '',
            'duration' => '',
            'channel' => '',
        ];

        // Try API if key available
        $api_key = $this->get_google_api_key();
        if ($api_key) {
            $url = add_query_arg([
                'part' => 'snippet,contentDetails',
                'id'   => $id,
                'key'  => $api_key,
            ], 'https://www.googleapis.com/youtube/v3/videos');

            $res = wp_remote_get($url, ['timeout' => 10]);
            if (!is_wp_error($res)) {
                $data = json_decode(wp_remote_retrieve_body($res), true);
                if (!empty($data['items'][0]['snippet'])) {
                    $sn = $data['items'][0]['snippet'];
                    $meta['title'] = $sn['title'] ?? '';
                    $meta['channel'] = $sn['channelTitle'] ?? '';
                    // Pick the requested size, falling back to progressively lower resolutions
                    $priority = ['maxres', 'standard', 'high', 'medium', 'default'];
                    $start = array_search($thumb_size, $priority, true);
                    if ($start === false) $start = 0;
                    for ($i = $start; $i < count($priority); $i++) {
                        if (!empty($sn['thumbnails'][$priority[$i]]['url'])) {
                            $meta['thumb'] = $sn['thumbnails'][$priority[$i]]['url'];
                            break;
                        }
                    }
                }
                if (!empty($data['items'][0]['contentDetails']['duration'])) {
                    $meta['duration'] = $this->format_iso_duration($data['items'][0]['contentDetails']['duration']);
                }
            }
        }

        set_transient($cache_key, $meta, 12 * HOUR_IN_SECONDS);
        return $meta;
    }

    private function fetch_vimeo_meta($id, $thumb_size = 'maxres') {
        $cache_key = 'up_vm_' . $thumb_size . '_' . $id;
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        // Map thumb_size to Vimeo pixel widths
        $vimeo_widths = [
            'maxres'   => '1280',
            'standard' => '640',
            'high'     => '480',
            'medium'   => '320',
            'default'  => '120',
        ];
        $width = $vimeo_widths[ $thumb_size ] ?? '1280';

        $meta = ['thumb' => '', 'title' => '', 'duration' => '', 'channel' => ''];

        $oembed_url = add_query_arg([
            'url' => 'https://vimeo.com/' . rawurlencode($id),
            'width' => $width,
            'dnt' => '1',
        ], 'https://vimeo.com/api/oembed.json');

        $res = wp_remote_get($oembed_url, ['timeout' => 10]);
        if (!is_wp_error($res)) {
            $data = json_decode(wp_remote_retrieve_body($res), true);
            if (is_array($data)) {
                $meta['title'] = $data['title'] ?? '';
                $meta['channel'] = $data['author_name'] ?? '';
                $thumb_url = $data['thumbnail_url'] ?? '';
                if ( $thumb_url ) {
                    // Vimeo thumbnail URLs end with _WIDTHxHEIGHT — replace with requested width
                    $meta['thumb'] = preg_replace( '/_\d+x\d+/', '_' . $width, $thumb_url );
                }
                if (!empty($data['duration'])) {
                    $meta['duration'] = $this->format_seconds_duration((int) $data['duration']);
                }
            }
        }

        set_transient($cache_key, $meta, 24 * HOUR_IN_SECONDS);
        return $meta;
    }

    private function format_iso_duration($iso) {
        preg_match('/PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?/', $iso, $m);
        $h = (int) ($m[1] ?? 0);
        $min = (int) ($m[2] ?? 0);
        $s = (int) ($m[3] ?? 0);
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $min, $s) : sprintf('%d:%02d', $min, $s);
    }

    private function format_seconds_duration($seconds) {
        $h = floor($seconds / 3600);
        $m = floor(($seconds % 3600) / 60);
        $s = $seconds % 60;
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    private function get_play_button_svg($style) {
        switch ($style) {
            case 'youtube':
                return '<svg viewBox="0 0 68 48"><path fill="#f00" d="M66.52 7.74c-.78-2.93-2.49-5.41-5.42-6.19C55.79.13 34 0 34 0S12.21.13 6.9 1.55c-2.93.78-4.63 3.26-5.42 6.19C.06 13.05 0 24 0 24s.06 10.95 1.48 16.26c.78 2.93 2.49 5.41 5.42 6.19C12.21 47.87 34 48 34 48s21.79-.13 27.1-1.55c2.93-.78 4.63-3.26 5.42-6.19C67.94 34.95 68 24 68 24s-.06-10.95-1.48-16.26z"/><path fill="#fff" d="M45 24L27 14v20"/></svg>';
            case 'square':
                return '<svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2" fill="currentColor" opacity="0.8"/><polygon points="10,8 16,12 10,16" fill="#fff"/></svg>';
            case 'minimal':
                return '<svg viewBox="0 0 24 24"><polygon points="8,5 19,12 8,19" fill="currentColor"/></svg>';
            case 'circle':
            default:
                return '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="11" fill="currentColor" opacity="0.85"/><polygon points="10,8 16,12 10,16" fill="#fff"/></svg>';
        }
    }

    private function get_google_api_key() {
        if (class_exists('Anchor_Schema_Admin')) {
            $opts = get_option(Anchor_Schema_Admin::OPTION_KEY, []);
            $key = trim($opts['google_api_key'] ?? '');
            if ($key !== '') return $key;
            $legacy = trim($opts['youtube_api_key'] ?? '');
            if ($legacy !== '') return $legacy;
        }
        return '';
    }

    public function add_metaboxes(){
        add_meta_box('up_popup_code', 'Popup Content (HTML, CSS, JS or Video)', [$this, 'render_box_code'], self::CPT, 'normal', 'high');
        add_meta_box('up_popup_settings', 'Trigger, Frequency, Exclusions', [$this, 'render_box_settings'], self::CPT, 'side');
        add_meta_box('up_popup_schedule', 'Schedule', [$this, 'render_box_schedule'], self::CPT, 'side');
        add_meta_box('up_popup_preview', 'Live Preview', [$this, 'render_box_preview'], self::CPT, 'normal', 'default');
    }

    public function render_box_code($post){
        wp_nonce_field(self::NONCE, self::NONCE);
        $m = $this->get_meta($post->ID);
        ?>
        <div class="up-fields">
            <style>.up-fields .up-field{ margin-bottom:12px; }</style>

            <div class="up-field">
              <label><strong>Mode</strong></label>
              <select name="up_mode" id="up_mode">
                <option value="html" <?php selected(! in_array($m['mode'], ['video', 'youtube', 'vimeo'], true)); ?>>HTML</option>
                <option value="video" <?php selected(in_array($m['mode'], ['video', 'youtube', 'vimeo'], true)); ?>>Video</option>
              </select>
              <p class="description">HTML supports shortcodes &mdash; paste any <code>[shortcode]</code> directly into the HTML tab.</p>
            </div>

            <div class="up-field up-field-video" data-up-show-when-mode="video">
              <label><strong>Video URL</strong></label>
              <?php
              // For legacy youtube/vimeo modes, reconstruct the URL from video_id
              $video_url_display = $m['video_url'];
              if ($video_url_display === '' && $m['video_id'] !== '' && in_array($m['mode'], ['youtube', 'vimeo'], true)) {
                  $video_url_display = $this->reconstruct_video_url($m['mode'], $m['video_id']);
              }
              ?>
              <input type="url" name="up_video_url" value="<?php echo esc_attr($video_url_display); ?>" placeholder="https://youtube.com/watch?v=... or https://vimeo.com/..." class="widefat"/>
              <p class="description">Paste the full YouTube or Vimeo URL. The video ID will be extracted automatically.</p>
            </div>

            <div class="up-field" data-up-show-when-mode="video">
              <label><strong>Card Aspect Ratio</strong></label>
              <select name="up_aspect_ratio" id="up_aspect_ratio">
                <option value="16:9" <?php selected($m['aspect_ratio'], '16:9'); ?>>16:9 (Widescreen)</option>
                <option value="4:3" <?php selected($m['aspect_ratio'], '4:3'); ?>>4:3 (Classic)</option>
                <option value="1:1" <?php selected($m['aspect_ratio'], '1:1'); ?>>1:1 (Square)</option>
                <option value="9:16" <?php selected($m['aspect_ratio'], '9:16'); ?>>9:16 (Portrait)</option>
                <option value="21:9" <?php selected($m['aspect_ratio'], '21:9'); ?>>21:9 (Cinematic)</option>
              </select>
              <p class="description">Aspect ratio for the video card thumbnail displayed via shortcode.</p>
            </div>

            <div class="up-field" data-up-show-when-mode="video">
              <label><strong>Thumbnail Resolution</strong></label>
              <select name="up_thumb_size" id="up_thumb_size">
                <option value="maxres" <?php selected($m['thumb_size'], 'maxres'); ?>>Max (1280x720)</option>
                <option value="standard" <?php selected($m['thumb_size'], 'standard'); ?>>Standard (640x480)</option>
                <option value="high" <?php selected($m['thumb_size'], 'high'); ?>>High (480x360)</option>
                <option value="medium" <?php selected($m['thumb_size'], 'medium'); ?>>Medium (320x180)</option>
                <option value="default" <?php selected($m['thumb_size'], 'default'); ?>>Default (120x90)</option>
              </select>
              <p class="description">Thumbnail image quality. Lower resolutions load faster.</p>
            </div>

            <div class="up-field" data-up-show-when-mode="video">
              <label><strong>Custom Thumbnail</strong></label>
              <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <input type="text" name="up_custom_thumb" id="up_custom_thumb" value="<?php echo esc_attr($m['custom_thumb']); ?>" class="widefat" placeholder="No custom thumbnail — uses auto-fetched" style="flex:1; min-width:200px;" />
                <button type="button" class="button" id="up_custom_thumb_btn"><?php esc_html_e( 'Choose Image', 'anchor-schema' ); ?></button>
                <button type="button" class="button" id="up_custom_thumb_clear" <?php echo $m['custom_thumb'] ? '' : 'style="display:none;"'; ?>><?php esc_html_e( 'Remove', 'anchor-schema' ); ?></button>
              </div>
              <?php if ( $m['custom_thumb'] ) : ?>
              <div id="up_custom_thumb_preview" style="margin-top:8px;">
                <img src="<?php echo esc_url($m['custom_thumb']); ?>" style="max-width:100%; max-height:120px; border-radius:6px; border:1px solid #ddd;" />
              </div>
              <?php else : ?>
              <div id="up_custom_thumb_preview" style="margin-top:8px;"></div>
              <?php endif; ?>
              <p class="description">Overrides the auto-fetched video thumbnail. Leave empty to use the default.</p>
            </div>

            <div data-up-show-when-mode="video">
              <h4 style="margin:12px 0 8px;">Card Appearance</h4>

              <div class="up-field">
                <label><strong>Tile Style</strong></label>
                <select name="up_tile_style" id="up_tile_style">
                  <option value="card" <?php selected($m['tile_style'], 'card'); ?>>Card</option>
                  <option value="minimal" <?php selected($m['tile_style'], 'minimal'); ?>>Minimal</option>
                  <option value="overlay" <?php selected($m['tile_style'], 'overlay'); ?>>Overlay</option>
                  <option value="cinematic" <?php selected($m['tile_style'], 'cinematic'); ?>>Cinematic</option>
                  <option value="row" <?php selected($m['tile_style'], 'row'); ?>>Row (thumbnail left, title and subtitle right)</option>
                </select>
              </div>

              <div class="up-field">
                <label><strong>Theme</strong></label>
                <select name="up_theme">
                  <option value="dark" <?php selected($m['theme'], 'dark'); ?>>Dark</option>
                  <option value="light" <?php selected($m['theme'], 'light'); ?>>Light</option>
                  <option value="auto" <?php selected($m['theme'], 'auto'); ?>>Auto (system)</option>
                </select>
              </div>

              <div class="up-field">
                <label><strong>Hover Effect</strong></label>
                <select name="up_hover_effect">
                  <option value="lift" <?php selected($m['hover_effect'], 'lift'); ?>>Lift</option>
                  <option value="zoom" <?php selected($m['hover_effect'], 'zoom'); ?>>Zoom</option>
                  <option value="glow" <?php selected($m['hover_effect'], 'glow'); ?>>Glow</option>
                  <option value="none" <?php selected($m['hover_effect'], 'none'); ?>>None</option>
                </select>
              </div>

              <div class="up-field">
                <label><strong>Play Button</strong></label>
                <select name="up_play_button_style">
                  <option value="circle" <?php selected($m['play_button_style'], 'circle'); ?>>Circle</option>
                  <option value="square" <?php selected($m['play_button_style'], 'square'); ?>>Square</option>
                  <option value="youtube" <?php selected($m['play_button_style'], 'youtube'); ?>>YouTube</option>
                  <option value="minimal" <?php selected($m['play_button_style'], 'minimal'); ?>>Minimal</option>
                  <option value="none" <?php selected($m['play_button_style'], 'none'); ?>>None</option>
                </select>
              </div>

              <div class="up-field">
                <label><strong>Border Radius</strong></label>
                <input type="number" name="up_border_radius" value="<?php echo esc_attr($m['border_radius']); ?>" min="0" max="32" step="1" style="width:80px;" /> px
              </div>

              <div class="up-field">
                <label for="up_card_title"><strong>Card Title</strong></label>
                <input type="text" name="up_card_title" id="up_card_title" value="<?php echo esc_attr($m['card_title']); ?>" class="widefat" />
                <p class="description">Leave blank to use the video's own title. Row tiles always show their title.</p>
              </div>

              <div class="up-field">
                <label for="up_card_subtitle"><strong>Card Subtitle</strong></label>
                <input type="text" name="up_card_subtitle" id="up_card_subtitle" value="<?php echo esc_attr($m['card_subtitle']); ?>" class="widefat" />
                <p class="description">Shown under the title on Row tiles.</p>
              </div>

              <div class="up-field">
                <label>
                  <input type="hidden" name="up_show_title" value="0" />
                  <input type="checkbox" name="up_show_title" value="1" <?php checked($m['show_title'], '1'); ?> />
                  Show Title
                </label>
              </div>

              <div class="up-field">
                <label><strong>Title Position</strong></label>
                <select name="up_title_position" id="up_title_position">
                  <option value="bottom-left" <?php selected($m['title_position'], 'bottom-left'); ?>>Bottom Left</option>
                  <option value="bottom-center" <?php selected($m['title_position'], 'bottom-center'); ?>>Bottom Center</option>
                  <option value="bottom-right" <?php selected($m['title_position'], 'bottom-right'); ?>>Bottom Right</option>
                  <option value="top-left" <?php selected($m['title_position'], 'top-left'); ?>>Top Left</option>
                  <option value="top-center" <?php selected($m['title_position'], 'top-center'); ?>>Top Center</option>
                  <option value="top-right" <?php selected($m['title_position'], 'top-right'); ?>>Top Right</option>
                  <option value="center" <?php selected($m['title_position'], 'center'); ?>>Center</option>
                </select>
              </div>

              <div class="up-field">
                <label>
                  <input type="hidden" name="up_show_duration" value="0" />
                  <input type="checkbox" name="up_show_duration" value="1" <?php checked($m['show_duration'], '1'); ?> />
                  Show Duration
                </label>
              </div>

              <div class="up-field">
                <label>
                  <input type="hidden" name="up_show_channel" value="0" />
                  <input type="checkbox" name="up_show_channel" value="1" <?php checked($m['show_channel'], '1'); ?> />
                  Show Channel
                </label>
              </div>
            </div>

            <div class="anchor-monaco" data-up-show-when-mode="html" data-anchor-monaco='<?php echo esc_attr( wp_json_encode( array(
                array( 'id' => 'up_html', 'label' => __( 'HTML', 'anchor-schema' ), 'lang' => 'html' ),
                array( 'id' => 'up_css',  'label' => __( 'CSS', 'anchor-schema' ),  'lang' => 'css' ),
                array( 'id' => 'up_js',   'label' => __( 'JS', 'anchor-schema' ),   'lang' => 'javascript' ),
            ) ) ); ?>'>
            <div class="up-field up-field-html">
                <label for="up_html"><strong>HTML</strong></label>
                <textarea id="up_html" name="up_html" rows="8" class="widefat code"><?php echo esc_textarea($m['html']); ?></textarea>
            </div>
            <div class="up-field">
                <label for="up_css"><strong>CSS</strong></label>
                <textarea id="up_css" name="up_css" rows="6" class="widefat code"><?php echo esc_textarea($m['css']); ?></textarea>
            </div>
            <div class="up-field">
                <label for="up_js"><strong>JavaScript</strong></label>
                <textarea id="up_js" name="up_js" rows="6" class="widefat code"><?php echo esc_textarea($m['js']); ?></textarea>
            </div>
            </div>
        </div>
        <?php
    }

    public function render_box_settings($post){
        $m = $this->get_meta($post->ID);
        ?>
        <div class="up-side">
          <style>
            .up-side label{ display:block; margin-top:8px; font-weight:600; }
            .up-side input[type="number"], .up-side input[type="text"], .up-side select, .up-side textarea{ width:100%; }
            .up-side input[type="color"]{ width:50px; height:30px; padding:0; border:1px solid #8c8f94; cursor:pointer; }
            .up-side textarea{ min-height:70px; }
            .description{ color:#666; font-size:12px; }
            .up-color-row{ display:flex; align-items:center; gap:8px; }
            .up-color-row input[type="text"]{ flex:1; }
          </style>

          <label><strong>Popup Style</strong></label>
          <select name="up_popup_style" id="up_popup_style">
            <option value="modal" <?php selected($m['popup_style'], 'modal'); ?>>Modal (centered)</option>
            <option value="theater" <?php selected($m['popup_style'], 'theater'); ?>>Theater (fullscreen)</option>
            <option value="fullscreen" <?php selected($m['popup_style'], 'fullscreen'); ?>>Fullscreen takeover (expands on scroll)</option>
            <option value="drawer-right" <?php selected($m['popup_style'], 'drawer-right'); ?>>Drawer (right)</option>
            <option value="drawer-left" <?php selected($m['popup_style'], 'drawer-left'); ?>>Drawer (left)</option>
            <option value="drawer-bottom" <?php selected($m['popup_style'], 'drawer-bottom'); ?>>Drawer (bottom)</option>
            <option value="flyin-bottom" <?php selected($m['popup_style'], 'flyin-bottom'); ?>>Fly-in (bottom center)</option>
            <option value="flyin-bottom-left" <?php selected($m['popup_style'], 'flyin-bottom-left'); ?>>Fly-in (bottom left)</option>
            <option value="flyin-bottom-right" <?php selected($m['popup_style'], 'flyin-bottom-right'); ?>>Fly-in (bottom right)</option>
          </select>
          <p class="description">How the popup appears. Theater fills the screen. Drawers slide in from an edge. Fly-ins appear as a compact card without a backdrop overlay.</p>

          <div data-up-show-when-style="modal">
            <label>Modal Max Width</label>
            <input type="text" name="up_modal_max_width" value="<?php echo esc_attr($m['modal_max_width']); ?>" placeholder="e.g. 1200px or 80%" />
            <p class="description">Modal fills available width up to this limit. Leave blank for default (960px).</p>
          </div>

          <div data-up-show-when-style="theater">
            <label>Theater Max Width</label>
            <input type="text" name="up_theater_max_width" value="<?php echo esc_attr($m['theater_max_width']); ?>" placeholder="e.g. 90% or 1600px" />
            <p class="description">Leave blank for default (90%).</p>

            <label>Theater Max Height</label>
            <input type="text" name="up_theater_max_height" value="<?php echo esc_attr($m['theater_max_height']); ?>" placeholder="e.g. 90% or 900px" />
            <p class="description">Leave blank for default (90%).</p>
          </div>

          <div data-up-show-when-style="modal,theater">
            <label>Entrance effect</label>
            <select name="up_entrance_effect">
              <option value="none" <?php selected($m['entrance_effect'], 'none'); ?>>None &mdash; appear instantly</option>
              <option value="fade" <?php selected($m['entrance_effect'], 'fade'); ?>>Fade in</option>
              <option value="zoom" <?php selected($m['entrance_effect'], 'zoom'); ?>>Fade and zoom</option>
              <option value="slide-up" <?php selected($m['entrance_effect'], 'slide-up'); ?>>Fade and slide up</option>
            </select>
            <p class="description">How the popup animates in (Fade and zoom unless you choose otherwise). It plays in reverse when the popup is closed. Drawers and fly-ins already slide in, so this applies to Modal and Theater only. Visitors who turn off motion in their device settings see it appear instantly.</p>
          </div>

          <div data-up-show-when-style="flyin-bottom,flyin-bottom-left,flyin-bottom-right">
            <label>Fly-in Max Width</label>
            <input type="text" name="up_flyin_max_width" value="<?php echo esc_attr($m['flyin_max_width']); ?>" placeholder="e.g. 420px or 30%" />
            <p class="description">Leave blank for default (400px).</p>
          </div>

          <label>Close Icon Color</label>
          <div class="up-color-row">
            <input type="color" id="up_close_color_picker" value="<?php echo esc_attr($m['close_color']); ?>" />
            <input type="text" name="up_close_color" id="up_close_color" value="<?php echo esc_attr($m['close_color']); ?>" placeholder="#ffffff" />
          </div>

          <div data-up-hide-when-style="fullscreen,flyin-bottom,flyin-bottom-left,flyin-bottom-right">
            <label>Lock page scroll</label>
            <select name="up_lock_scroll">
              <option value="1" <?php selected($m['lock_scroll'], '1'); ?>>Yes &mdash; freeze the page behind the popup</option>
              <option value="0" <?php selected($m['lock_scroll'], '0'); ?>>No &mdash; the page keeps scrolling</option>
            </select>
            <p class="description">Stops the page scrolling underneath while the popup is open. Fly-ins and the fullscreen takeover never lock scrolling &mdash; they&rsquo;re meant to be scrolled past.</p>
          </div>

          <div data-up-show-when-style="fullscreen">
            <hr/>
            <p class="description" style="margin:6px 0;">
              <strong>Rendered via shortcode only.</strong> Place
              <code>[anchor_popup id=<?php echo (int) $post->ID; ?>]</code>
              where you want it. It shows the video thumbnail at that spot, then
              expands to take over the screen and autoplays (muted) when it scrolls
              into view, and collapses + stops when you scroll past. The trigger and
              frequency settings below don&rsquo;t apply to this style.
            </p>
          </div>

          <div data-up-hide-when-style="fullscreen">
          <label>Autoplay (videos only)</label>
          <select name="up_autoplay">
            <option value="0" <?php selected($m['autoplay'],'0'); ?>>No</option>
            <option value="1" <?php selected($m['autoplay'],'1'); ?>>Yes</option>
          </select>

          <label>When the video ends</label>
          <select name="up_video_end">
            <option value="default" <?php selected($m['video_end'],'default'); ?>>Show the player&rsquo;s end screen</option>
            <option value="hold" <?php selected($m['video_end'],'hold'); ?>>Stay on the last frame</option>
            <option value="close" <?php selected($m['video_end'],'close'); ?>>Fade out and close the popup</option>
          </select>
          <p class="description">YouTube and Vimeo videos only. The popup acts just before the final frame, so the player&rsquo;s end screen never appears.</p>

          <label>Trigger type</label>
          <select name="up_trigger_type">
            <option value="page_load" <?php selected($m['trigger_type'],'page_load'); ?>>Page load</option>
            <option value="class" <?php selected($m['trigger_type'],'class'); ?>>Click on class</option>
            <option value="id" <?php selected($m['trigger_type'],'id'); ?>>Click on ID</option>
            <option value="scroll" <?php selected($m['trigger_type'],'scroll'); ?>>On scroll</option>
          </select>
          <p class="description">For class or ID, enter the selector value below.</p>

          <div data-up-show-when-trigger="class,id">
            <label>Trigger value</label>
            <input type="text" name="up_trigger_value" value="<?php echo esc_attr($m['trigger_value']); ?>" placeholder="class without dot, or id without hash"/>
          </div>

          <div data-up-show-when-trigger="page_load">
            <label>Delay on page load (ms)</label>
            <input type="number" min="0" step="100" name="up_delay_ms" value="<?php echo esc_attr($m['delay_ms']); ?>" />
          </div>

          <div data-up-show-when-trigger="scroll">
            <label>Scroll activation</label>
            <select name="up_scroll_mode" id="up_scroll_mode">
              <option value="depth" <?php selected($m['scroll_mode'],'depth'); ?>>After scrolling % of the page</option>
              <option value="element" <?php selected($m['scroll_mode'],'element'); ?>>When an element comes into view</option>
            </select>

            <label><?php echo esc_html($m['scroll_mode'] === 'element' ? 'Visible threshold (%)' : 'Scroll depth (%)'); ?></label>
            <input type="number" min="0" max="100" step="5" name="up_scroll_percent" value="<?php echo esc_attr($m['scroll_percent']); ?>" />
            <p class="description">Depth mode: fire after this % of the page has been scrolled. Element mode: fire when the target is this % visible.</p>

            <div data-up-show-when-scroll-mode="element">
              <label>Target element selector</label>
              <input type="text" name="up_scroll_target" value="<?php echo esc_attr($m['scroll_target']); ?>" placeholder="#section-3 or .cta-block"/>
              <p class="description">Any CSS selector. The first match on the page is watched.</p>
            </div>
          </div>

          <div data-up-hide-when-trigger="class">
            <hr/>
            <h4 style="margin:6px 0;">Frequency</h4>
            <label>Mode</label>
            <select name="up_frequency_mode">
              <option value="session" <?php selected($m['frequency_mode'],'session'); ?>>Once per session</option>
              <option value="cooldown" <?php selected($m['frequency_mode'],'cooldown'); ?>>Cooldown (minutes)</option>
            </select>

            <label>Cooldown minutes</label>
            <input type="number" min="1" step="1" name="up_cooldown_minutes" value="<?php echo esc_attr($m['cooldown_minutes']); ?>" />
          </div>

          <div data-up-hide-when-trigger="class">
            <hr/>
            <h4 style="margin:6px 0;">Exclusions</h4>
            <label>Exclude on URLs (comma separated)</label>
            <textarea name="up_exclude_urls" placeholder="/thank-you, /landing/special, https://example.com/exact-path"><?php
                echo esc_textarea($m['exclude_urls']);
            ?></textarea>
            <p class="description">Use full URLs or relative paths. Prefix match is allowed.</p>

            <label>Exclude on categories (comma separated slugs or IDs)</label>
            <textarea name="up_exclude_cats" placeholder="news, events, 42"><?php
                echo esc_textarea($m['exclude_cats']);
            ?></textarea>
            <p class="description">If the singular post has any of these categories, the popup will not load.</p>
          </div>
          </div><!-- /[data-up-hide-when-style="fullscreen"] -->

          <div>
            <hr/>
            <h4 style="margin:6px 0;">Display scope</h4>
            <label>Where to load this popup</label>
            <select name="up_scope_mode" id="up_scope_mode">
              <option value="all" <?php selected($m['scope_mode'],'all'); ?>>All pages (site-wide)</option>
              <option value="include" <?php selected($m['scope_mode'],'include'); ?>>Specific pages (by URL)</option>
              <option value="post_types" <?php selected($m['scope_mode'],'post_types'); ?>>Specific post types</option>
            </select>
            <p class="description">Controls which pages ship this popup's code. Scope it to the pages that actually use it so it isn't loaded site-wide.</p>

            <div data-up-show-when-scope="include">
              <label>Load only on URLs (comma separated)</label>
              <textarea name="up_include_urls" placeholder="/, /services/whitening, https://example.com/testimonials"><?php
                  echo esc_textarea($m['include_urls']);
              ?></textarea>
              <p class="description">Full URLs or relative paths. Prefix match is allowed. The popup loads only on these pages.</p>
            </div>

            <div data-up-show-when-scope="post_types">
              <label>Load only on post types</label>
              <?php
                $up_public_types   = get_post_types(['public' => true], 'objects');
                $up_selected_types = $this->parse_list($m['scope_post_types']);
                foreach ($up_public_types as $up_pt) {
                    if ($up_pt->name === 'attachment') continue;
                    $up_label = isset($up_pt->labels->singular_name) ? $up_pt->labels->singular_name : $up_pt->name;
                    ?>
                    <label style="display:block;font-weight:normal;margin:2px 0;">
                      <input type="checkbox" name="up_scope_post_types[]" value="<?php echo esc_attr($up_pt->name); ?>" <?php checked(in_array($up_pt->name, $up_selected_types, true)); ?> />
                      <?php echo esc_html($up_label); ?> <code><?php echo esc_html($up_pt->name); ?></code>
                    </label>
                    <?php
                }
              ?>
              <p class="description">The popup loads only on singular views of the selected post types.</p>
            </div>
          </div>
        </div>
        <?php
    }

    public function render_box_preview($post){
        ?>
        <p class="description">Live preview renders inside an isolated frame that loads your site's CSS, so colors, fonts and <code>:root</code> variables resolve as on the front end.</p>
        <iframe id="up-preview-frame" style="width:100%; min-height:400px; border:1px solid #ccd0d4; border-radius:8px; background:#fff;"></iframe>
        <?php
    }

    public function render_box_schedule($post){
        $m = $this->get_meta($post->ID);
        list($state, $label) = $this->schedule_status($post->ID);

        $badge_bg = '#f0f0f1';
        if ($state === 'active')  $badge_bg = '#d5e5d5';
        if ($state === 'pending') $badge_bg = '#fcf3d7';
        if ($state === 'expired' || $state === 'invalid') $badge_bg = '#f7d9d9';
        ?>
        <p style="margin-top:0;">
          <span style="display:inline-block;padding:3px 8px;border-radius:3px;background:<?php echo esc_attr($badge_bg); ?>;">
            <?php echo esc_html($label); ?>
          </span>
        </p>

        <p>
          <label for="up_schedule_start"><strong>Start</strong></label><br/>
          <input type="datetime-local" id="up_schedule_start" name="up_schedule_start"
                 value="<?php echo esc_attr($m['schedule_start']); ?>" style="width:100%;"/>
          <span class="description">Leave blank to go live immediately.</span>
        </p>

        <p>
          <label for="up_schedule_end"><strong>End</strong></label><br/>
          <input type="datetime-local" id="up_schedule_end" name="up_schedule_end"
                 value="<?php echo esc_attr($m['schedule_end']); ?>" style="width:100%;"/>
          <span class="description">Leave blank to run forever.</span>
        </p>

        <p class="description">
          Times use the site timezone (<?php echo esc_html(wp_timezone_string()); ?>).
          A schedule only ever hides a published popup — it never publishes a draft.
        </p>
        <?php
    }

    public function save_meta($post_id){
        if (!isset($_POST[self::NONCE]) || !wp_verify_nonce($_POST[self::NONCE], self::NONCE)) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $fields = [
            'mode','video_url','video_id','aspect_ratio','thumb_size','custom_thumb',
            'tile_style','card_title','card_subtitle','theme','show_title','title_position','show_duration','show_channel',
            'hover_effect','play_button_style','border_radius',
            'popup_style','modal_max_width','theater_max_width','theater_max_height','flyin_max_width','lock_scroll','autoplay','video_end','entrance_effect','close_color',
            'html','css','js',
            'trigger_type','trigger_value','delay_ms',
            'scroll_mode','scroll_percent','scroll_target',
            'frequency_mode','cooldown_minutes',
            'scope_mode','include_urls',
            'exclude_urls','exclude_cats',
            'schedule_start','schedule_end'
        ];
        foreach ($fields as $f){
            $key = "up_$f";
            $val = isset($_POST[$key]) ? $_POST[$key] : '';
            if (in_array($f, ['html','shortcode','css','js'], true)){
                // allow markup in these fields in admin
                update_post_meta($post_id, $key, $val);
            } elseif (in_array($f, ['schedule_start','schedule_end'], true)){
                // strict format validation; anything malformed stores as '' (unbounded)
                update_post_meta($post_id, $key, Anchor_UP_Schedule::sanitize_local($val));
            } else {
                update_post_meta($post_id, $key, sanitize_text_field($val));
            }
        }

        // Post-type scope is a checkbox group → store as a comma list of slugs.
        // Handled outside the loop above because the generic loop expects scalars.
        $scope_pts = ( isset($_POST['up_scope_post_types']) && is_array($_POST['up_scope_post_types']) )
            ? array_map('sanitize_key', wp_unslash($_POST['up_scope_post_types']))
            : [];
        update_post_meta($post_id, 'up_scope_post_types', implode(',', array_filter($scope_pts)));

        // When mode is video, derive video_id from URL for backward compatibility
        $mode = isset($_POST['up_mode']) ? sanitize_text_field($_POST['up_mode']) : '';
        $video_url = isset($_POST['up_video_url']) ? esc_url_raw($_POST['up_video_url']) : '';
        if ($mode === 'video' && $video_url !== '') {
            $parsed = $this->parse_video_url($video_url);
            if ($parsed) {
                update_post_meta($post_id, 'up_video_id', $parsed['id']);
                // Clear cached thumbnails so next render re-fetches at current
                // resolution and picks up any changes on the provider side.
                $sizes = ['maxres', 'standard', 'high', 'medium', 'default'];
                foreach ($sizes as $size) {
                    if ($parsed['provider'] === 'youtube') {
                        delete_transient('up_yt_' . $size . '_' . $parsed['id']);
                    } elseif ($parsed['provider'] === 'vimeo') {
                        delete_transient('up_vm_' . $size . '_' . $parsed['id']);
                    }
                }
            }
        }
    }

    private function parse_list($str){
        if (!is_string($str) || $str === '') return [];
        $parts = array_filter(array_map('trim', explode(',', $str)));
        return array_values($parts);
    }

    private function request_url_matches_any(array $needles){
        if (empty($needles)) return false;

        global $wp;
        $req_path = is_object($wp) && isset($wp->request) ? $wp->request : '';
        $current_full = home_url($req_path ? '/' . ltrim($req_path, '/') : '/');
        $cur = rtrim(strtolower($current_full), '/');

        foreach ($needles as $n){
            $n = trim($n);
            if ($n === '') continue;
            // make full URL if relative
            if (strpos($n, 'http://') !== 0 && strpos($n, 'https://') !== 0){
                $n = home_url($n);
            }
            $n = rtrim(strtolower($n), '/');
            if ($cur === $n) return true;
            if (strpos($cur, $n) === 0) return true;
        }
        return false;
    }

    private function post_has_excluded_category(array $cats){
        if (empty($cats) || !is_singular()) return false;

        $post_id = get_queried_object_id();
        if (!$post_id) return false;

        $wanted_ids = [];
        foreach ($cats as $c){
            $c = trim($c);
            if ($c === '') continue;
            if (ctype_digit($c)){
                $wanted_ids[] = (int)$c;
            } else {
                $term = get_term_by('slug', $c, 'category');
                if ($term && !is_wp_error($term)) $wanted_ids[] = (int)$term->term_id;
            }
        }
        if (empty($wanted_ids)) return false;

        $post_terms = wp_get_post_categories($post_id, ['fields' => 'ids']);
        if (empty($post_terms)) return false;

        return count(array_intersect($post_terms, $wanted_ids)) > 0;
    }

    private function is_excluded_for_request(array $meta){
        $urls = $this->parse_list($meta['exclude_urls']);
        $cats = $this->parse_list($meta['exclude_cats']);

        if ($this->request_url_matches_any($urls)) return true;
        if ($this->post_has_excluded_category($cats)) return true;

        return false;
    }

    /**
     * Include-side scoping: does this popup belong on the current request?
     * 'all' ships everywhere (default, backward compatible). 'include' ships only
     * on the listed URLs (prefix match, mirrors the exclusion URL logic).
     * 'post_types' ships only on singular views of the selected post types.
     * Runs during wp_enqueue_scripts, so is_singular()/the main query are ready.
     */
    private function matches_scope(array $meta){
        $mode = isset($meta['scope_mode']) ? $meta['scope_mode'] : 'all';

        if ($mode === 'include') {
            return $this->request_url_matches_any($this->parse_list($meta['include_urls']));
        }

        if ($mode === 'post_types') {
            $types = $this->parse_list($meta['scope_post_types']);
            if (empty($types)) return false; // scoped to post types but none chosen → nowhere
            return is_singular($types);
        }

        return true; // 'all' (or any unknown value) → site-wide
    }

    /**
     * Resolve a popup's schedule bounds to absolute UTC epochs, plus the
     * cache-envelope grace. Returns [ ?int $start, ?int $end, int $grace ].
     */
    private function schedule_bounds(array $m){
        $tz    = wp_timezone();
        $grace = (int) apply_filters('anchor_popup_schedule_cache_grace', DAY_IN_SECONDS);
        return [
            Anchor_UP_Schedule::to_epoch($m['schedule_start'], $tz),
            Anchor_UP_Schedule::to_epoch($m['schedule_end'], $tz),
            $grace,
        ];
    }

    private function get_published_popups(){
        $q = new WP_Query([
            'post_type' => self::CPT,
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'no_found_rows' => true,
        ]);
        $items = [];
        foreach ($q->posts as $p){
            $m = $this->get_meta($p->ID);

            // Schedule: drop popups outside the cache envelope. Popups that are
            // merely pending or just-expired still ship — the JS gate opens and
            // closes their window on pages served from the full-page cache.
            list($sched_start, $sched_end, $sched_grace) = $this->schedule_bounds($m);
            if (!Anchor_UP_Schedule::should_ship($sched_start, $sched_end, time(), $sched_grace)) continue;

            // Scope: only ship this popup's JSON on the pages it's actually used on.
            // Default 'all' preserves the historical site-wide behavior; 'include'
            // and 'post_types' let an author stop localizing every popup into every
            // page. Gating here (not in the JS payload) keeps the scope config off
            // the wire and out of page HTML.
            if (!$this->matches_scope($m)) continue;

            // For shortcode mode, process the shortcode content server-side
            $rendered_shortcode = '';
            if ( $m['mode'] === 'shortcode' && ! empty( $m['shortcode'] ) ) {
                $rendered_shortcode = do_shortcode( $m['shortcode'] );
            }

            // Normalize legacy youtube/vimeo modes to video
            $mode = $m['mode'];
            $provider = '';
            $video_id = $m['video_id'];
            $video_url = $m['video_url'];
            $video_thumb = '';
            $video_title = '';
            $video_duration = '';
            $video_channel = '';
            $aspect_ratio = $m['aspect_ratio'];

            if (in_array($mode, ['youtube', 'vimeo', 'video'], true)) {
                // Legacy modes: provider is the mode itself
                if ($mode === 'youtube' || $mode === 'vimeo') {
                    $provider = $mode;
                    // Reconstruct URL if not set
                    if ($video_url === '' && $video_id !== '') {
                        $video_url = $this->reconstruct_video_url($provider, $video_id);
                    }
                    $mode = 'video'; // normalize
                } else {
                    // Video mode: parse URL to get provider and ID
                    $parsed = $this->parse_video_url($video_url);
                    if ($parsed) {
                        $provider = $parsed['provider'];
                        $video_id = $parsed['id'];
                    }
                }

                // Fetch metadata
                if ($provider && $video_id) {
                    $meta = $this->fetch_video_meta($provider, $video_id, $m['thumb_size']);
                    $video_thumb = ! empty( $m['custom_thumb'] ) ? $m['custom_thumb'] : $meta['thumb'];
                    $video_title = $meta['title'];
                    $video_duration = $meta['duration'];
                    $video_channel = $meta['channel'];
                }
            }

            $popup_style = $m['popup_style'] ?: 'modal';
            $entrance = in_array($m['entrance_effect'], ['none', 'fade', 'zoom', 'slide-up'], true) ? $m['entrance_effect'] : 'zoom';

            /**
             * HTML that reaches the visitor as JSON inside a script. Must be handed on unchanged: Anchor Translate only
             * notes it here and translates it in the finished page.
             *
             * @param string $html
             * @param string $module 'universal_popups' or 'mega_menu'.
             * @param string[] $wrappers Classes of the elements the module's script will put around the HTML. They are not
             *                           on the page yet, but someone may have excluded one of them from translation.
             */
            $wrappers = self::wrapper_classes($mode, $popup_style, $entrance);
            $snippet_html = static function ($html) use ($wrappers) { return apply_filters('anchor_tools_snippet_html', $html, 'universal_popups', $wrappers); };

            $items[] = [
                'id' => (int)$p->ID,
                'title' => $p->post_title,
                'mode' => $mode,
                'provider' => $provider,
                'video_id' => $video_id,
                'video_url' => $video_url,
                'video_thumb' => $video_thumb,
                'video_title' => $video_title,
                'video_duration' => $video_duration,
                'video_channel' => $video_channel,
                'aspect_ratio' => $aspect_ratio,
                'popup_style' => $popup_style,
                'modal_max_width' => $m['modal_max_width'],
                'theater_max_width' => $m['theater_max_width'],
                'theater_max_height' => $m['theater_max_height'],
                'flyin_max_width' => $m['flyin_max_width'],
                'lock_scroll' => ($m['lock_scroll'] === '0' ? '0' : '1'),
                'autoplay' => ($m['autoplay'] === '1'),
                'video_end' => in_array($m['video_end'], ['hold', 'close'], true) ? $m['video_end'] : 'default',
                'entrance_effect' => $entrance,
                'close_color' => $m['close_color'],
                'html' => $snippet_html( do_shortcode( $m['html'] ) ), // HTML supports embedded shortcodes
                'shortcode_content' => $snippet_html( $rendered_shortcode ), // legacy pre-rendered shortcode content
                'css' => $m['css'],
                'js' => $m['js'],
                'trigger' => [
                    'type' => $m['trigger_type'],
                    'value' => $m['trigger_value'],
                    'delay' => (int)$m['delay_ms'],
                    'scrollMode' => $m['scroll_mode'],
                    'scrollPercent' => max(0, min(100, (int)$m['scroll_percent'])),
                    'scrollTarget' => $m['scroll_target'],
                ],
                'frequency' => [
                    'mode' => $m['frequency_mode'], // session or cooldown
                    'cooldownMinutes' => (int)$m['cooldown_minutes'],
                ],
                'exclude_urls' => $m['exclude_urls'],
                'exclude_cats' => $m['exclude_cats'],
                'schedule' => [
                    // Absolute UTC epochs, so the visitor's timezone is irrelevant.
                    'starts' => $sched_start,
                    'ends'   => $sched_end,
                ],
            ];
        }
        return $items;
    }

    /** Classes that assets/frontend.js puts around a popup's HTML, outermost first: keep in step with buildModalShell() and attach(). */
    private static function wrapper_classes($mode, $popup_style, $entrance){
        $outer = ['up-modal', 'up-style-' . $popup_style];
        if ($entrance !== 'none' && in_array($popup_style, ['modal', 'theater'], true)) {
            $outer[] = 'up-enter-' . $entrance;
        }
        return array_merge($outer, $mode === 'video' ? ['up-modal__dialog', 'up-video-after'] : ['up-content-wrap', 'up-content__inner']);
    }

    private function get_renderable_popup($post_id){
        $post = get_post((int) $post_id);
        if (!$post || $post->post_type !== self::CPT || $post->post_status !== 'publish') {
            return null;
        }

        // Schedule: strict gate, NOT the wide cache envelope used by get_published_popups().
        // shortcode_render() emits this popup's real content server-side — its CSS, its HTML and
        // a <script> block that executes — and nothing on the client gates that markup. So the
        // envelope's pending/recently-expired grace would leak a promo's content up to a day early
        // and keep it up a day late. Server-rendered content must be gated on the actual window.
        // Cost: on a full-page-cached page an embed appears/disappears only once the page
        // regenerates. Showing it late is strictly safer than leaking it early.
        $sched_meta = $this->get_meta($post->ID);
        list($sched_start, $sched_end, $sched_grace) = $this->schedule_bounds($sched_meta);
        if (!Anchor_UP_Schedule::is_active($sched_start, $sched_end, time())) {
            return null;
        }

        return $post;
    }

    public function admin_assets($hook){
        global $post;
        if (($hook === 'post-new.php' || $hook === 'post.php') && isset($post) && $post->post_type === self::CPT){
            wp_enqueue_media();
            if ( class_exists( 'Anchor_Preview_CSS' ) ) {
                Anchor_Preview_CSS::enqueue_for_admin();
            }
            $adir = plugin_dir_path(__FILE__) . 'assets/';
            Anchor_Monaco::enqueue( self::CPT );
            wp_enqueue_style('up-admin', Anchor_Asset_Loader::url('anchor-universal-popups/assets/admin.css'), [], (string) filemtime($adir . 'admin.css'));
            wp_enqueue_script('up-admin', Anchor_Asset_Loader::url('anchor-universal-popups/assets/admin.js'), ['jquery','anchor-monaco','anchor-preview'], (string) filemtime($adir . 'admin.js'), true);
        }
    }

    /**
     * Protect the popup CSS from WP Rocket's "Remove Unused CSS" (RUCSS).
     *
     * The popup overlay (backdrop, dialog, content-wrap, fly-in/drawer/theater
     * variants) is injected into the DOM by frontend.js at runtime, so it never
     * appears in the page's static HTML. RUCSS scans that static HTML, concludes
     * these selectors are "unused", and strips them from the page's optimized CSS
     * — on a per-URL basis. When that happens the popup loses its variant styling
     * and falls back to the base .up-modal rules (centered box + dark backdrop),
     * i.e. it renders as a modal even when configured as a fly-in. That is why the
     * fly-in "randomly" becomes a modal on some pages but not others.
     *
     * Safelisting these prefixes tells RUCSS to always keep them. Entries are
     * substring-matched against selectors, so '.up-modal' covers .up-modal,
     * .up-modal__*, and every .up-modal.up-style-* combination.
     *
     * @param array $safelist Existing RUCSS safelist.
     * @return array
     */
    public function rucss_safelist($safelist){
        $keep = [
            '.up-modal',        // backdrop, dialog, close, frame + all .up-style-* combos
            '.up-style-',        // theater / drawer / fly-in / fullscreen variant rules
            '.up-content-wrap',  // HTML content container
            '.up-content__inner',
            '.up-video-after',   // content region under a video
        ];
        if (!is_array($safelist)) {
            $safelist = [];
        }
        return array_values(array_unique(array_merge($safelist, $keep)));
    }

    /**
     * Load the popup stylesheet without blocking first paint. Popups are
     * hidden until a trigger fires (click / scroll / timer), so their CSS is
     * never needed for the initial render; the async swap pulls it off the
     * critical path. <noscript> fallback covers no-JS visitors (popups are
     * JS-driven anyway, but shortcode-rendered content should stay styled).
     */
    public function async_style_tag($tag, $handle, $href, $media){
        if ('up-frontend' !== $handle || is_admin()) {
            return $tag;
        }
        return '<link rel="stylesheet" id="' . esc_attr($handle) . '-css" href="' . esc_url($href) . '" media="print" onload="this.media=\'all\';this.onload=null;">'
            . '<noscript><link rel="stylesheet" href="' . esc_url($href) . '"></noscript>' . "\n";
    }

    public function frontend_assets(){
        $snippets = $this->get_published_popups();
        if (empty($snippets)) return;

        // Filter out items excluded for this request at server level
        $snippets = array_values(array_filter($snippets, function($sn){
            return !$this->is_excluded_for_request($sn);
        }));
        if (empty($snippets)) return;

        $adir = plugin_dir_path(__FILE__) . 'assets/';
        wp_enqueue_style('up-frontend', Anchor_Asset_Loader::url('anchor-universal-popups/assets/frontend.css'), [], (string) filemtime($adir . 'frontend.css'));
        wp_enqueue_script('up-frontend', Anchor_Asset_Loader::url('anchor-universal-popups/assets/frontend.js'), ['anchor-icons'], (string) filemtime($adir . 'frontend.js'), true);
        wp_localize_script('up-frontend', 'UP_SNIPPETS', $snippets);

        // Elements used as click triggers (class/id) should look interactive by
        // default, without the author hand-writing CSS. No !important so the
        // theme/author can still override. Selectors mirror the frontend JS.
        $trigger_selectors = [];
        foreach ($snippets as $sn) {
            $type  = isset($sn['trigger']['type']) ? $sn['trigger']['type'] : '';
            $value = isset($sn['trigger']['value']) ? $sn['trigger']['value'] : '';
            if ($type === 'class') {
                $sel = $this->class_trigger_selector($value);
            } elseif ($type === 'id') {
                $sel = $this->id_trigger_selector($value);
            } else {
                $sel = '';
            }
            if ($sel !== '') { $trigger_selectors[$sel] = true; }
        }
        if (!empty($trigger_selectors)) {
            wp_add_inline_style('up-frontend', implode(',', array_keys($trigger_selectors)) . '{cursor:pointer;}');
        }

        // Warm the connection to video hosts early so the background preload
        // (and click-to-play) is as fast as possible. Only for providers that
        // actually appear on this page.
        foreach ($snippets as $sn) {
            if (($sn['mode'] ?? '') === 'video' && !empty($sn['provider'])) {
                $this->preconnect_providers[$sn['provider']] = true;
            }
        }
        if (!empty($this->preconnect_providers)) {
            add_filter('wp_resource_hints', [$this, 'add_video_preconnect'], 10, 2);
        }
    }

    /** Escape a CSS identifier (mirrors the JS escapeCssIdentifier regex fallback). */
    private function escape_css_identifier($value){
        return preg_replace('/[^a-zA-Z0-9_-]/', '\\\\$0', trim((string) $value));
    }

    /** Build a class trigger selector, e.g. "btn cta" => ".btn.cta" (mirrors frontend JS). */
    private function class_trigger_selector($value){
        $out = '';
        foreach (preg_split('/\s+/', trim((string) $value)) as $part) {
            $part = preg_replace('/^[.#]+/', '', $part);
            if ($part === '') { continue; }
            $out .= '.' . $this->escape_css_identifier($part);
        }
        return $out;
    }

    /** Build an id trigger selector, e.g. "hero" => "#hero" (mirrors frontend JS). */
    private function id_trigger_selector($value){
        $value = preg_replace('/^#/', '', trim((string) $value));
        return $value !== '' ? '#' . $this->escape_css_identifier($value) : '';
    }

    /**
     * Add preconnect hints for the video providers present on this page.
     * Hooked onto WordPress's wp_resource_hints filter (fires in <head>).
     */
    public function add_video_preconnect($hints, $relation_type){
        if ($relation_type !== 'preconnect') return $hints;
        $map = [
            'youtube' => ['https://www.youtube.com', 'https://i.ytimg.com'],
            'vimeo'   => ['https://player.vimeo.com', 'https://i.vimeocdn.com'],
        ];
        foreach (array_keys($this->preconnect_providers) as $provider) {
            if (!empty($map[$provider])) {
                foreach ($map[$provider] as $url) {
                    $hints[] = $url;
                }
            }
        }
        return $hints;
    }

    public function shortcode_render($atts){
        $atts = shortcode_atts(['id' => 0, 'width' => ''], $atts);
        $post_id = (int)$atts['id'];
        if (!$post_id) return '';
        if (!$this->get_renderable_popup($post_id)) return '';
        $m = $this->get_meta($post_id);

        // Video mode: render a clickable video card
        if (in_array($m['mode'], ['video', 'youtube', 'vimeo'], true)) {
            return $this->render_video_card($post_id, $m, $atts['width']);
        }

        // Determine content based on mode. HTML runs through do_shortcode() so
        // any [shortcode] embedded in the HTML is processed; the legacy
        // shortcode mode is still honored for any popup not yet migrated.
        $content = '';
        if ( $m['mode'] === 'shortcode' && ! empty( $m['shortcode'] ) ) {
            $content = do_shortcode( $m['shortcode'] );
        } else {
            $content = do_shortcode( $m['html'] );
        }

        ob_start(); ?>
        <div class="up-embed-popup" data-up-embed="<?php echo esc_attr($post_id); ?>">
            <style><?php echo $m['css']; ?></style>
            <div class="up-embed-viewport"><?php echo $content; ?></div>
            <script>(function(){ try{ <?php echo $m['js']; ?> }catch(e){ console && console.error && console.error(e); } })();</script>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render a video card for shortcode embedding.
     */
    private function render_video_card($post_id, $m, $width = '') {
        // Resolve provider and video ID
        $provider = '';
        $video_id = $m['video_id'];
        $video_url = $m['video_url'];

        if ($m['mode'] === 'youtube' || $m['mode'] === 'vimeo') {
            $provider = $m['mode'];
            if ($video_url === '' && $video_id !== '') {
                $video_url = $this->reconstruct_video_url($provider, $video_id);
            }
        } else {
            $parsed = $this->parse_video_url($video_url);
            if ($parsed) {
                $provider = $parsed['provider'];
                $video_id = $parsed['id'];
            }
        }

        if (!$provider || !$video_id) {
            return '<!-- Universal Popup: Invalid video URL -->';
        }

        // Fetch metadata
        $meta = $this->fetch_video_meta($provider, $video_id, $m['thumb_size']);
        $thumb = ! empty( $m['custom_thumb'] ) ? $m['custom_thumb'] : $meta['thumb'];
        $title = $m['card_title'] !== '' ? $m['card_title'] : $meta['title'];
        $subtitle = $m['card_subtitle'];
        $duration = $meta['duration'];
        $channel = $meta['channel'];

        // Card settings
        $tile_style = $m['tile_style'];
        $theme = $m['theme'];
        $hover = $m['hover_effect'];
        $play_style = $m['play_button_style'];
        $radius = (int) $m['border_radius'];
        $show_title = $m['show_title'] === '1';
        $show_duration = $m['show_duration'] === '1' && $duration !== '';
        $show_channel = $m['show_channel'] === '1' && $channel !== '';

        // Convert aspect ratio to CSS value (cinematic forces 2.35:1)
        $ratio_map = [
            '16:9' => '16 / 9',
            '4:3'  => '4 / 3',
            '1:1'  => '1 / 1',
            '9:16' => '9 / 16',
            '21:9' => '21 / 9',
        ];
        if ($tile_style === 'cinematic') {
            $ratio_val = '2.35 / 1';
        } else {
            $ratio_val = isset($ratio_map[$m['aspect_ratio']]) ? $ratio_map[$m['aspect_ratio']] : '16 / 9';
        }

        // Build CSS classes
        $classes = [
            'up-video-card',
            'up-tiles-' . $tile_style,
            'up-theme-' . $theme,
            'up-hover-' . $hover,
            'up-play-' . $play_style,
        ];

        // Play button SVG
        $play_svg = $play_style !== 'none' ? $this->get_play_button_svg($play_style) : '';

        // Row tiles put their text beside the thumbnail, not over it.
        $is_row = $tile_style === 'row';
        if ($is_row && !$title) {
            // Provider titles need a Google API key, so a row can't rely on one.
            $title = get_the_title($post_id);
        }
        $has_meta = !$is_row && ($show_title || $show_channel);
        $title_pos = $m['title_position'] ?: 'bottom-left';

        // Build inline style
        $style = '--up-card-ratio: ' . esc_attr($ratio_val) . '; --up-card-radius: ' . esc_attr($radius) . 'px';
        if ($width !== '') {
            // Append px if numeric only
            $w = trim($width);
            if (is_numeric($w)) $w .= 'px';
            $style .= '; max-width: ' . esc_attr($w);
        }

        ob_start();
        ?>
        <div class="<?php echo esc_attr(implode(' ', $classes)); ?>" data-up-popup-id="<?php echo esc_attr($post_id); ?>" style="<?php echo $style; ?>" tabindex="0" role="button" aria-label="<?php echo esc_attr($title ?: 'Play video'); ?>">
            <div class="up-video-card__thumb" style="background-image: url('<?php echo esc_url($thumb); ?>')">
                <?php if ($play_svg): ?>
                <span class="up-video-card__play"><?php echo $play_svg; ?>
                <?php if ($has_meta && $title_pos === 'center'): ?>
                    <div class="up-video-card__meta up-meta-center">
                        <?php if ($show_title && $title): ?>
                        <span class="up-video-card__title"><?php echo esc_html($title); ?></span>
                        <?php endif; ?>
                        <?php if ($show_channel): ?>
                        <span class="up-video-card__channel"><?php echo esc_html($channel); ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                </span>
                <?php endif; ?>
                <?php if ($show_duration): ?>
                <span class="up-video-card__duration"><?php echo esc_html($duration); ?></span>
                <?php endif; ?>
                <?php if ($has_meta && $title_pos !== 'center'): ?>
                <div class="up-video-card__meta up-meta-<?php echo esc_attr($title_pos); ?>">
                    <?php if ($show_title && $title): ?>
                    <span class="up-video-card__title"><?php echo esc_html($title); ?></span>
                    <?php endif; ?>
                    <?php if ($show_channel): ?>
                    <span class="up-video-card__channel"><?php echo esc_html($channel); ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php if ($is_row): ?>
            <div class="up-video-card__body">
                <?php if ($title): ?>
                <span class="up-video-card__title"><?php echo esc_html($title); ?></span>
                <?php endif; ?>
                <?php if ($subtitle !== ''): ?>
                <span class="up-video-card__subtitle"><?php echo esc_html($subtitle); ?></span>
                <?php endif; ?>
                <?php if ($show_channel): ?>
                <span class="up-video-card__subtitle"><?php echo esc_html($channel); ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
