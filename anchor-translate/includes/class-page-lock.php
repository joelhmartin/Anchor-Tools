<?php
/**
 * Anchor Translate — one visitor at a time buys a given page, so ten first views do not pay ten times.
 *
 * A MySQL named lock: it does not wait, and it disappears with its connection if the request dies.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Page_Lock {

    private $name;
    private $held = false;

    /** @param string $url Page address without its language prefix; tracking args make no difference. */
    public function __construct( string $lang, string $url ) {
        $this->name = self::name( $lang, $url );
    }

    /** MySQL allows 64 characters, and the names are shared by every database on the server. */
    public static function name( string $lang, string $url ): string {
        global $wpdb;
        return 'anchor_translate_page_' . md5( implode( "\0", [ DB_NAME, $wpdb->prefix, $lang, Anchor_Translate_Language::strip_tracking_params( $url ) ] ) );
    }

    /** @return bool False when another request is buying this page now, or the database will not say. */
    public function claim(): bool {
        global $wpdb;
        if ( ! $this->held ) {
            $sql        = $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->name );
            $this->held = Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
                return '1' === (string) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
            } );
        }
        return $this->held;
    }

    public function release(): void {
        global $wpdb;
        if ( $this->held ) {
            $this->held = false;
            $sql        = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name );
            Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
                return $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
            } );
        }
    }
}
