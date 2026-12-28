<?php
/**
 * Anchor Translate — the last few pages that stayed in English because they are too large for the server's memory.
 *
 * Kept for the settings screen. A path only: never a query string or a title.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Large_Pages {

    const OPTION = 'anchor_translate_large_pages';
    const KEEP   = 5;

    /** Never call this for a visit that may be about one visitor. */
    public static function note( string $url ): void {
        $path = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), 0, 200 );
        $list = self::all();
        $day  = gmdate( 'Y-m-d' );
        if ( '' === $path || ( $list[ $path ] ?? '' ) === $day ) {
            return;
        }
        // A full list of today's pages is left alone, so that many large pages cannot mean a write on every view.
        if ( ! isset( $list[ $path ] ) && count( $list ) >= self::KEEP && min( $list ) === $day ) {
            return;
        }
        unset( $list[ $path ] );
        $list = array_slice( [ $path => $day ] + $list, 0, self::KEEP, true );
        update_option( self::OPTION, $list, false );
    }

    /** @return string[] Newest first. */
    public static function paths(): array {
        return array_map( 'strval', array_keys( self::all() ) );
    }

    public static function clear(): void {
        delete_option( self::OPTION );
    }

    /** @return array path => day last seen */
    private static function all(): array {
        return (array) get_option( self::OPTION, [] );
    }
}
