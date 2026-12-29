<?php
/**
 * Anchor Translate — what may be bought from Google, judged by the page rather than by who is looking.
 *
 * One answer for two questions that must agree: may this page be translated anew (Response), and may its
 * translated address be offered to search engines (Seo).
 *
 * A page sent with Cache-Control "private" or "no-store", or with DONOTCACHEPAGE, may hold something about the
 * visitor. Three senders say nothing of the kind and are told apart: this module, Anchor Compliance's banner (it
 * depends on the visitor's consent choice only) and PHP's session_start().
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Public_Page {

    /** Query args that only say which public content this is. */
    const CONTENT_ARGS = [ 'page', 'paged', 'p', 'page_id' ];

    /** @var bool The nocache_headers() call under way is this module's own. */
    private static $own = false;
    /** @var string Cache-Control as this module sent it. */
    private static $own_header = '';
    /** @var bool DONOTCACHEPAGE was defined by this module or for the consent banner, not by the page. */
    private static $own_constant = false;
    /** @var bool The consent banner needs DONOTCACHEPAGE, and leaves it to us to define it. */
    private static $deferred = false;
    /** @var bool WordPress or a plugin called nocache_headers() for this page. */
    private $nocache = false;
    /** @var string|null Cache-Control as the consent banner sent it. */
    private $banner_header = null;
    /** @var bool The page has said it is private. Remembered, because a later Cache-Control header replaces that one. */
    private $was_private = false;

    /** Create early: nocache_headers() is only seen from then on. */
    public function __construct() {
        add_filter( 'nocache_headers', [ $this, 'note_nocache' ] );
        add_action( 'send_headers', [ $this, 'forget_core_call' ] );
        add_filter( 'anchor_compliance_defer_donotcachepage', [ $this, 'note_consent_banner' ], 10, 2 );
        // The consent banner, session_start() and cache plugins replace the page's own header: look before they do.
        foreach ( [ [ 'init', PHP_INT_MAX ], [ 'wp_loaded', PHP_INT_MAX ], [ 'template_redirect', PHP_INT_MIN ], [ 'template_redirect', PHP_INT_MAX ], [ 'wp_head', PHP_INT_MIN ] ] as [ $hook, $priority ] ) {
            add_action( $hook, [ $this, 'note_private_header' ], $priority, 0 );
        }
        // Before the output buffers are closed, which is when page caches look at the constant.
        add_action( 'shutdown', [ __CLASS__, 'define_deferred' ], Anchor_Translate_Response::PRIORITY - 1, 0 );
    }

    public function note_private_header(): void {
        $this->was_private = $this->was_private || $this->has_private_header( headers_list() );
    }

    /**
     * The consent banner is about to forbid caching. A constant cannot tell who defined it, and once it exists the
     * page cannot define it too, so we define the banner's later: see define_deferred().
     *
     * @return bool True: the banner must not define it.
     */
    public function note_consent_banner( $defer, $header ): bool {
        $this->note_private_header();
        $this->banner_header = (string) $header;
        self::$deferred      = true;
        return true;
    }

    /** Define DONOTCACHEPAGE for the consent banner, unless the page has done so itself by now. */
    public static function define_deferred(): void {
        if ( self::$deferred ) {
            self::$deferred = false;
            self::define_own();
        }
    }

    /**
     * Kinsta, for one, stores a page or a redirect whatever its Cache-Control, Expires, X-Accel-Expires and
     * Set-Cookie say. nginx, which such hosts run, never stores one with this.
     */
    public static function refuse_every_cache(): void {
        if ( ! headers_sent() ) {
            header( 'Vary: *' );
        }
    }

    /** Forbid caching for reasons of our own, without it counting against the page. */
    public static function send_own_no_cache(): void {
        self::quietly( 'nocache_headers' );
        self::refuse_every_cache();
        self::$own_header = (string) ( self::quietly( 'wp_get_nocache_headers' )['Cache-Control'] ?? '' );
        self::define_own();
    }

    private static function define_own(): void {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
            self::$own_constant = true;
        }
    }

    /** Before WordPress 6.8 the headers it sends for private pages do not say so; the call itself does. */
    public function note_nocache( $headers ) {
        $this->nocache = $this->nocache || ! self::$own;
        return $headers;
    }

    /** Core has just sent its headers, with no-cache ones to anyone logged in: that says nothing about the page. */
    public function forget_core_call(): void {
        if ( is_user_logged_in() ) {
            $this->nocache = false;
        }
    }

    /**
     * Whether an anonymous visitor's view of this page may be sent to Google.
     *
     * @param string[] $headers Response headers so far.
     */
    public function may_be_bought( array $headers ): bool {
        if ( $this->nocache || $this->was_private || $this->has_private_header( $headers )
            || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE && ! self::$own_constant ) ) {
            return false;
        }
        /**
         * Whether this page may hold something about the visitor, so that nothing on it is sent to Google and its
         * translated address is not offered to search engines. For plugins that show personal content on an
         * ordinary-looking URL. Only asked when nothing else marked the page, so it can add protection but never
         * take it away.
         *
         * Needed by code that sends a private Cache-Control header and then calls session_start() in the same
         * callback: PHP replaces the header before anyone can see it. The same goes for two callbacks with no look
         * at the headers between them; see __construct() for when that is.
         *
         * It is about the page being shown. The sitemap lists pages without showing them, so it cannot ask: use
         * anchor_translate_sitemap_includes_post for that.
         *
         * @param bool $personal Default false.
         */
        return ! apply_filters( 'anchor_translate_is_personal', false );
    }

    /** Whether a query arg names public content, such as ?page_id=5 on a site with plain permalinks. */
    public static function is_content_arg( $name, $value ): bool {
        return in_array( $name, self::CONTENT_ARGS, true ) && is_string( $value ) && ctype_digit( $value );
    }

    /** Run something of ours that calls nocache_headers(), without it counting against the page. */
    public static function quietly( callable $call ) {
        $before    = self::$own;
        self::$own = true;
        try {
            return $call();
        } finally {
            self::$own = $before;
        }
    }

    /** Whether the page itself sent Cache-Control "private" or "no-store". */
    private function has_private_header( array $headers ): bool {
        foreach ( $headers as $i => $header ) {
            if ( preg_match( '/^cache-control\s*:\s*(.*(?<![\w-])(?:private|no-store)(?![\w-]).*)$/i', $header, $m )
                && ! $this->says_nothing_about_the_visitor( trim( $m[1] ), (string) ( $headers[ $i - 1 ] ?? '' ) ) ) {
                return true;
            }
        }
        return false;
    }

    /** @param string $previous The header sent just before this one. */
    private function says_nothing_about_the_visitor( string $value, string $previous ): bool {
        return $value === $this->banner_header
            || ( '' !== self::$own_header && $value === self::$own_header )
            || ( is_user_logged_in() && self::quietly( 'wp_get_nocache_headers' )['Cache-Control'] === $value )
            || self::is_session_default( $value, $previous );
    }

    /**
     * What session_start() sends by itself (session_cache_limiter()), which some themes cause on every page. PHP sends
     * it right after its session cookie or its Expires date of 1981; a page that sends the same value itself puts it at
     * the end of the list. A visitor who arrives with a session may have something in it, so for them it counts.
     */
    private static function is_session_default( string $value, string $previous ): bool {
        return ! isset( $_COOKIE[ session_name() ] )
            && preg_match( '/^(?:no-store, no-cache, must-revalidate|private, max-age=\d+)$/', $value )
            && preg_match( '/^(?:Expires: Thu, 19 Nov 1981 08:52:00 GMT$|Set-Cookie: ' . preg_quote( session_name(), '/' ) . '=)/', $previous );
    }
}
