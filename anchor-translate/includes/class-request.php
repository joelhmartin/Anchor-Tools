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
     * Files. A relative link or image on /es/about/ points at /es/about/photo.jpg, which does not exist.
     * Pages (.html, .htm, .php) are not files here.
     */
    const STATIC_FILE = '#\.(?:pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf|txt|csv|xml|xsl|json|map|ics|vcf|epub|zip|gz|tgz|rar|7z|dmg|exe|apk'
        . '|jpe?g|jfif|png|gif|webp|avif|heic|svg|ico|bmp|tiff?|psd|eps|mp3|m4a|wav|ogg|oga|mp4|m4v|mov|webm|ogv|avi|vtt'
        . '|css|js|mjs|wasm|webmanifest|woff2?|ttf|otf|eot)$#i';

    /** @var array $_SERVER entries as they arrived, while they are changed. */
    private static $original = [];

    /**
     * Split a language prefix off a request URI. The URI is not decoded or re-encoded.
     *
     * @param string $uri       Raw REQUEST_URI.
     * @param string $home_path Path WordPress is installed under, e.g. '/' or '/site/'.
     * @param array  $codes     Language codes that may appear as a prefix.
     * @return array|null [ 'lang' => code, 'uri' => URI without the prefix ], or null when not prefixed.
     */
    public static function parse( string $uri, string $home_path, array $codes ): ?array {
        $parts = self::split( $uri, $home_path, $codes );
        if ( null === $parts || preg_match( self::RESERVED_PATH, $parts['rest'] ) ) {
            return null;
        }
        return [ 'lang' => $parts['lang'], 'uri' => $parts['home'] . $parts['rest'] . $parts['query'] ];
    }

    /**
     * The URI without its prefix, when it is something never served in a language: a WordPress endpoint or a
     * file. Null for everything else.
     */
    public static function misplaced( string $uri, string $home_path, array $codes ): ?string {
        $parts = self::split( $uri, $home_path, $codes );
        if ( null === $parts || ! ( preg_match( self::RESERVED_PATH, $parts['rest'] ) || preg_match( self::STATIC_FILE, $parts['rest'] ) ) ) {
            return null;
        }
        return $parts['home'] . $parts['rest'] . $parts['query'];
    }

    /** @return array{lang:string, home:string, rest:string, query:string}|null */
    private static function split( string $uri, string $home_path, array $codes ): ?array {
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
        return [ 'lang' => $segments[0], 'home' => $home_path, 'rest' => ltrim( $segments[1] ?? '', '/' ), 'query' => $query ];
    }

    /**
     * Strip the prefix from the current request and remember its language. Must run before WP::parse_request().
     *
     * @return bool Whether this is a request for a translated page.
     */
    public static function boot( Anchor_Translate_Language $l ): bool {
        self::$original = [];
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return false;
        }

        $codes     = $l->get_non_default_codes();
        $home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        $request   = self::parse( (string) $_SERVER['REQUEST_URI'], $home_path, $codes );
        if ( $request === null ) {
            return false;
        }

        self::$original         = array_intersect_key( $_SERVER, [ 'REQUEST_URI' => 1, 'PATH_INFO' => 1 ] );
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
        return true;
    }

    /**
     * Put the URI back as it arrived. Page caches wrapped around WordPress file what they receive under
     * REQUEST_URI, so without this they would store a translated page as the English one.
     */
    public static function restore(): void {
        $_SERVER        = array_merge( $_SERVER, self::$original );
        self::$original = [];
    }

    /** Absolute URL of the page being rendered, without its language prefix and with its query as sent. */
    public static function url(): string {
        $home = wp_parse_url( home_url( '/' ) );
        $uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
        if ( '/' !== substr( $uri, 0, 1 ) || '/' === substr( $uri, 1, 1 ) ) {
            return home_url( '/' );
        }
        return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
    }

    /** GET or HEAD: may be redirected without losing anything the visitor sent. */
    public static function is_read(): bool {
        return in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), [ 'GET', 'HEAD' ], true );
    }
}
