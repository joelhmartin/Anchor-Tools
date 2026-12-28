<?php
/**
 * Anchor Translate — removes what the first version (3.54 and older) left behind: rendered pages and phrases kept as
 * transients, and the /es/ rewrite rule.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Legacy {

    const DONE_OPTION = 'anchor_translate_legacy_removed';

    /** Clean up once. */
    public static function hook(): void {
        if ( '1' !== get_option( self::DONE_OPTION ) ) {
            add_action( 'wp_loaded', [ __CLASS__, 'remove' ] ); // All rewrite rules are registered by then.
        }
    }

    public static function remove(): void {
        self::remove_transients( 'anchor_translate_' );
        if ( false !== get_option( 'anchor_translate_global_version' ) ) {
            self::remove_transients( 'at_' );
            delete_option( 'anchor_translate_global_version' );
        }
        delete_option( 'anchor_translate_rewrite_version' );
        flush_rewrite_rules( false );
        update_option( self::DONE_OPTION, '1', false );
    }

    private static function remove_transients( string $prefix ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like( '_transient_' . $prefix ) . '%',
            $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
        ) );
    }
}
