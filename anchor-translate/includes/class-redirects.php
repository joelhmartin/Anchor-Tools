<?php
/**
 * Anchor Translate — redirects during a request for a translated page.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Redirects {

    /** @var bool A redirect of ours is being sent: it leads to the English site on purpose. */
    private static $own = false;

    private $language;

    public function __construct( Anchor_Translate_Language $language ) {
        $this->language = $language;
    }

    public function hook(): void {
        add_filter( 'wp_redirect', [ $this, 'localize' ], 1000 );
        // Before WordPress, WooCommerce or anyone else redirects or prints something.
        add_action( 'template_redirect', [ $this, 'leave_english_only_pages' ], -1000 );
    }

    /**
     * Keep the visitor in their language when WordPress or a plugin redirects within the site: canonical
     * addresses, old slugs, forms. Everything else, wp-login.php included, is left as it is.
     */
    public function localize( $location ) {
        if ( self::$own || ! is_string( $location ) || '' === $location ) {
            return $location;
        }
        $home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        if ( null !== Anchor_Translate_Request::parse( (string) wp_parse_url( $location, PHP_URL_PATH ), $home, $this->language->get_non_default_codes() ) ) {
            return $location; // Someone chose a language already.
        }
        $relative = ! preg_match( '#^(?:[a-z][a-z0-9+.\-]*:|/)#i', $location );
        return $this->language->localize_url( $location, $this->language->get_current(), $relative ? Anchor_Translate_Request::url() : '', true );
    }

    public function leave_english_only_pages(): void {
        if ( self::is_english_only() ) {
            self::send( Anchor_Translate_Request::url() );
            exit;
        }
    }

    /** Whether this request is to be sent to the English page: see is_visitor_page(). */
    public static function is_english_only(): bool {
        if ( ! Anchor_Translate_Request::is_read() ) {
            return false; // A redirect would lose what was submitted.
        }
        return self::is_visitor_page();
    }

    /** Cart, checkout, account and password-protected pages are about the visitor: never translated or indexed. */
    public static function is_visitor_page(): bool {
        foreach ( [ 'is_cart', 'is_checkout', 'is_account_page' ] as $is ) {
            if ( function_exists( $is ) && $is() ) {
                return true;
            }
        }
        $post = is_singular() ? get_queried_object() : null;
        return $post instanceof WP_Post && '' !== (string) $post->post_password;
    }

    /** An uncached redirect that keeps its target as given. The caller ends the request. */
    public static function send( string $url ): void {
        self::$own = true;
        try {
            Anchor_Translate_Response::prevent_caching();
            wp_redirect( $url, 302, 'Anchor Translate' ); // phpcs:ignore WordPress.Security.SafeRedirect -- always this site.
        } finally {
            self::$own = false;
        }
    }
}
