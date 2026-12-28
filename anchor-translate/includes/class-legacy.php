<?php
/**
 * Anchor Translate — removes what the first version (3.54 and older) left behind: rendered pages and phrases kept as
 * transients, and the /es/ rewrite rule.
 *
 * There can be tens of thousands of rows and this runs in visitors' requests, so each request does a little, one
 * request at a time, until nothing is left.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Legacy {

    const DONE_OPTION = 'anchor_translate_legacy_removed';

    /** The old version writes this on its first request, so finding it means that version has been back. */
    const MARKER = 'anchor_translate_rewrite_version';

    /** Seconds one request may spend, and rows deleted at a time. */
    const SECONDS = 0.15;
    const ROWS    = 50;

    /** Clean up, now or again after the old version was used for a while. */
    public static function hook(): void {
        if ( '1' !== get_option( self::DONE_OPTION ) || false !== get_option( self::MARKER ) ) {
            add_action( 'wp_loaded', [ __CLASS__, 'remove' ], 10, 0 ); // All rewrite rules are registered by then.
        }
    }

    /** Do some of it. What is left is for the next request. */
    public static function remove( float $seconds = self::SECONDS ): void {
        $lock = new Anchor_Translate_Named_Lock( Anchor_Translate_Named_Lock::name( 'legacy' ) );
        if ( ! $lock->claim() ) {
            return;
        }
        try {
            $started = microtime( true );
            $total   = 0;
            do {
                $deleted = self::remove_some();
                $total  += (int) $deleted;
                $took    = microtime( true ) - $started;
            } while ( $deleted >= self::ROWS && $took < $seconds );

            // False: such as a deadlock, so the next request tries again. Rebuilding the rewrite rules can take a while
            // on a large site: only with most of the time left, or in a request that had nothing to delete.
            if ( false !== $deleted && $deleted < self::ROWS && ( ! $total || $took < $seconds / 3 ) ) {
                self::finish();
            }
        } finally {
            $lock->release();
        }
    }

    private static function finish(): void {
        flush_rewrite_rules( false );
        delete_option( 'anchor_translate_global_version' );
        // Its tally. While the tables are not ready it is still to be carried over: see Anchor_Translate_Schema.
        if ( get_option( Anchor_Translate_Schema::VERSION_OPTION ) === Anchor_Translate_Schema::VERSION ) {
            delete_option( Anchor_Translate_Schema::LEGACY_BUDGET_OPTION );
        }
        delete_option( self::MARKER );
        update_option( self::DONE_OPTION, '1', false );
    }

    /** @return int|false Rows deleted: fewer than ROWS when none are left. */
    private static function remove_some() {
        global $wpdb;
        $like = [];
        foreach ( false !== get_option( 'anchor_translate_global_version' ) ? [ 'anchor_translate_', 'at_' ] : [ 'anchor_translate_' ] as $prefix ) {
            foreach ( [ '_transient_', '_transient_timeout_' ] as $kind ) {
                $like[] = $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( $kind . $prefix ) . '%' );
            }
        }
        $sql = "DELETE FROM {$wpdb->options} WHERE (" . implode( ' OR ', $like ) . ')'
            // The settings screen's own messages, which are current.
            . $wpdb->prepare( ' AND option_name NOT LIKE %s', '%' . $wpdb->esc_like( Anchor_Translate_Admin_Actions::NOTICE ) . '%' )
            . ' LIMIT ' . self::ROWS;
        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
    }
}
