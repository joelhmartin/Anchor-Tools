<?php
/**
 * Anchor Translate — language-prefix routing.
 *
 * /es/about/ is turned into /about/ before WordPress routes it, so the real page renders in one request.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Request {

    /**
     * Endpoints that are never served under a language prefix. Matched against the path after the prefix,
     * so a page slug such as /wp-tips/ still routes.
     */
    const RESERVED_PATH = '#^(?:index\.php/+)?(?:wp-(?:admin|json|content|includes)(?:/|$)|wp-[^/]*\.php(?:/|$)|xmlrpc\.php(?:/|$))#i';

    /**
     * Split a language prefix off a request URI. The URI is not decoded or re-encoded.
     *
     * @param string $uri       Raw REQUEST_URI.
     * @param string $home_path Path WordPress is installed under, e.g. '/' or '/site/'.
     * @param array  $codes     Language codes that may appear as a prefix.
     * @return array|null [ 'lang' => code, 'uri' => URI without the prefix ], or null when not prefixed.
     */
    public static function parse( string $uri, string $home_path, array $codes ): ?array {
        $length = strcspn( $uri, '?' );
        $path   = substr( $uri, 0, $length );
        $query  = substr( $uri, $length );

        $home_path = rtrim( $home_path, '/' ) . '/';
        if ( strpos( $path, $home_path ) !== 0 ) {
            return null;
        }

        $segments = explode( '/', (string) substr( $path, strlen( $home_path ) ), 2 );
        if ( ! in_array( $segments[0], $codes, true ) ) {
            return null;
        }

        // Extra leading slashes are dropped so the result can never be protocol-relative.
        $rest = ltrim( $segments[1] ?? '', '/' );
        if ( preg_match( self::RESERVED_PATH, $rest ) ) {
            return null;
        }

        return [ 'lang' => $segments[0], 'uri' => $home_path . $rest . $query ];
    }

    /**
     * Strip the prefix from the current request and remember its language. Must run before WP::parse_request().
     */
    public static function boot( Anchor_Translate_Language $l ): void {
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return;
        }

        $codes     = $l->get_non_default_codes();
        $home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        $request   = self::parse( (string) $_SERVER['REQUEST_URI'], $home_path, $codes );
        if ( $request === null ) {
            return;
        }

        $_SERVER['REQUEST_URI'] = $request['uri'];
        $l->set_current( $request['lang'] );

        // WordPress routes on PATH_INFO when it is set. It is normally relative to index.php,
        // but some server configs include the install path.
        if ( ! empty( $_SERVER['PATH_INFO'] ) ) {
            $path_info = (string) $_SERVER['PATH_INFO'];
            $stripped  = self::parse( $path_info, '/', $codes ) ?? self::parse( $path_info, $home_path, $codes );
            if ( $stripped !== null ) {
                $_SERVER['PATH_INFO'] = $stripped['uri'];
            }
        }
    }
}
