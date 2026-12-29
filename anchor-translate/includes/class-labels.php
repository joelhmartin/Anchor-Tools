<?php
/**
 * Anchor Translate — where one run of inline markup is really several labels.
 *
 * A card or a menu entry is often a row of <span>s that CSS puts under each other: "Healthcare", "Anchor Your
 * Practice", "Reviews and reporting". Sent as one sentence, Google moves words from one into another, or in
 * between them, where the design has no place for text. A sentence with a few bold words must stay whole.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Labels {

    /** Text of its own that is not read here: a sentence may run on through it. */
    const WORDLIKE = [ 'code', 'kbd', 'samp' ];

    /**
     * @param string $html One run: text and inline elements.
     * @return array[]|null [ start, end ] of each label within it, or null when it is a single piece.
     */
    public static function split( string $html ): ?array {
        if ( substr_count( $html, '</' ) < 2 ) {
            return null;
        }
        $root = self::tree( $html );
        if ( ! $root ) {
            return null;
        }
        $labels = self::labels( $root );
        return count( $labels ) > 1 ? $labels : null;
    }

    /**
     * @return array|null Element: name, start, end, text (all in it), loose (it has words outside its child
     *                    elements), children (those with text). Null when the tags do not pair up.
     */
    private static function tree( string $html ): ?array {
        if ( false === preg_match_all( Anchor_Translate_Segment::TOKEN, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
            return null;
        }
        $stack = [ self::element( '', 0 ) ];
        $at    = 0;
        foreach ( $matches[0] as [ $token, $offset ] ) {
            self::add_text( $stack, substr( $html, $at, $offset - $at ) );
            $at = $offset + strlen( $token );
            if ( ! preg_match( '/^<(\/?)([a-zA-Z][^\s\/>]*+)/', $token, $m ) ) {
                continue; // A comment.
            }
            $name = strtolower( $m[2] );
            if ( '' === $m[1] ) {
                $empty = in_array( $name, Anchor_Translate_Segment::VOID_TAGS, true )
                    || ( '/>' === substr( $token, -2 ) && in_array( 'svg', array_merge( [ $name ], array_column( $stack, 'name' ) ), true ) );
                if ( ! $empty ) {
                    $stack[] = self::element( $name, $offset );
                }
                continue;
            }
            $element = array_pop( $stack );
            if ( ! $stack || $element['name'] !== $name ) {
                return null;
            }
            $element['end'] = $at;
            self::add_child( $stack[ count( $stack ) - 1 ], $element );
        }
        self::add_text( $stack, substr( $html, $at ) );
        $stack[0]['end'] = strlen( $html );
        return 1 === count( $stack ) ? $stack[0] : null;
    }

    private static function element( string $name, int $start ): array {
        return [ 'name' => $name, 'start' => $start, 'end' => $start, 'text' => '', 'loose' => false, 'children' => [] ];
    }

    private static function add_text( array &$stack, string $raw ): void {
        $text                = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $last                = count( $stack ) - 1;
        $stack[ $last ]['text'] .= $text;
        // A "|" between links belongs to neither.
        $stack[ $last ]['loose'] = $stack[ $last ]['loose'] || 1 === preg_match( '/[\p{L}\p{N}]/u', $text );
    }

    private static function add_child( array &$parent, array $element ): void {
        if ( in_array( $element['name'], self::WORDLIKE, true ) ) {
            $parent['loose'] = true;
            return;
        }
        if ( 'svg' === $element['name'] || 'math' === $element['name'] || 1 !== preg_match( '/\p{L}/u', $element['text'] ) ) {
            // A number may belong to the words beside it.
            $parent['loose'] = $parent['loose'] || ( 'svg' !== $element['name'] && 1 === preg_match( '/\p{N}/u', $element['text'] ) );
            return;
        }
        $parent['text']      .= ' ' . $element['text'];
        $parent['children'][] = $element;
    }

    /** @return array[] [ start, end ] */
    private static function labels( array $element ): array {
        $children = $element['children'];
        if ( $element['loose'] || ! $children || ( count( $children ) > 1 && ! self::are_labels( $children ) ) ) {
            return [ [ $element['start'], $element['end'] ] ];
        }
        return array_merge( ...array_map( [ self::class, 'labels' ], $children ) );
    }

    /**
     * Whether each of these stands by itself: links side by side, or texts that all start like a new one. Single
     * words do not count, as some themes wrap every word of a heading.
     */
    private static function are_labels( array $elements ): bool {
        $links = true;
        $long  = false;
        foreach ( $elements as $element ) {
            $text = trim( $element['text'] );
            if ( Anchor_Translate_Segment::is_address( $text ) ) {
                $long = true;
                continue;
            }
            if ( 1 !== preg_match( '/^[^\p{L}]*\p{Lu}/u', $text ) ) {
                return false;
            }
            $links = $links && 'a' === $element['name'];
            $long  = $long || 1 === preg_match( '/\p{L}\s+\S*\p{L}/u', $text );
        }
        return $links || $long;
    }
}
