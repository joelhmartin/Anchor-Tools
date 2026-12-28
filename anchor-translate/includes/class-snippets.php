<?php
/**
 * Anchor Translate — the HTML that popups and mega menus hand to their JavaScript.
 *
 * It reaches the page as JSON inside a <script>, which is never translated as text. While the page renders, the
 * modules offer it to a filter, and nothing but its value is noted: whether this page may buy is only known at the
 * end. Then the finished page is searched for the same HTML, so that it is translated together with the page, under
 * the same limits. What is not found again, because something rewrote the script, stays English.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Snippets {

    /** Properties the scripts read HTML from. The ones for CSS and JavaScript are not looked at. */
    const FIELDS = [ 'html', 'shortcode_content' ];

    /** @var array hash => HTML */
    private $noted = [];

    /** Only for a page served in another language: on English pages the filter does nothing. */
    public function hook(): void {
        add_filter( 'anchor_tools_snippet_html', [ $this, 'note' ], PHP_INT_MAX );
    }

    /** @return mixed What it was given. */
    public function note( $html ) {
        if ( is_string( $html ) && '' !== trim( $html ) ) {
            $this->noted[ md5( $html ) ] = $html;
        }
        return $html;
    }

    /** @return string[] */
    public function all(): array {
        return $this->noted;
    }

    /**
     * Where the page's scripts carry what was noted.
     *
     * @param array $scripts [ start, end ] of each script element.
     * @return array [ start, end, hash ] of each JSON string, quotes included.
     */
    public function find( string $page, array $scripts ): array {
        $found = [];
        foreach ( $this->noted ? $scripts : [] as [ $start, $end ] ) {
            foreach ( self::FIELDS as $field ) {
                $key = '"' . $field . '":"';
                for ( $at = $start; false !== ( $at = strpos( $page, $key, $at ) ) && $at < $end; ) {
                    $at     += strlen( $key ) - 1;
                    $close   = self::end_of_string( $page, $at );
                    $literal = substr( $page, $at, $close - $at );
                    // Decoded, because WordPress and optimisers differ in what they escape.
                    $html = json_decode( $literal );
                    if ( is_string( $html ) && isset( $this->noted[ md5( $html ) ] ) ) {
                        $found[] = [ $at, $close, md5( $html ) ];
                    }
                    $at = $close;
                }
            }
        }
        return $found;
    }

    /** @return string|null A JSON string that is safe inside a script, or null when it cannot be written. */
    public static function encode( string $html ): ?string {
        $json = wp_json_encode( $html, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
        return is_string( $json ) && json_decode( $json ) === $html ? $json : null;
    }

    /** The byte after the closing quote of the JSON string that starts at $at. */
    private static function end_of_string( string $page, int $at ): int {
        $length = strlen( $page );
        for ( $i = $at + 1; $i < $length; ) {
            $i += strcspn( $page, '"\\', $i );
            if ( '"' === ( $page[ $i ] ?? '' ) ) {
                return $i + 1;
            }
            $i += 2;
        }
        return $length;
    }
}
