<?php
/**
 * Anchor Translate — "N phrases not translated yet" in the toolbar of a translated page.
 *
 * WordPress prints the toolbar before the number is known, so it prints a placeholder that is filled in, or
 * removed, once the page has been translated.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Missing_Notice {

    const NODE        = 'anchor-translate-missing';
    const PLACEHOLDER = '{{anchor-translate-missing}}';

    public static function hook(): void {
        add_action( 'admin_bar_menu', [ __CLASS__, 'add_node' ], 999 );
    }

    public static function add_node( WP_Admin_Bar $bar ): void {
        if ( current_user_can( 'edit_posts' ) ) {
            $bar->add_node( [ 'id' => self::NODE, 'title' => self::PLACEHOLDER ] );
        }
    }

    public static function fill( string $html, int $missing ): string {
        if ( false === strpos( $html, self::PLACEHOLDER ) ) {
            return $html;
        }
        if ( $missing > 0 ) {
            /* translators: %s: number of phrases */
            $text = sprintf( _n( '%s phrase not translated yet', '%s phrases not translated yet', $missing, 'anchor-schema' ), number_format_i18n( $missing ) );
            return str_replace( self::PLACEHOLDER, esc_html( $text ), $html );
        }
        $item = '#<li\b[^>]*\bid=(["\'])wp-admin-bar-' . self::NODE . '\1[^>]*>.*?</li>#s';
        return preg_replace( $item, '', $html, 1 ) ?? $html;
    }
}
