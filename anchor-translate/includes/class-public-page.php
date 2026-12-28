<?php
/**
 * Anchor Translate — what may be bought from Google, judged by the page rather than by who is looking.
 *
 * One answer for two questions that must agree: may this page be translated anew (Response), and may its
 * translated address be offered to search engines (Seo).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Public_Page {

    /** Query args that only say which public content this is. */
    const CONTENT_ARGS = [ 'page', 'paged', 'p', 'page_id' ];

    /** @var bool The nocache_headers() call under way is this module's own. */
    private static $own = false;
    /** @var bool WordPress or a plugin called nocache_headers() for this page. */
    private $nocache = false;

    /** Create early: nocache_headers() is only seen from then on. */
    public function __construct() {
        add_filter( 'nocache_headers', [ $this, 'note_nocache' ] );
        add_action( 'send_headers', [ $this, 'forget_core_call' ] );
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
        if ( $this->nocache ) {
            return false;
        }
        foreach ( $headers as $header ) {
            if ( preg_match( '/^cache-control\s*:\s*(.*\bprivate\b.*)$/i', $header, $m ) && ! self::is_core_staff_header( trim( $m[1] ) ) ) {
                return false;
            }
        }
        /**
         * Whether this page may hold something about the visitor, so that nothing on it is sent to Google and its
         * translated address is not offered to search engines. For plugins that show personal content on an
         * ordinary-looking URL. Only asked when nothing else marked the page, so it can add protection but never
         * take it away.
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

    private static function is_core_staff_header( string $value ): bool {
        return is_user_logged_in() && self::quietly( 'wp_get_nocache_headers' )['Cache-Control'] === $value;
    }
}
