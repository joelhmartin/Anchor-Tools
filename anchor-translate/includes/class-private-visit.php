<?php
/**
 * Anchor Translate — recognises the page a visitor sees after sending a form.
 *
 * "Thank you Maria, we booked your root canal" is often shown at a clean URL after a redirect, with the message
 * kept in a session, a transient or a plugin's own cookie. None of those can be recognised in general, but the
 * redirect can: it leaves a cookie that keeps every page of the next 15 minutes away from Google.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Private_Visit {

    /** Its presence is all that counts; the value says nothing about the visitor. */
    const COOKIE  = 'anchor_translate_private';
    const MINUTES = 15;

    private $marked = false;

    /** For every request while translation is active: forms are sent from English pages and to admin-post.php too. */
    public function hook(): void {
        add_filter( 'wp_redirect', [ $this, 'redirecting' ], PHP_INT_MAX );
        add_action( 'shutdown', [ $this, 'finishing' ], Anchor_Translate_Response::PRIORITY - 1 );
        add_filter( 'anchor_compliance_services', [ $this, 'disclose' ] );
    }

    public function redirecting( $location ) {
        if ( $location ) {
            $this->mark();
        }
        return $location;
    }

    /** Code that redirects with header() and exit. */
    public function finishing(): void {
        if ( preg_grep( '/^(?:location|refresh)\s*:/i', $this->headers() ) ) {
            $this->mark();
        }
    }

    private function mark(): void {
        if ( $this->marked || Anchor_Translate_Request::is_read() || wp_doing_ajax() || wp_doing_cron()
            || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
            // Staff saving a wp-admin screen. Public forms are sent to admin-post.php.
            || ( is_admin() && 'admin-post.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) ) {
            return;
        }
        $this->marked = true;
        $this->send( [
            'expires'  => time() + self::MINUTES * MINUTE_IN_SECONDS,
            'path'     => COOKIEPATH ?: '/',
            'domain'   => (string) COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ] );
    }

    protected function send( array $options ): void {
        if ( ! headers_sent() ) {
            setcookie( self::COOKIE, '1', $options );
        }
    }

    /** @return string[] */
    protected function headers(): array {
        return headers_list();
    }

    /** Anchor Compliance: list the cookie as necessary. */
    public function disclose( $services ) {
        $services                     = (array) $services;
        $services['anchor_translate'] = [
            'name'     => __( 'Anchor Translate (this website)', 'anchor-schema' ),
            'provider' => __( 'This website', 'anchor-schema' ),
            'category' => 'necessary',
            'patterns' => [],
            'cookies'  => [
                [
                    'name'     => self::COOKIE,
                    'purpose'  => __( 'Set after you send a form, so that the following pages are not sent to the translation service.', 'anchor-schema' ),
                    /* translators: %d: number of minutes */
                    'duration' => sprintf( _n( '%d minute', '%d minutes', self::MINUTES, 'anchor-schema' ), self::MINUTES ),
                ],
            ],
        ];
        return $services;
    }
}
