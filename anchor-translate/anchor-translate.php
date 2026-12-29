<?php
/**
 * Anchor Tools module: Anchor Translate.
 *
 * Every public page also exists under a language prefix (/es/about/). It is the English page, rendered by
 * WordPress as usual and translated in the same request with the Google Cloud Translation API. This file
 * boots the parts; the settings screen is includes/class-admin.php.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Module {

    const OPTION_KEY = 'anchor_translate_options';
    const PAGE_SLUG  = 'anchor-translate';

    const DEFAULTS = [
        'enabled'           => false,
        'default_language'  => 'en',
        'languages'         => "en:English\nes:Español",
        'exclude_selectors' => '',
        'preserve_phrases'  => '',
    ];

    private $language;
    private $purger;
    private $opts = [];

    /** Stored settings over the defaults. */
    public static function options(): array {
        return array_merge( self::DEFAULTS, (array) get_option( self::OPTION_KEY, [] ) );
    }

    public function is_activated() {
        return ! empty( self::options()['enabled'] );
    }

    public function __construct() {
        self::load_includes();

        $this->opts     = self::options();
        $this->language = new Anchor_Translate_Language( $this->opts );
        $this->purger   = new Anchor_Translate_Cache_Purger( $this->language );

        add_action( 'update_option_' . self::OPTION_KEY, [ $this, 'on_options_updated' ], 10, 2 );
        add_action( 'add_option_' . self::OPTION_KEY, [ $this, 'on_options_added' ], 10, 2 );

        ( new Anchor_Translate_Admin( $this->supported() ) )->hook();

        if ( ! $this->supported() ) {
            add_action( 'admin_notices', [ $this, 'print_unsupported_notice' ] );
            foreach ( Anchor_Translate_Shortcode::TAGS as $tag ) {
                add_shortcode( $tag, '__return_empty_string' ); // Or pages would show the shortcode itself.
            }
            return;
        }

        // One query for what every request asks for and usually does not exist.
        wp_prime_option_caches( [ Anchor_Translate_Schema::VERSION_OPTION, Anchor_Translate_Legacy::DONE_OPTION, Anchor_Translate_Legacy::MARKER ] );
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
        foreach ( [ 'schema', 'named-lock', 'target-codes', 'breaker', 'phrase-store', 'spend-ledger', 'segment', 'connection', 'phrase-buyer', 'request', 'network', 'language', 'snippets', 'page-translator', 'buying-permit', 'missing-notice', 'redirects', 'public-page', 'head-signals', 'seo', 'sitemap', 'private-visit', 'memory', 'safety-net', 'response', 'cache-purger', 'legacy', 'shortcode', 'large-pages', 'settings-input', 'slug-conflicts', 'admin-actions', 'status-panel', 'admin' ] as $name ) {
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
        if ( $this->is_activated() ) {
            $seo = new Anchor_Translate_Seo( $this->language );
            $seo->hook();
            ( new Anchor_Translate_Sitemap( $this->language, $seo ) )->hook();
        }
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
        if ( ! $was_enabled && $is_enabled && Anchor_Translate_Schema::maybe_install( true ) ) {
            Anchor_Translate_Spend_Ledger::grant_warm_allowance();
        }
        if ( ! $is_enabled ) {
            wp_clear_scheduled_hook( Anchor_Translate_Schema::CRON_HOOK );
        }
        Anchor_Translate_Cache_Purger::purge_everything();
    }
}
