<?php
/**
 * Anchor Translate — keeps a very large page from using up PHP's memory.
 *
 * Running out of memory cannot be caught, and on shutdown PHP then throws the page away. So a page that will not
 * fit is not started, and one that needs more than expected is stopped with an exception before the limit.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** The page will not fit: told apart from other faults so staff can be shown which pages these are. */
class Anchor_Translate_Too_Large extends RuntimeException {}

class Anchor_Translate_Memory {

    /**
     * Bytes needed per tag boundary, per text attribute and per byte of page. Measured on pages of prose, links and
     * very short paragraphs with every phrase bought, plus about a third.
     */
    const PER_TAG       = 1100;
    const PER_ATTRIBUTE = 2200;
    const PER_BYTE      = 12;

    /** Left free for sending the page. */
    const RESERVE = 2097152;

    /** @var int|null Stop above this many bytes; null when there is no limit or nothing is running. */
    private static $ceiling = null;

    /**
     * Whether a page of this markup can be translated with the memory that is left.
     *
     * @param string[] $more Pieces of HTML to translate along with it.
     */
    public static function fits( string $html, array $more = [] ): bool {
        $limit = self::limit();
        return null === $limit || self::needs( $html ) + array_sum( array_map( [ __CLASS__, 'needs' ], $more ) ) + self::reserve( $html ) < $limit - memory_get_usage();
    }

    public static function needs( string $html ): int {
        $attributes = 0;
        foreach ( [ ' title=', ' alt=', ' placeholder=', ' aria-label=', ' label=' ] as $attribute ) {
            $attributes += substr_count( $html, $attribute );
        }
        return self::PER_TAG * substr_count( $html, '<' ) + self::PER_ATTRIBUTE * $attributes + self::PER_BYTE * strlen( $html );
    }

    /**
     * Do work that calls check() as it goes. PHP's own limit is lifted a little meanwhile, so that one step
     * between two checks cannot run into it.
     *
     * @return mixed Whatever $work returns.
     */
    public static function guard( string $html, callable $work ) {
        $limit = self::limit();
        if ( null === $limit ) {
            return $work();
        }
        $ini      = ini_get( 'memory_limit' );
        $previous = self::$ceiling;
        $lifted   = wp_is_ini_value_changeable( 'memory_limit' )
            && false !== @ini_set( 'memory_limit', (string) ( $limit + max( 33554432, 8 * strlen( $html ) ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.IniSet
        self::$ceiling = $limit - self::reserve( $html );
        try {
            return $work();
        } finally {
            self::$ceiling = $previous;
            if ( $lifted ) {
                gc_mem_caches(); // PHP refuses a limit below what it still holds.
                @ini_set( 'memory_limit', $ini ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.IniSet
            }
        }
    }

    /**
     * Cheap enough for every tag.
     *
     * @param int $ahead Bytes that will be needed at once after this.
     * @throws Anchor_Translate_Too_Large Above the ceiling.
     */
    public static function check( int $ahead = 0 ): void {
        if ( null !== self::$ceiling && memory_get_usage() + $ahead > self::$ceiling ) {
            self::$ceiling = null; // Cleaning up may use some more.
            throw new Anchor_Translate_Too_Large( 'Not enough memory to translate this page.' );
        }
    }

    private static function reserve( string $html ): int {
        return self::RESERVE + 2 * strlen( $html );
    }

    private static function limit(): ?int {
        $limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
        return $limit > 0 ? (int) $limit : null;
    }
}
