<?php
/**
 * Anchor Tools module: Anchor Translate.
 *
 * Every public page also exists under a language prefix (/es/about/). It is the English page, rendered by
 * WordPress as usual and translated in the same request with the Google Cloud Translation API. This file
 * boots the parts and holds the settings screen.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Module {

    const OPTION_KEY = 'anchor_translate_options';
    const PAGE_SLUG  = 'anchor-translate';

    private $language;
    private $purger;
    private $opts = [];

    private function defaults() {
        return [
            'enabled'           => false,
            'default_language'  => 'en',
            'languages'         => "en:English\nes:Español",
            'exclude_selectors' => '',
            'preserve_phrases'  => '',
        ];
    }

    public function is_activated() {
        $opts = $this->get_options();
        return ! empty( $opts['enabled'] );
    }

    public function get_options() {
        return array_merge( $this->defaults(), (array) get_option( self::OPTION_KEY, [] ) );
    }

    public function __construct() {
        self::load_includes();

        $this->opts     = $this->get_options();
        $this->language = new Anchor_Translate_Language( $this->opts );
        $this->purger   = new Anchor_Translate_Cache_Purger( $this->language );

        add_filter( 'anchor_settings_tabs', [ $this, 'register_tab' ], 100 );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_post_anchor_translate_test_api', [ $this, 'handle_api_test' ] );
        add_action( 'admin_post_anchor_translate_deactivate_cleanup', [ $this, 'handle_deactivate_cleanup' ] );
        add_action( 'update_option_' . self::OPTION_KEY, [ $this, 'on_options_updated' ], 10, 2 );
        add_action( 'add_option_' . self::OPTION_KEY, [ $this, 'on_options_added' ], 10, 2 );

        if ( ! $this->supported() ) {
            add_action( 'admin_notices', [ $this, 'print_unsupported_notice' ] );
            foreach ( Anchor_Translate_Shortcode::TAGS as $tag ) {
                add_shortcode( $tag, '__return_empty_string' ); // Or pages would show the shortcode itself.
            }
            return;
        }

        Anchor_Translate_Legacy::hook();
        if ( ! is_admin() ) {
            $this->boot_frontend();
        }
        if ( $this->is_activated() ) {
            $this->boot_translation();
        }
    }

    public static function load_includes(): void {
        $dir = __DIR__ . '/includes/';
        foreach ( [ 'schema', 'phrase-store', 'spend-ledger', 'segment', 'phrase-buyer', 'request', 'language', 'page-translator', 'page-lock', 'missing-notice', 'redirects', 'private-visit', 'memory', 'safety-net', 'response', 'cache-purger', 'legacy', 'shortcode' ] as $name ) {
            require_once $dir . 'class-' . $name . '.php';
        }
    }

    /** Pages are read with WordPress's own HTML API, complete enough since 6.5. */
    protected function supported(): bool {
        return method_exists( 'WP_HTML_Tag_Processor', 'next_token' );
    }

    public function print_unsupported_notice(): void {
        if ( current_user_can( 'manage_options' ) ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'Anchor Translate needs WordPress 6.5 or newer. Translated pages are off until WordPress is updated.', 'anchor-schema' ) . '</p></div>';
        }
    }

    private function boot_translation(): void {
        Anchor_Translate_Schema::maybe_install(); // When this fails the buyer and the ledger refuse to spend.
        add_action( 'init', [ $this, 'schedule_prune' ] );
        add_action( Anchor_Translate_Schema::CRON_HOOK, [ Anchor_Translate_Phrase_Store::class, 'prune' ] );
        $this->purger->hook();
        ( new Anchor_Translate_Private_Visit() )->hook();

        // REST_REQUEST is not defined this early; /es/wp-json/ is sent to its real address below.
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || isset( $_GET['rest_route'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) { // phpcs:ignore WordPress.Security.NonceVerification
            return;
        }
        $this->leave_prefix_off_endpoints();
        if ( Anchor_Translate_Request::boot( $this->language ) ) {
            ( new Anchor_Translate_Redirects( $this->language ) )->hook();
            Anchor_Translate_Missing_Notice::hook();
            ( new Anchor_Translate_Response( $this->language, $this->opts ) )->start();
        }
    }

    /** /es/wp-login.php and /es/about/photo.jpg do not exist: send the visitor to the address that does. */
    private function leave_prefix_off_endpoints(): void {
        $home   = wp_parse_url( home_url( '/' ) );
        $target = Anchor_Translate_Request::misplaced( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), $home['path'] ?? '/', $this->language->get_non_default_codes() );
        if ( null !== $target && Anchor_Translate_Request::is_read() ) {
            Anchor_Translate_Redirects::send( $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $target );
            exit;
        }
    }

    public function schedule_prune(): void {
        if ( ! wp_next_scheduled( Anchor_Translate_Schema::CRON_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Anchor_Translate_Schema::CRON_HOOK );
        }
    }

    private function boot_frontend() {
        $shortcode = new Anchor_Translate_Shortcode( $this->language );
        $shortcode->init();

        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend' ] );
        add_action( 'wp_head', [ $this, 'emit_default_language_hreflang' ], 1 );
    }

    /**
     * Emit the hreflang cluster on DEFAULT-language (untranslated) pages.
     *
     * hreflang annotation must be reciprocal — if /es/ points at / but / does
     * not point back at /es/, Google discards the pairing and the translated
     * set earns no international-targeting benefit at all.
     */
    public function emit_default_language_hreflang() {
        if ( ! $this->is_activated() || ! $this->language->is_default() ) {
            return;
        }
        // Only annotate real, indexable destinations.
        if ( is_404() || is_search() || is_feed() || is_preview() ) {
            return;
        }
        if ( count( $this->language->get_enabled() ) < 2 ) {
            return;
        }

        $source = Anchor_Translate_Language::canonical_url(
            $this->language->get_source_url_for_current_request()
        );

        foreach ( $this->language->get_enabled() as $code => $label ) {
            printf(
                '<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                esc_attr( $code ),
                esc_url( $this->language->localize_url( $source, $code ) )
            );
        }

        printf(
            '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
            esc_url( $this->language->localize_url( $source, $this->language->get_default() ) )
        );
    }

    public function enqueue_frontend() {
        if ( ! $this->is_activated() ) {
            return;
        }
        $css_file = ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/assets/anchor-translate.css';
        $css_ver  = file_exists( $css_file ) ? filemtime( $css_file ) : time();

        wp_enqueue_style(
            'anchor-translate',
            Anchor_Asset_Loader::url( 'anchor-translate/assets/anchor-translate.css' ),
            [],
            $css_ver
        );
    }

    /** The first save ever creates the option, which WordPress announces differently. */
    public function on_options_added( $option, $value ) {
        $this->on_options_updated( [], $value );
    }

    public function on_options_updated( $old_value, $value ) {
        $was_enabled = ! empty( $old_value['enabled'] );
        $is_enabled  = ! empty( $value['enabled'] );

        // Switching on means a whole site is about to be translated for the first time, which the daily cap
        // is deliberately too small for. The tables must exist before the pool can be granted.
        if ( ! $was_enabled && $is_enabled && Anchor_Translate_Schema::maybe_install() ) {
            Anchor_Translate_Spend_Ledger::grant_warm_allowance();
        }
        if ( ! $is_enabled ) {
            wp_clear_scheduled_hook( Anchor_Translate_Schema::CRON_HOOK );
        }
        $this->purger->purge_everything();
    }

    public function register_tab( $tabs ) {
        $tabs['translate'] = [
            'label'    => __( 'Translate', 'anchor-schema' ),
            'callback' => [ $this, 'render_tab_content' ],
        ];
        return $tabs;
    }

    public function register_settings() {
        register_setting( 'anchor_translate_group', self::OPTION_KEY, [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_options' ],
            'default'           => [],
        ] );

        add_settings_section(
            'at_activation',
            __( 'Activation', 'anchor-schema' ),
            fn() => print '<p>' . esc_html__( 'Anchor Translate is inactive by default. While inactive, no translated URLs are routed and no remote requests are made. Activate only after configuring your Google Cloud API key and verifying the test below.', 'anchor-schema' ) . '</p>',
            self::PAGE_SLUG
        );

        add_settings_field( 'enabled', __( 'Activate Translation', 'anchor-schema' ), [ $this, 'field_enabled' ], self::PAGE_SLUG, 'at_activation' );

        add_settings_section(
            'at_languages',
            __( 'Languages', 'anchor-schema' ),
            fn() => print '<p>' . esc_html__( 'Define the default language and enabled translated languages. The default language uses normal URLs, translated languages use language-prefixed URLs.', 'anchor-schema' ) . '</p>',
            self::PAGE_SLUG
        );

        add_settings_field( 'default_language', __( 'Default Language Code', 'anchor-schema' ), [ $this, 'field_text' ], self::PAGE_SLUG, 'at_languages', [ 'key' => 'default_language', 'placeholder' => 'en', 'class' => 'small-text' ] );
        add_settings_field( 'languages', __( 'Enabled Languages', 'anchor-schema' ), [ $this, 'field_textarea' ], self::PAGE_SLUG, 'at_languages', [ 'key' => 'languages', 'placeholder' => "en:English\nes:Español", 'rows' => 6 ] );

        add_settings_section(
            'at_api',
            __( 'Google Cloud Translation API', 'anchor-schema' ),
            fn() => print '<p>' . esc_html__( 'Each page is translated on the server when it is first visited in a language. Translated sentences are kept, so only new or edited ones are bought again.', 'anchor-schema' ) . '</p>',
            self::PAGE_SLUG
        );

        add_settings_field( 'api_status', __( 'Shared API Key', 'anchor-schema' ), [ $this, 'field_api_status' ], self::PAGE_SLUG, 'at_api' );

        add_settings_section(
            'at_exclusions',
            __( 'Exclusions', 'anchor-schema' ),
            fn() => print '<p>' . esc_html__( 'Control what gets translated. One entry per line. These elements will be skipped by the server-side translator.', 'anchor-schema' ) . '</p>',
            self::PAGE_SLUG
        );

        add_settings_field( 'exclude_selectors', __( 'Exclude CSS Selectors', 'anchor-schema' ), [ $this, 'field_textarea' ], self::PAGE_SLUG, 'at_exclusions', [ 'key' => 'exclude_selectors', 'placeholder' => ".my-brand-widget\n#untranslated-section", 'rows' => 4, 'description' => 'CSS class (.classname) or ID (#id) selectors. Content inside matching elements will not be translated.' ] );
        add_settings_field( 'preserve_phrases', __( 'Preserve Phrases', 'anchor-schema' ), [ $this, 'field_textarea' ], self::PAGE_SLUG, 'at_exclusions', [ 'key' => 'preserve_phrases', 'placeholder' => "Acme Corp\nPowered by Widget™", 'rows' => 4, 'description' => 'Branded terms or phrases that should never be translated.' ] );
    }

    public function field_enabled() {
        $opts    = $this->get_options();
        $checked = ! empty( $opts['enabled'] );
        printf(
            '<label><input type="checkbox" name="%s[enabled]" value="1" %s /> %s</label>',
            esc_attr( self::OPTION_KEY ),
            checked( $checked, true, false ),
            esc_html__( 'Enable translated URLs and serve translated responses', 'anchor-schema' )
        );
        echo '<p class="description">' . esc_html__( 'When unchecked, /es/ and other language-prefixed URLs return 404 and no translation requests are made. Required to be on for the [anchor_translate_switcher] shortcode to render.', 'anchor-schema' ) . '</p>';
    }

    public function field_text( $args ) {
        $opts  = $this->get_options();
        $class = $args['class'] ?? 'regular-text';
        printf(
            '<input type="text" name="%s[%s]" value="%s" class="%s" placeholder="%s" />',
            esc_attr( self::OPTION_KEY ),
            esc_attr( $args['key'] ),
            esc_attr( $opts[ $args['key'] ] ?? '' ),
            esc_attr( $class ),
            esc_attr( $args['placeholder'] ?? '' )
        );
    }

    public function field_textarea( $args ) {
        $opts = $this->get_options();
        $rows = $args['rows'] ?? 5;
        printf(
            '<textarea name="%s[%s]" class="large-text" rows="%d" placeholder="%s">%s</textarea>',
            esc_attr( self::OPTION_KEY ),
            esc_attr( $args['key'] ),
            (int) $rows,
            esc_attr( $args['placeholder'] ?? '' ),
            esc_textarea( $opts[ $args['key'] ] ?? '' )
        );
        if ( ! empty( $args['description'] ) ) {
            echo '<p class="description">' . wp_kses_post( $args['description'] ) . '</p>';
        }
    }

    public function field_api_status() {
        $options = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
        $has_key = '' !== trim( (string) ( $options['google_api_key'] ?? '' ) );
        $status  = $has_key
            ? __( 'Configured in Anchor Tools > General.', 'anchor-schema' )
            : __( 'Missing. Add a Google Cloud API key in Anchor Tools > General.', 'anchor-schema' );

        echo '<p><strong>' . esc_html( $status ) . '</strong></p>';

        if ( $has_key ) {
            $url = wp_nonce_url(
                add_query_arg(
                    [
                        'action' => 'anchor_translate_test_api',
                    ],
                    admin_url( 'admin-post.php' )
                ),
                'anchor_translate_test_api'
            );
            echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Test Translation API', 'anchor-schema' ) . '</a></p>';
        }

        echo '<p class="description">' . esc_html__( 'The API key must allow server-side requests and have Cloud Translation API enabled in Google Cloud.', 'anchor-schema' ) . '</p>';

        // Spend is metered but was previously invisible here, which is how a
        // runaway cache miss ran for two months before the cloud bill showed it.
        $spent = Anchor_Translate_Spend_Ledger::spent_today();
        $limit = Anchor_Translate_Spend_Ledger::limit();
        $warm  = Anchor_Translate_Spend_Ledger::warm_remaining();
        $left  = max( 0, $limit - $spent ) + $warm;

        printf(
            '<p><strong>%s</strong> %s</p>',
            esc_html__( 'Characters translated today:', 'anchor-schema' ),
            esc_html( sprintf( '%s / %s (%s)', number_format_i18n( $spent ), number_format_i18n( $limit ),
                $left <= 0
                    ? __( 'cap reached — pages that are not translated yet redirect to the default language until midnight UTC', 'anchor-schema' )
                    : sprintf( __( '%s remaining', 'anchor-schema' ), number_format_i18n( $left ) )
            ) )
        );

        if ( $warm > 0 ) {
            printf(
                '<p><strong>%s</strong> %s</p>',
                esc_html__( 'First-run allowance remaining:', 'anchor-schema' ),
                esc_html( sprintf(
                    /* translators: %s: character count */
                    __( '%s characters — a one-time pool for translating this site for the first time. It is used only after the daily cap is spent, and is refilled if you switch translation off and on again.', 'anchor-schema' ),
                    number_format_i18n( $warm )
                ) )
            );
        }

        echo '<p class="description">' . esc_html__( 'Google Cloud Translation bills per character, with the first 500,000 per month free across your whole billing account. Each phrase is bought once, and an edit re-bills only the sentences that changed, so a healthy steady state is close to zero per day.', 'anchor-schema' ) . '</p>';
    }

    public function sanitize_options( $input ) {
        return [
            'enabled'           => ! empty( $input['enabled'] ),
            'default_language'  => sanitize_text_field( $input['default_language'] ?? 'en' ),
            'languages'         => sanitize_textarea_field( $input['languages'] ?? "en:English\nes:Español" ),
            'exclude_selectors' => sanitize_textarea_field( $input['exclude_selectors'] ?? '' ),
            'preserve_phrases'  => sanitize_textarea_field( $input['preserve_phrases'] ?? '' ),
        ];
    }

    public function render_tab_content() {
        $api_test = isset( $_GET['anchor_translate_api_test'] ) ? sanitize_text_field( $_GET['anchor_translate_api_test'] ) : '';
        $message  = isset( $_GET['anchor_translate_message'] ) ? sanitize_text_field( wp_unslash( $_GET['anchor_translate_message'] ) ) : '';

        if ( $api_test ) {
            $class = $api_test === 'success' ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
        }
        ?>
        <form method="post" action="options.php">
            <?php
            settings_fields( 'anchor_translate_group' );
            do_settings_sections( self::PAGE_SLUG );
            submit_button();
            ?>
        </form>

        <hr />
        <h2><?php esc_html_e( 'Shortcode', 'anchor-schema' ); ?></h2>
        <p><?php esc_html_e( 'Place this shortcode anywhere to display the language switcher:', 'anchor-schema' ); ?></p>
        <code>[anchor_translate_switcher]</code>
        <p class="description"><?php esc_html_e( 'Styles: flags (default), text, both, code, flags_code. Example: [anchor_translate_switcher style="both"]', 'anchor-schema' ); ?></p>

        <hr />
        <h2><?php esc_html_e( 'Deactivate &amp; Clean Up', 'anchor-schema' ); ?></h2>
        <p><?php esc_html_e( 'One-click rollback: turns translation off, so /es/ (and other language-prefixed) URLs return 404, deletes all stored translations, and purges page caches. Safe to run even on sites that never activated translation — useful for clearing residue from earlier plugin versions.', 'anchor-schema' ); ?></p>
        <?php
        $cleanup_url = wp_nonce_url(
            add_query_arg( [ 'action' => 'anchor_translate_deactivate_cleanup' ], admin_url( 'admin-post.php' ) ),
            'anchor_translate_deactivate_cleanup'
        );
        ?>
        <p><a class="button button-secondary" href="<?php echo esc_url( $cleanup_url ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Deactivate Anchor Translate and clear all translated URLs and caches?', 'anchor-schema' ) ); ?>');"><?php esc_html_e( 'Deactivate &amp; Clean Up', 'anchor-schema' ); ?></a></p>
        <?php
    }

    public function handle_api_test() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do that.', 'anchor-schema' ) );
        }

        check_admin_referer( 'anchor_translate_test_api' );

        $enabled = array_keys( $this->language->get_enabled() );
        $default = $this->language->get_default();
        $target  = $default === 'es' ? 'en' : 'es';

        foreach ( $enabled as $code ) {
            if ( $code !== $default ) {
                $target = $code;
                break;
            }
        }

        $result = ( new Anchor_Translate_Phrase_Buyer() )->test_connection( $default, $target );
        if ( is_wp_error( $result ) ) {
            $status  = 'error';
            $message = $result->get_error_message();
        } else {
            $status  = 'success';
            $message = sprintf(
                __( 'Translation API is working. Sample response for %1$s: %2$s', 'anchor-schema' ),
                $target,
                $result
            );
        }

        $url = add_query_arg(
            [
                'page'                      => 'anchor-schema',
                'tab'                       => 'translate',
                'anchor_translate_api_test' => $status,
                'anchor_translate_message'  => $message,
            ],
            admin_url( 'options-general.php' )
        );

        wp_safe_redirect( $url );
        exit;
    }

    public function handle_deactivate_cleanup() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do that.', 'anchor-schema' ) );
        }
        check_admin_referer( 'anchor_translate_deactivate_cleanup' );

        $opts = $this->get_options();
        $opts['enabled'] = false;
        update_option( self::OPTION_KEY, $opts, false );

        // Saving only fires its hook when something changed, so do not rely on it. The spend ledger stays:
        // clearing it would hand back today's cap.
        wp_clear_scheduled_hook( Anchor_Translate_Schema::CRON_HOOK );
        Anchor_Translate_Legacy::remove();
        Anchor_Translate_Phrase_Store::clear();
        delete_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION );
        $this->purger->purge_everything();

        $url = add_query_arg(
            [
                'page'                      => 'anchor-schema',
                'tab'                       => 'translate',
                'anchor_translate_api_test' => 'success',
                'anchor_translate_message'  => __( 'Anchor Translate deactivated. Translated URLs now return 404, stored translations deleted. Allow your CDN/page cache a moment to clear; submit URL removals in Search Console if needed.', 'anchor-schema' ),
            ],
            admin_url( 'options-general.php' )
        );
        wp_safe_redirect( $url );
        exit;
    }
}
