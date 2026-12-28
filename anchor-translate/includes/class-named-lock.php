<?php
/**
 * Anchor Translate — a MySQL named lock that never waits.
 *
 * It disappears with its connection, so a request that dies cannot leave it behind.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Named_Lock {

    private $name;
    private $held = false;

    public function __construct( string $name ) {
        $this->name = $name;
    }

    /** A name for this site only: names are shared by every database on the server, and 64 characters at most. */
    public static function name( string $kind, string ...$of ): string {
        global $wpdb;
        return 'anchor_translate_' . $kind . '_' . md5( implode( "\0", array_merge( [ DB_NAME, $wpdb->prefix ], $of ) ) );
    }

    /** @return bool False when another request holds it, or the database will not say. */
    public function claim(): bool {
        if ( ! $this->held ) {
            $this->held = '1' === (string) $this->ask( 'SELECT GET_LOCK(%s, 0)' );
        }
        return $this->held;
    }

    public function release(): void {
        if ( $this->held ) {
            $this->held = false;
            $this->ask( 'SELECT RELEASE_LOCK(%s)' );
        }
    }

    private function ask( string $sql ) {
        global $wpdb;
        $sql = $wpdb->prepare( $sql, $this->name ); // phpcs:ignore WordPress.DB.PreparedSQL
        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
    }
}
