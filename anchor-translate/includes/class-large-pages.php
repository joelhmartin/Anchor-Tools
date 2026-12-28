<?php
/**
 * Anchor Translate — the last few pages that stayed in English because they are too large for the server's memory.
 *
 * Kept for the settings screen. A path only: never a query string or a title.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Large_Pages {

    /** [ 'day' => UTC day, 'written' => paths written that day, 'paths' => the latest few, newest first ] */
    const OPTION = 'anchor_translate_large_pages';
    const KEEP   = 5;
    /** However many large pages there are, no more writes than this from visitors in a day. */
    const WRITES_A_DAY = 20;

    /** Never call this for a visit that may be about one visitor. */
    public static function note( string $url ): void {
        $path    = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), 0, 200 );
        $state   = self::state();
        $day     = gmdate( 'Y-m-d' );
        $written = $state['day'] === $day ? $state['written'] : [];
        if ( '' === $path || count( $written ) >= self::WRITES_A_DAY || in_array( $path, $written, true ) ) {
            return;
        }
        $written[] = $path;
        $paths     = array_slice( array_values( array_unique( array_merge( [ $path ], $state['paths'] ) ) ), 0, self::KEEP );
        update_option( self::OPTION, [ 'day' => $day, 'written' => $written, 'paths' => $paths ], false );
    }

    /** @return string[] Newest first. */
    public static function paths(): array {
        return self::state()['paths'];
    }

    public static function clear(): void {
        delete_option( self::OPTION );
    }

    private static function state(): array {
        return array_merge( [ 'day' => '', 'written' => [], 'paths' => [] ], (array) get_option( self::OPTION, [] ) );
    }
}
