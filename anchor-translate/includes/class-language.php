<?php
/**
 * Anchor Translate — language registry and URL localization helpers.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-request.php';
require_once __DIR__ . '/class-network.php';

class Anchor_Translate_Language {

    /**
     * Query parameters that carry attribution only and never change what the
     * page renders. They are left out of the canonical, the hreflang set
     * and rewritten internal links, so one ad campaign cannot put hundreds of
     * duplicate /es/?utm_* URLs into the index.
     *
     * Any other parameter (s, p, filters…) may change what the page says, so a
     * request that carries one never sends text to Google (Response::cache_only()).
     */
    const TRACKING_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'utm_id', 'utm_source_platform', 'utm_creative_format', 'utm_marketing_tactic',
        'gclid', 'gclsrc', 'gbraid', 'wbraid', 'dclid', 'gad_source',
        'fbclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'igshid', 'epik',
        'mc_cid', 'mc_eid', 'yclid', '_ga', '_gl', 'vero_id', 'oly_enc_id', 'oly_anon_id',
        'hsa_acc', 'hsa_cam', 'hsa_grp', 'hsa_ad', 'hsa_src', 'hsa_tgt',
        'hsa_kw', 'hsa_mt', 'hsa_net', 'hsa_ver',
    ];

    private $options;
    private $languages;
    private $current;
    private $network;

    /** A URL, or the query on its own ("?a=b"), without attribution args. Every other byte stays as it is. */
    public static function strip_tracking_params( string $url ): string {
        if ( ! preg_match( '/^([^?#]*)\?([^#]*)(#.*)?$/s', $url, $m ) ) {
            return $url;
        }
        $pairs = explode( '&', $m[2] );
        $kept  = array_filter( $pairs, static function ( $pair ) {
            return ! in_array( urldecode( explode( '=', $pair, 2 )[0] ), self::TRACKING_PARAMS, true );
        } );
        if ( count( $kept ) === count( $pairs ) ) {
            return $url;
        }
        $query = implode( '&', $kept );
        return $m[1] . ( '' === $query ? '' : '?' . $query ) . ( $m[3] ?? '' );
    }

    public function __construct( array $options ) {
        $this->options = $options;
        $this->network = new Anchor_Translate_Network();
    }

    /** Record the language Anchor_Translate_Request took from the URL. Unknown codes are ignored. */
    public function set_current( string $code ): void {
        if ( $this->is_enabled( $code ) ) {
            $this->current = $code;
        }
    }

    public function get_current() {
        return $this->current ?? $this->get_default();
    }

    public function get_default() {
        return $this->options['default_language'] ?: 'en';
    }

    public function get_enabled() {
        if ( $this->languages !== null ) return $this->languages;

        $this->languages = [];
        $raw   = $this->options['languages'] ?? "en:English\nes:Español";
        $lines = preg_split( '/\r?\n/', trim( $raw ) );

        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( $line === '' ) continue;

            $parts = explode( ':', $line, 2 );
            $code  = sanitize_text_field( trim( $parts[0] ) );
            $label = isset( $parts[1] ) ? trim( $parts[1] ) : strtoupper( $code );

            if ( $code !== '' ) {
                $this->languages[ $code ] = $label;
            }
        }

        if ( empty( $this->languages ) ) {
            $this->languages = [ 'en' => 'English' ];
        }

        return $this->languages;
    }

    public function is_enabled( $code ) {
        return array_key_exists( (string) $code, $this->get_enabled() );
    }

    public function is_default( $code = null ) {
        $code = $code ?: $this->get_current();
        return $code === $this->get_default();
    }

    public function get_request_path() {
        $request = '';
        if ( isset( $GLOBALS['wp']->request ) ) {
            $request = (string) $GLOBALS['wp']->request;
        }

        return trim( $request, '/' );
    }

    public function get_source_url_for_current_request() {
        $path = $this->get_request_path();
        if ( $this->is_front_page_path( $path ) ) {
            $url = home_url( '/' );
        } else {
            $url = home_url( $path ? '/' . $path . '/' : '/' );
        }
        // Not QUERY_STRING: some servers add the path to it.
        $qs = (string) wp_parse_url( Anchor_Translate_Request::url(), PHP_URL_QUERY );

        return '' === $qs ? $url : $url . self::strip_tracking_params( '?' . $qs );
    }

    public function get_current_url( $lang = null ) {
        return $this->localize_url( $this->get_source_url_for_current_request(), $lang ?: $this->get_current() );
    }

    /**
     * The same page under another language.
     *
     * With $base (the URL of the page the link is on) this is for links: relative URLs are resolved against it
     * and the result is root-relative, unless $base is on another host. Without it the result is absolute.
     *
     * Anything that is not a page of this site comes back exactly as given: other schemes and hosts, paths
     * outside WordPress, WordPress's own endpoints, files, template placeholders. (On a network, another site's
     * page gets that site's own prefix.) Query and fragment bytes are
     * kept, apart from tracking args. $exact is for redirects and cache purges: the trailing slash and the
     * tracking args stay as given too (a redirect that only changes the slash would otherwise loop).
     */
    public function localize_url( $url, $lang, $base = '', $exact = false ) {
        $lang = sanitize_text_field( (string) $lang );
        $link = trim( (string) $url, " \t\n\r\f" );
        if ( ! $this->is_enabled( $lang ) || '' === $link || false !== strpos( '#[$<', $link[0] )
            || preg_match( '#^%(?:(?![0-9a-f]{2})|[a-z_]{3,}%)#i', $link )
            || false !== strpbrk( $link, "\\{}\t\n\r" )
            || ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $link ) && ! preg_match( '#^https?://#i', $link ) ) ) {
            return $url;
        }

        $home   = wp_parse_url( home_url( '/' ) );
        $target = self::split_url( $link );
        $from   = self::split_url( (string) $base );
        // A <base> elsewhere: anything without a host of its own leads there, and ours must keep naming theirs.
        $elsewhere = null !== $from['authority'] && ! self::is_this_site( $from['authority'], $home );
        if ( $elsewhere && null === $target['authority'] ) {
            return $url;
        }
        $path = self::resolve_path( $target, $from, $home );
        if ( null === $path ) {
            return $url;
        }
        // A query on the current page keeps that page's path exactly.
        $as_is = $exact || ( null === $target['authority'] && '' === $target['path'] );
        $other = $this->network->other_site( $path );
        if ( null === $other ) {
            $path = $this->prefix_path( $path, $lang, rtrim( $home['path'] ?? '', '/' ) . '/', $as_is );
        } else {
            [ $other_home, $other_language ] = $other;
            // Without a translation there, the link stays as it is.
            $path = $other_language && $other_language->is_enabled( $lang ) ? $other_language->prefix_path( $path, $lang, $other_home, true ) : null;
        }
        if ( null === $path ) {
            return $url;
        }

        $origin = '' === (string) $base || $elsewhere
            ? $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
            : '';
        return $origin . $path . ( $exact ? $target['query'] : self::strip_tracking_params( $target['query'] ) ) . $target['fragment'];
    }

    /** @return array{scheme:string, authority:?string, path:string, query:string, fragment:string} */
    private static function split_url( string $url ): array {
        preg_match( '~^(?:(https?):)?(?://([^/?#]*))?([^?#]*)(\?[^#]*)?(#.*)?$~is', $url, $m, PREG_UNMATCHED_AS_NULL );
        return [
            'scheme'    => strtolower( $m[1] ?? '' ),
            'authority' => $m[2] ?? null, // Null when there is no "//".
            'path'      => $m[3] ?? '',
            'query'     => $m[4] ?? '',
            'fragment'  => $m[5] ?? '',
        ];
    }

    /** Host and port must both match. The default ports of http and https count as one. */
    private static function is_this_site( string $authority, array $home ): bool {
        if ( ! preg_match( '#^(\[[^\]]*\]|[^:@\[\]]*)(?::(\d*))?$#', $authority, $m ) ) {
            return false; // Includes anything with a user name.
        }
        $port = static function ( $number ) {
            return in_array( (int) $number, [ 0, 80, 443 ], true ) ? 0 : (int) $number;
        };
        return 0 === strcasecmp( $m[1], (string) ( $home['host'] ?? '' ) ) && $port( $m[2] ?? 0 ) === $port( $home['port'] ?? 0 );
    }

    /** @return string|null Absolute path on this site, or null when the link leads elsewhere. */
    private static function resolve_path( array $target, array $base, array $home ): ?string {
        $path = $target['path'];
        if ( null !== $target['authority'] ) {
            if ( ! self::is_this_site( $target['authority'], $home ) ) {
                return null;
            }
            $path = '' === $path ? '/' : $path;
        } elseif ( '/' !== substr( $path, 0, 1 ) ) {
            $from = '' !== $base['path'] ? $base['path'] : ( $home['path'] ?? '/' );
            if ( '' === $path ) {
                return $from;
            }
            $path = substr( $from, 0, (int) strrpos( $from, '/' ) ) . '/' . $path;
        }
        return false === strpos( $path, '/.' ) ? $path : self::remove_dot_segments( $path );
    }

    private static function remove_dot_segments( string $path ): string {
        $out   = [];
        $parts = explode( '/', substr( $path, 1 ) );
        $last  = count( $parts ) - 1;
        foreach ( $parts as $i => $part ) {
            if ( '.' !== $part && '..' !== $part ) {
                $out[] = $part;
                continue;
            }
            if ( '..' === $part ) {
                array_pop( $out );
            }
            if ( $i === $last ) {
                $out[] = '';
            }
        }
        return '/' . implode( '/', $out );
    }

    /** Swap or add the language prefix. Null for a path that is not a page of this WordPress. */
    private function prefix_path( string $path, string $lang, string $home_path, bool $as_is ): ?string {
        if ( $path . '/' === $home_path ) {
            $path = $home_path;
        }
        if ( 0 !== strpos( $path, $home_path ) ) {
            return null;
        }

        $rest  = ltrim( (string) substr( $path, strlen( $home_path ) ), '/' );
        $parts = explode( '/', $rest, 2 );
        if ( in_array( $parts[0], $this->get_non_default_codes(), true ) ) {
            $rest = ltrim( $parts[1] ?? '', '/' );
        }
        if ( preg_match( Anchor_Translate_Request::RESERVED_PATH, $rest ) ) {
            return null;
        }

        $structure = (string) get_option( 'permalink_structure' );
        $file      = preg_match( '#\.([a-z0-9]*[a-z][a-z0-9]*)$#i', $rest, $extension );
        if ( $file && ! ( preg_match( '#^html?$#i', $extension[1] ) && preg_match( '#\.html?$#i', $structure ) ) ) {
            return null;
        }
        if ( ! $file && ! $as_is && '' !== $rest && '' !== $structure ) {
            $rest = rtrim( $rest, '/' ) . ( '/' === substr( $structure, -1 ) ? '/' : '' );
        }

        return $home_path . ( $this->is_default( $lang ) ? '' : $lang . '/' ) . $rest;
    }

    public function get_non_default_codes() {
        return array_values( array_filter( array_keys( $this->get_enabled() ), function( $code ) {
            return ! $this->is_default( $code );
        } ) );
    }

    private function is_front_page_path( $path ) {
        $normalized = trim( (string) $path, '/' );
        if ( $normalized === '' ) {
            return true;
        }

        $front_path = $this->get_front_page_path();
        return $front_path !== '' && $normalized === $front_path;
    }

    private function get_front_page_path() {
        $page_on_front = (int) get_option( 'page_on_front' );
        if ( ! $page_on_front ) {
            return '';
        }

        $permalink = get_permalink( $page_on_front );
        if ( ! $permalink ) {
            return '';
        }

        return $this->normalize_internal_path( $permalink );
    }

    private function normalize_internal_path( $url ) {
        $parts = wp_parse_url( $url );
        $path  = isset( $parts['path'] ) ? ltrim( (string) $parts['path'], '/' ) : '';
        $home_parts = wp_parse_url( home_url( '/' ) );
        $home_path  = isset( $home_parts['path'] ) ? ltrim( (string) $home_parts['path'], '/' ) : '';

        if ( $home_path && strpos( $path, $home_path ) === 0 ) {
            $path = ltrim( substr( $path, strlen( $home_path ) ), '/' );
        }

        return trim( $path, '/' );
    }
}
