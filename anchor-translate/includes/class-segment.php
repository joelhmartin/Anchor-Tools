<?php
/**
 * Anchor Translate — one sentence-sized piece of a page, as it goes to Google and comes back.
 *
 * The wire string carries only text and bare numbered placeholders (<a id="1">, <b id="2">, <br id="3">,
 * <span translate="no" id="4">). decode() prints the original tags of THIS page plus escaped text and nothing
 * else, so neither Google nor a stored row can put markup on a page.
 *
 * Markup that is billed for nothing stays off the wire and is put back by decode: surrounding whitespace,
 * edge elements without text, and wrappers around the whole content.
 *
 * A segment whose tags do not pair up has no wire: its text runs are bought one by one and assemble() puts
 * them between the untouched tags. A segment without a single letter is not translatable() and is left alone.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Segment {

    /** Comments, declarations and tags. A quoted attribute value may contain ">". */
    const TOKEN = '/<!--.*?(?:-->|$)|<![^>]*+>|<\?[^>]*+>|<\/?[a-zA-Z][^\s\/>]*+(?:=\s*+"[^"]*+"|=\s*+\'[^\']*+\'|[^>])*+>/s';

    /** The only tags read out of a translation. Anything else in it is text. */
    const RESPONSE_TAG = '/<\/?(?:a|b|br|span)(?=[\s\/>])(?:=\s*+"[^"]*+"|=\s*+\'[^\']*+\'|[^<>])*+>/i';

    const VOID_TAGS = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ];

    /** Elements whose content is never sent. */
    const OPAQUE_TAGS = [ 'audio', 'canvas', 'code', 'iframe', 'kbd', 'math', 'noscript', 'object', 'pre', 'samp', 'script', 'select', 'style', 'svg', 'template', 'textarea', 'video' ];

    /** @var string What to buy. Empty when unbalanced or when there is nothing to translate. */
    public $wire = '';

    private $plain;
    private $balanced = true;
    private $prefix   = '';
    private $suffix   = '';
    /** @var array Tokens between prefix and suffix: text, keep (preserved phrase), atom, open, close. */
    private $items    = [];

    /** Inline HTML as it appears in the page. decode() returns HTML. */
    public static function encode( string $html, array $preserve ): self {
        $segment = new self( false );
        if ( mb_check_encoding( $html, 'UTF-8' ) ) {
            $segment->parse( $html );
            $segment->build( $preserve );
        }
        return $segment;
    }

    /**
     * An attribute value or a title, already entity-decoded. decode() returns unescaped text, for the caller
     * to set through an API that escapes it.
     */
    public static function plain( string $text, array $preserve ): self {
        $segment = new self( true );
        if ( mb_check_encoding( $text, 'UTF-8' ) ) {
            $segment->items = [ [ 't' => 'text', 'text' => $text, 'raw' => $text ] ];
            $segment->build( $preserve );
        }
        return $segment;
    }

    private function __construct( bool $plain ) {
        $this->plain = $plain;
    }

    public function translatable(): bool {
        foreach ( $this->items as $item ) {
            if ( 'text' === $item['t'] && self::has_letters( $item['text'] ) ) {
                return true;
            }
        }
        return false;
    }

    /** One run of text and nothing else: its translation cannot be structurally wrong. */
    public function is_leaf(): bool {
        return $this->balanced && 1 === count( $this->items ) && 'text' === $this->items[0]['t'];
    }

    /** @return self[] The text runs that can be bought on their own, unique by wire. */
    public function runs(): array {
        $runs = [];
        foreach ( $this->items as $item ) {
            if ( 'text' === $item['t'] && self::has_letters( $item['text'] ) ) {
                $run                = self::plain( $item['text'], [] );
                $runs[ $run->wire ] = $run;
            }
        }
        return array_values( $runs );
    }

    /**
     * @param array $translations run wire => translated run wire.
     * @return string|null The finished output, or null when a run has no translation.
     */
    public function assemble( array $translations ): ?string {
        $out = $this->render( $translations, false );
        return null === $out ? null : $this->prefix . $out . $this->suffix;
    }

    /**
     * The same, as a translation of the whole wire, so it can be stored and decode()d like a bought one.
     *
     * @param array $translations run wire => translated run wire.
     */
    public function assemble_wire( array $translations ): ?string {
        return $this->balanced ? $this->render( $translations, true ) : null;
    }

    private function render( array $translations, bool $as_wire ): ?string {
        $out = '';
        foreach ( $this->items as $item ) {
            if ( 'text' !== $item['t'] ) {
                $out .= $item[ $as_wire ? 'wire' : 'html' ];
                continue;
            }
            $text = $item['text'];
            if ( self::has_letters( $text ) ) {
                $run  = self::escape( $text );
                $text = isset( $translations[ $run ] ) ? self::response_text( $translations[ $run ] ) : '';
                if ( '' === $text ) {
                    return null;
                }
            }
            $text = $item['lead'] . $text . $item['trail'];
            $out .= $as_wire ? self::escape( $text ) : $this->out( $text );
        }
        return $out;
    }

    /**
     * @param string $translated A translation of $this->wire, fresh or stored. Untrusted.
     * @return string|null Null when its placeholders do not match, or it is empty.
     */
    public function decode( string $translated ): ?string {
        if ( '' === $this->wire || ! mb_check_encoding( $translated, 'UTF-8' ) ) {
            return null;
        }
        if ( $this->is_leaf() ) {
            $text = self::response_text( $translated );
            $item = $this->items[0];
            return '' === $text ? null : $this->prefix . $this->out( $item['lead'] . $text . $item['trail'] ) . $this->suffix;
        }
        $body = $this->match( self::trim_text( $translated ) );
        return null === $body || '' === $body ? null : $this->prefix . $body . $this->suffix;
    }

    /** Strict decode: every placeholder exactly once, on its own element name, properly nested. */
    private function match( string $translated ): ?string {
        $by_id = [];
        foreach ( $this->items as $item ) {
            if ( isset( $item['id'] ) ) {
                $by_id[ $item['id'] ] = $item;
            }
        }
        if ( ! preg_match_all( self::RESPONSE_TAG, $translated, $matches, PREG_OFFSET_CAPTURE ) ) {
            return $by_id ? null : $this->out( self::decode_entities( $translated ) );
        }

        $state = [ 'out' => '', 'stack' => [], 'by_id' => $by_id ];
        $at    = 0;
        foreach ( $matches[0] as [ $tag, $offset ] ) {
            if ( ! $this->match_text( substr( $translated, $at, $offset - $at ), $state ) || ! $this->match_tag( $tag, $state ) ) {
                return null;
            }
            $at = $offset + strlen( $tag );
        }
        if ( ! $this->match_text( substr( $translated, $at ), $state ) || $state['stack'] || $state['by_id'] ) {
            return null;
        }
        return $state['out'];
    }

    private function match_text( string $text, array &$state ): bool {
        if ( '' === $text ) {
            return true;
        }
        $inside = $state['stack'] ? $state['stack'][ count( $state['stack'] ) - 1 ]['item']['t'] : '';
        if ( 'keep' === $inside ) {
            return true; // Whatever became of a preserved phrase, the original has already been printed.
        }
        $blank = '' === self::trim_text( self::decode_entities( $text ) );
        if ( 'atom' === $inside ) {
            return $blank;
        }
        if ( ! $blank ) {
            self::mark_filled( $state['stack'] );
        }
        $state['out'] .= $this->out( self::decode_entities( $text ) );
        return true;
    }

    private function match_tag( string $tag, array &$state ): bool {
        preg_match( '/^<(\/?)([a-z]+)/i', $tag, $m );
        $closing = '/' === $m[1];
        $name    = strtolower( $m[2] );

        if ( $closing ) {
            if ( 'br' === $name ) {
                return true;
            }
            $frame = array_pop( $state['stack'] );
            if ( ! $frame || $frame['name'] !== $name || ( ! empty( $frame['item']['filled'] ) && ! $frame['filled'] ) ) {
                return false;
            }
            if ( 'open' === $frame['item']['t'] ) {
                $state['out'] .= $frame['item']['close'];
            }
            return true;
        }

        $id   = preg_match( '/\sid\s*=\s*["\']?(\d+)/i', $tag, $found ) ? (int) $found[1] : 0;
        $item = $state['by_id'][ $id ] ?? null;
        $top  = $state['stack'] ? $state['stack'][ count( $state['stack'] ) - 1 ]['item']['t'] : '';
        if ( ! $item || $item['name'] !== $name || 'keep' === $top || 'atom' === $top ) {
            return false;
        }
        unset( $state['by_id'][ $id ] );

        if ( 'keep' === $item['t'] ) {
            self::mark_filled( $state['stack'] );
            $state['out'] .= $this->out( $item['text'] );
        } else {
            $state['out'] .= $item['html'];
        }
        if ( 'br' !== $name ) {
            $state['stack'][] = [ 'name' => $name, 'item' => $item, 'filled' => false ];
        }
        return true;
    }

    private static function mark_filled( array &$stack ): void {
        foreach ( $stack as &$frame ) {
            $frame['filled'] = true;
        }
    }

    /** Tokenise the source into items, noting whether its tags pair up. */
    private function parse( string $html ): void {
        if ( false === preg_match_all( self::TOKEN, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
            return;
        }
        $tokens = $matches[0];
        $stack  = [];
        $at     = 0;
        for ( $i = 0, $n = count( $tokens ); $i < $n; $i++ ) {
            [ $token, $offset ] = $tokens[ $i ];
            if ( $offset < $at ) {
                continue; // Inside skipped content.
            }
            $this->add_text( substr( $html, $at, $offset - $at ) );
            $at = $offset + strlen( $token );

            if ( ! preg_match( '/^<(\/?)([a-zA-Z][^\s\/>]*)/', $token, $m ) ) {
                $this->items[] = [ 't' => 'atom', 'name' => 'b', 'html' => $token ];
                continue;
            }
            $name = strtolower( $m[2] );
            if ( '/' === $m[1] ) {
                $this->close_element( $name, $token, $stack );
            } elseif ( in_array( $name, self::VOID_TAGS, true ) ) {
                $this->items[] = [ 't' => 'atom', 'name' => 'br', 'html' => $token ];
            } elseif ( self::is_opaque( $name, $token ) ) {
                $end            = self::element_end( $name, $token, $tokens, $i );
                $this->balanced = $this->balanced && null !== $end;
                $end            = $end ?? strlen( $html );
                $this->items[]  = [ 't' => 'atom', 'name' => 'b', 'html' => substr( $html, $offset, $end - $offset ) ];
                $at            = $end;
            } else {
                $stack[]       = count( $this->items );
                $this->items[] = [ 't' => 'open', 'name' => $name, 'html' => $token ];
            }
        }
        $this->add_text( (string) substr( $html, $at ) );
        $this->balanced = $this->balanced && ! $stack;
    }

    private function add_text( string $raw ): void {
        if ( '' !== $raw ) {
            $this->items[] = [ 't' => 'text', 'text' => self::decode_entities( $raw ), 'raw' => $raw ];
        }
    }

    private function close_element( string $name, string $token, array &$stack ): void {
        $open = $stack ? $stack[ count( $stack ) - 1 ] : null;
        if ( null !== $open && $this->items[ $open ]['name'] === $name ) {
            array_pop( $stack );
            $this->items[ $open ]['match'] = count( $this->items );
            $this->items[ $open ]['close'] = $token;
            $this->items[]                 = [ 't' => 'close', 'name' => $name, 'html' => $token, 'open' => $open ];
            return;
        }

        $this->balanced = false;
        // The end of a skipped element that opened before this run: what precedes it is its content.
        if ( in_array( $name, self::OPAQUE_TAGS, true ) ) {
            foreach ( $this->items as &$item ) {
                if ( 'text' === $item['t'] ) {
                    $item = [ 't' => 'atom', 'name' => 'b', 'html' => $item['raw'] ];
                }
            }
            unset( $item );
        }
        $this->items[] = [ 't' => 'atom', 'name' => 'b', 'html' => $token ];
    }

    private static function is_opaque( string $name, string $tag ): bool {
        return in_array( $name, self::OPAQUE_TAGS, true )
            || preg_match( '/\stranslate\s*=\s*["\']?no\b/i', $tag )
            || preg_match( '/\sclass\s*=\s*(?:"[^"]*?\b(?:no|skip)translate\b|\'[^\']*?\b(?:no|skip)translate\b|(?:no|skip)translate\b)/i', $tag );
    }

    /** @return int|null Byte offset just past the element opened by tokens[$i], null when it never closes. */
    private static function element_end( string $name, string $token, array $tokens, int $i ): ?int {
        if ( in_array( $name, [ 'svg', 'math' ], true ) && '/>' === substr( $token, -2 ) ) {
            return $tokens[ $i ][1] + strlen( $token );
        }
        $depth   = 1;
        $pattern = '/^<(\/?)' . preg_quote( $name, '/' ) . '(?=[\s\/>])/i';
        for ( $j = $i + 1, $n = count( $tokens ); $j < $n; $j++ ) {
            [ $next, $offset ] = $tokens[ $j ];
            if ( ! preg_match( $pattern, $next, $m ) ) {
                continue;
            }
            if ( '/' === $m[1] ) {
                $depth--;
            } elseif ( '/>' !== substr( $next, -2 ) && ! in_array( $name, [ 'script', 'style', 'textarea' ], true ) ) {
                $depth++;
            }
            if ( 0 === $depth ) {
                return $offset + strlen( $next );
            }
        }
        return null;
    }

    /** Trim the edges, apply preserve phrases, number the placeholders and write the wire. */
    private function build( array $preserve ): void {
        if ( $this->balanced ) {
            $this->mark_text_elements();
            $this->peel();
        }
        $this->split_text( self::sort_phrases( $preserve ) );

        if ( ! $this->translatable() ) {
            $this->items = [];
            return;
        }
        if ( $this->balanced ) {
            $this->number();
        }
    }

    /** Set 'filled' on each element that holds text: such a one must still hold some after translation. */
    private function mark_text_elements(): void {
        $open = [];
        foreach ( $this->items as $i => $item ) {
            if ( 'open' === $item['t'] ) {
                $this->items[ $i ]['filled'] = false;
                $open[]                      = $i;
            } elseif ( 'close' === $item['t'] ) {
                array_pop( $open );
            } elseif ( 'text' === $item['t'] && '' !== self::trim_text( $item['text'] ) ) {
                foreach ( $open as $index ) {
                    $this->items[ $index ]['filled'] = true;
                }
            }
        }
    }

    /** Move everything billable-but-pointless at both edges into prefix and suffix. */
    private function peel(): void {
        $items = $this->items;
        $lo    = 0;
        $hi    = count( $items ) - 1;

        while ( $lo <= $hi ) {
            $first = $items[ $lo ];
            $last  = $items[ $hi ];
            if ( 'text' === $first['t'] ) {
                $rest          = (string) preg_replace( '/^\s+/u', '', $first['text'] );
                $this->prefix .= substr( $first['text'], 0, strlen( $first['text'] ) - strlen( $rest ) );
                $items[ $lo ]['text'] = $rest;
                if ( '' === $rest ) {
                    $lo++;
                    continue;
                }
                $first = $items[ $lo ];
                $last  = $items[ $hi ];
            }
            if ( 'text' === $last['t'] ) {
                $rest         = (string) preg_replace( '/\s+$/u', '', $last['text'] );
                $this->suffix = substr( $last['text'], strlen( $rest ) ) . $this->suffix;
                $items[ $hi ]['text'] = $rest;
                if ( '' === $rest ) {
                    $hi--;
                    continue;
                }
            }

            if ( 'atom' === $first['t'] ) {
                $this->prefix .= $first['html'];
                $lo++;
            } elseif ( 'atom' === $last['t'] ) {
                $this->suffix = $last['html'] . $this->suffix;
                $hi--;
            } elseif ( 'open' === $first['t'] && ! $first['filled'] ) {
                $this->prefix .= self::source_of( $items, $lo, $first['match'] );
                $lo            = $first['match'] + 1;
            } elseif ( 'close' === $last['t'] && ! $items[ $last['open'] ]['filled'] ) {
                $this->suffix = self::source_of( $items, $last['open'], $hi ) . $this->suffix;
                $hi           = $last['open'] - 1;
            } elseif ( 'open' === $first['t'] && $first['match'] === $hi ) {
                $this->prefix .= $first['html'];
                $this->suffix  = $first['close'] . $this->suffix;
                $lo++;
                $hi--;
            } else {
                break;
            }
        }
        $this->items = $lo <= $hi ? array_slice( $items, $lo, $hi - $lo + 1 ) : [];
    }

    /** Only ever spans markup and whitespace: elements without text. */
    private static function source_of( array $items, int $from, int $to ): string {
        $out = '';
        for ( $i = $from; $i <= $to; $i++ ) {
            $out .= 'text' === $items[ $i ]['t'] ? $items[ $i ]['text'] : $items[ $i ]['html'];
        }
        return $out;
    }

    /** Longest first, so "Token Plus" wins over "Token". */
    private static function sort_phrases( array $preserve ): array {
        $phrases = [];
        foreach ( $preserve as $phrase ) {
            $phrase = self::trim_text( self::decode_entities( (string) $phrase ) );
            if ( '' !== $phrase ) {
                $phrases[] = $phrase;
            }
        }
        usort( $phrases, static function ( $a, $b ) {
            return mb_strlen( $b, 'UTF-8' ) <=> mb_strlen( $a, 'UTF-8' );
        } );
        return $phrases;
    }

    /** Break text items at preserved phrases and set aside each run's surrounding whitespace. */
    private function split_text( array $phrases ): void {
        $out = [];
        foreach ( $this->items as $item ) {
            if ( 'text' !== $item['t'] ) {
                $out[] = $item;
                continue;
            }
            $pieces = [ [ 'text', $item['text'] ] ];
            foreach ( $phrases as $phrase ) {
                $next = [];
                foreach ( $pieces as $piece ) {
                    if ( 'keep' === $piece[0] ) {
                        $next[] = $piece;
                        continue;
                    }
                    foreach ( explode( $phrase, $piece[1] ) as $index => $part ) {
                        if ( $index ) {
                            $next[] = [ 'keep', $phrase ];
                        }
                        if ( '' !== $part ) {
                            $next[] = [ 'text', $part ];
                        }
                    }
                }
                $pieces = $next;
            }
            foreach ( $pieces as [ $type, $text ] ) {
                if ( 'keep' === $type ) {
                    $out[] = [ 't' => 'keep', 'name' => 'span', 'text' => $text, 'html' => $this->out( $text ) ];
                    continue;
                }
                $core  = self::trim_text( $text );
                $lead  = '' === $core ? $text : substr( $text, 0, strpos( $text, $core ) );
                $out[] = [ 't' => 'text', 'text' => $core, 'lead' => $lead, 'trail' => (string) substr( $text, strlen( $lead ) + strlen( $core ) ), 'raw' => $item['raw'] ];
            }
        }
        $this->items = $out;
    }

    private function number(): void {
        $id   = 0;
        $open = [];
        foreach ( $this->items as &$item ) {
            switch ( $item['t'] ) {
                case 'text':
                    $this->wire .= self::escape( $item['lead'] . $item['text'] . $item['trail'] );
                    continue 2;
                case 'keep':
                    $item['id']   = ++$id;
                    $item['wire'] = '<span translate="no" id="' . $id . '">' . self::escape( $item['text'] ) . '</span>';
                    break;
                case 'atom':
                    $item['id']   = ++$id;
                    $item['wire'] = 'br' === $item['name'] ? '<br id="' . $id . '">' : '<b id="' . $id . '"></b>';
                    break;
                case 'open':
                    $item['name'] = 'a' === $item['name'] ? 'a' : 'b';
                    $item['id']   = ++$id;
                    $item['wire'] = '<' . $item['name'] . ' id="' . $id . '">';
                    $open[]       = $item['name'];
                    break;
                case 'close':
                    $item['wire'] = '</' . array_pop( $open ) . '>';
                    break;
            }
            $this->wire .= $item['wire'];
        }
        unset( $item );
    }

    /** A translation reduced to text: placeholder-shaped tags are dropped, everything else is literal. */
    private static function response_text( string $translated ): string {
        return self::trim_text( self::decode_entities( (string) preg_replace( self::RESPONSE_TAG, '', $translated ) ) );
    }

    private function out( string $text ): string {
        return $this->plain ? $text : self::escape( $text );
    }

    private static function escape( string $text ): string {
        return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }

    private static function decode_entities( string $text ): string {
        if ( false === strpos( $text, '&' ) ) {
            return $text;
        }
        // WordPress 6.6+ reads entities the way a browser does, including "&nbsp" without its semicolon.
        return class_exists( 'WP_HTML_Decoder' )
            ? WP_HTML_Decoder::decode_text_node( $text )
            : html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    private static function trim_text( string $text ): string {
        return (string) preg_replace( '/^\s+|\s+$/u', '', $text );
    }

    private static function has_letters( string $text ): bool {
        return (bool) preg_match( '/\p{L}/u', $text );
    }
}
