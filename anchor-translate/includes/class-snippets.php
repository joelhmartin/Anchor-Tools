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

    /** A statement that gives one of the modules' variables its value, as wp_localize_script() writes it. */
    const ASSIGNMENT = '/(?:^|[;{}>\n]|\*\/)\s*+(?:(?:var|let|const)\s++|window\s*+\.\s*+)?(?:UP|MM)_SNIPPETS\s*+=\s*+(?=\[)/';

    /** Properties of a popup or menu that hold HTML. The ones for CSS and JavaScript are not looked at. */
    const FIELDS = [ '"html"', '"shortcode_content"' ];

    /** @var array hash => HTML */
    private $noted = [];
    /** @var array hash => [ class => true ] of the elements it will be shown in. */
    private $wrappers = [];
    /** @var array hash => true for what the owner excluded: only its links are changed. */
    private $excluded = [];

    /** Only for a page served in another language: on English pages the filter does nothing. */
    public function hook(): void {
        add_filter( 'anchor_tools_snippet_html', [ $this, 'note' ], PHP_INT_MAX, 3 );
    }

    /**
     * @param string[] $wrappers Classes of the elements the module's script puts around it.
     * @return mixed What it was given.
     */
    public function note( $html, $module = '', $wrappers = [] ) {
        if ( is_string( $html ) && '' !== trim( $html ) ) {
            $id                    = md5( $html );
            $this->noted[ $id ]    = $html;
            $this->wrappers[ $id ] = ( $this->wrappers[ $id ] ?? [] ) + array_fill_keys( (array) $wrappers, true );
        }
        return $html;
    }

    /**
     * Mark what is shown inside an element of an excluded class. HTML used twice is marked when one of the two is
     * excluded: excluded text must never be sent.
     *
     * @param string[] $classes
     */
    public function exclude( array $classes ): void {
        foreach ( $this->wrappers as $id => $wrappers ) {
            if ( array_intersect_key( $wrappers, array_flip( $classes ) ) ) {
                $this->excluded[ $id ] = true;
            }
        }
    }

    public function is_excluded( string $id ): bool {
        return isset( $this->excluded[ $id ] );
    }

    /** @return string[] */
    public function all(): array {
        return $this->noted;
    }

    /**
     * Where the page's scripts carry what was noted. What an excluded script carries is marked as excluded.
     *
     * @param array $scripts [ start, end, whether it is excluded ] of each script element.
     * @return array [ start, end, hash ] of each JSON string, quotes included.
     */
    public function find( string $page, array $scripts ): array {
        $found = [];
        foreach ( $this->noted ? $scripts : [] as [ $start, $end, $excluded ] ) {
            $script = substr( $page, $start, $end - $start );
            if ( ! preg_match_all( self::ASSIGNMENT, $script, $m, PREG_OFFSET_CAPTURE ) ) {
                continue;
            }
            $done = 0;
            foreach ( $m[0] as [ $statement, $at ] ) {
                if ( $at < $done ) {
                    continue; // Inside the array before.
                }
                [ $strings, $done ] = self::read_array( $script, $at + strlen( $statement ) );
                foreach ( $strings as [ $from, $to ] ) {
                    // Decoded, because WordPress and optimisers differ in what they escape.
                    $html = json_decode( substr( $script, $from, $to - $from ) );
                    if ( is_string( $html ) && isset( $this->noted[ md5( $html ) ] ) ) {
                        $found[] = [ $start + $from, $start + $to, md5( $html ) ];
                        if ( $excluded ) {
                            $this->excluded[ md5( $html ) ] = true;
                        }
                    }
                }
            }
        }
        return $found;
    }

    /**
     * Read a JSON array of objects.
     *
     * @return array [ [ start, end ] of the value of each of the FIELDS, the byte after the array ]. No values when it
     *               does not end.
     */
    private static function read_array( string $script, int $at ): array {
        $values = [];
        $field  = false; // Whether the last string was the name of one of the FIELDS.
        for ( $length = strlen( $script ), $depth = 0; $at < $length; ) {
            $at += strcspn( $script, '"[]{},', $at );
            $c   = $script[ $at ] ?? '';
            if ( '"' === $c ) {
                $end = self::end_of_string( $script, $at );
                if ( $field ) {
                    $values[] = [ $at, $end ];
                }
                $field = 2 === $depth && ! $field && in_array( substr( $script, $at, min( 20, $end - $at ) ), self::FIELDS, true );
                $at    = $end;
                continue;
            }
            $field  = false;
            $depth += '[' === $c || '{' === $c ? 1 : ( ']' === $c || '}' === $c ? -1 : 0 );
            $at++;
            if ( 0 === $depth ) {
                return [ $values, $at ];
            }
        }
        return [ [], $length ];
    }

    /**
     * Without apostrophes, so that it cannot end a single-quoted string either, should the array turn out to be in one.
     *
     * @return string|null A JSON string that is safe inside a script, or null when it cannot be written.
     */
    public static function encode( string $html ): ?string {
        $json = wp_json_encode( $html, JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES );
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
