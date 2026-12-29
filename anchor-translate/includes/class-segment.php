<?php
/**
 * Anchor Translate — one sentence-sized piece of a page, as it goes to Google and comes back.
 *
 * The wire string carries only text and bare numbered placeholders: <a id="1"> and <b id="2"> around text,
 * <br id="3"> for anything that holds none, <span translate="no" id="4"> around a preserved phrase. decode() prints the original tags of THIS page plus escaped text and nothing
 * else, so neither Google nor a stored row can put markup on a page.
 *
 * Markup that is billed for nothing stays off the wire and is put back by decode: surrounding whitespace,
 * edge elements without text, and wrappers around the whole content.
 *
 * Everything here fails closed: a regex that gives up, or markup that cannot be read, leaves the page's own
 * bytes alone.
 *
 * A segment whose tags do not pair up has no wire: its text runs are bought one by one and assemble() puts
 * them between the untouched tags. A segment without a single letter is not translatable() and is left alone.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Segment {

    /**
     * Stored under a sentence's wire when its bought translation did not fit: never buy that sentence again,
     * only its text runs. decode() refuses it, so it cannot reach a page.
     */
    const REJECTED = "\x01rejected";

    /**
     * Comments, declarations and tags. A quoted attribute value may contain ">"; a tag with an unclosed
     * quoted value is not a tag, so it stays in the text and add_text() refuses the segment.
     */
    const TOKEN = '/<!--.*?(?:-->|$)|<![^>]*+>|<\?[^>]*+>|<\/?[a-zA-Z][^\s\/>]*+(?:=\s*+"[^"]*+"|=\s*+\'[^\']*+\'|(?!=\s*+["\'])[^>])*+>/s';

    /** The only tags read out of a translation. Anything else in it is text. */
    const RESPONSE_TAG = '/<\/?(?:a|b|br|span)(?=[\s\/>])(?:=\s*+"[^"]*+"|=\s*+\'[^\']*+\'|[^<>])*+>/i';

    /**
     * A space and then a punctuation mark that belongs to the word before it, not ".5" or "...". Google puts
     * such a space after a closing tag.
     */
    const SPACED_MARK = '/^\s+(?=[.,:;?!)\]،؛؟](?![\p{L}\p{N}.])|[。，、：；？！])/u';

    /** The same for French, which writes a space before : ; ? and ! */
    const SPACED_MARK_FRENCH = '/^\s+(?=[.,)\]](?![\p{L}\p{N}.]))/u';

    const VOID_TAGS = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ];

    /** What \s matches beyond ASCII. */
    const WIDE_SPACES = [ "\u{0085}", "\u{00A0}", "\u{1680}", "\u{180E}", "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}", "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}" ];

    /** Email and web addresses among other words, and "name@" before a tag such as <wbr>. */
    const ADDRESS = '~([a-z0-9._%+-]+@(?:(?:[a-z0-9-]+\.)+[a-z]{2,}|(?=\s*$))|https?://\S*[^\s.,;:!?)\]"\'])~iu';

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
    /** @var string The finished items, serialised: a page has thousands, and as arrays they take five times the memory. */
    private $packed   = '';
    private $has_words = false;
    private $leaf      = false;
    /** @var int */
    private $characters = 0;

    /** Inline HTML as it appears in the page. decode() returns HTML. */
    public static function encode( string $html, array $preserve ): self {
        $segment = new self( false );
        if ( mb_check_encoding( $html, 'UTF-8' ) ) {
            try {
                $segment->parse( $html );
                $segment->build( $preserve );
                $segment->pack();
            } catch ( UnexpectedValueException $e ) {
                return new self( false );
            }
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
            try {
                $segment->items = [ [ 't' => 'text', 'text' => $text, 'raw' => $text ] ];
                $segment->build( $preserve );
                $segment->pack();
            } catch ( UnexpectedValueException $e ) {
                return new self( true );
            }
        }
        return $segment;
    }

    private function __construct( bool $plain ) {
        $this->plain = $plain;
    }

    public function translatable(): bool {
        return $this->has_words;
    }

    /** Length of the page's own text in it, without tags and without phrases that are never translated. */
    public function characters(): int {
        return $this->characters;
    }

    private function pack(): void {
        foreach ( $this->items as $item ) {
            $this->characters += 'text' === $item['t'] ? mb_strlen( $item['text'], 'UTF-8' ) : 0;
        }
        $this->leaf   = $this->balanced && 1 === count( $this->items ) && 'text' === $this->items[0]['t'];
        $this->packed = serialize( $this->items ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- never leaves this object.
        $this->items  = [];
    }

    private function items(): array {
        return '' === $this->packed ? [] : unserialize( $this->packed, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
    }

    /** One run of text and nothing else: its translation cannot be structurally wrong. */
    public function is_leaf(): bool {
        return $this->leaf;
    }

    /** @return self[] The text runs that can be bought on their own, unique by wire. */
    public function runs(): array {
        $runs = [];
        foreach ( $this->items() as $item ) {
            if ( ! empty( $item['letters'] ) ) {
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
        try {
            $out = $this->render( $translations, false );
        } catch ( UnexpectedValueException $e ) {
            return null;
        }
        return null === $out ? null : $this->prefix . $out . $this->suffix;
    }

    /**
     * The same, as a translation of the whole wire, so it can be stored and decode()d like a bought one.
     *
     * @param array $translations run wire => translated run wire.
     */
    public function assemble_wire( array $translations ): ?string {
        try {
            return $this->balanced ? $this->render( $translations, true ) : null;
        } catch ( UnexpectedValueException $e ) {
            return null;
        }
    }

    private function render( array $translations, bool $as_wire ): ?string {
        $out = '';
        foreach ( $this->items() as $item ) {
            if ( 'text' !== $item['t'] ) {
                $out .= $item[ $as_wire ? 'wire' : 'html' ];
                continue;
            }
            $text = $item['text'];
            if ( $item['letters'] ) {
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
     * @param string $lang       Its language, which decides the space before punctuation. Not needed to see if it fits.
     * @return string|null Null when its placeholders do not match, or it is empty.
     */
    public function decode( string $translated, string $lang = '' ): ?string {
        if ( '' === $this->wire || self::REJECTED === $translated || ! mb_check_encoding( $translated, 'UTF-8' ) ) {
            return null;
        }
        try {
            return $this->read( $translated, $lang );
        } catch ( UnexpectedValueException $e ) {
            return null;
        }
    }

    private function read( string $translated, string $lang ): ?string {
        if ( $this->is_leaf() ) {
            $text = self::response_text( $translated );
            $item = $this->items()[0];
            return '' === $text ? null : $this->prefix . $this->out( $item['lead'] . $text . $item['trail'] ) . $this->suffix;
        }
        $body = $this->match( self::trim_text( $translated ), $lang );
        return null === $body || '' === $body ? null : $this->prefix . $body . $this->suffix;
    }

    /** Strict decode: every placeholder exactly once, on its own element name, properly nested. */
    private function match( string $translated, string $lang ): ?string {
        $by_id  = [];
        $spaced = 'fr' === strtolower( substr( $lang, 0, 2 ) ) ? self::SPACED_MARK_FRENCH : self::SPACED_MARK;
        foreach ( $this->items() as $item ) {
            if ( '' !== $spaced && 'text' === $item['t'] && self::search( self::SPACED_MARK, $item['lead'] . $item['text'], $m ) ) {
                $spaced = ''; // The page itself writes a space there: leave them all.
            }
            if ( isset( $item['id'] ) ) {
                $by_id[ $item['id'] ] = $item;
            }
        }
        if ( ! self::search_all( self::RESPONSE_TAG, $translated, $matches ) ) {
            return $by_id ? null : $this->out( self::decode_entities( $translated ) );
        }

        $state = [ 'out' => '', 'stack' => [], 'by_id' => $by_id, 'spaced' => $spaced, 'closed' => false ];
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
        if ( $state['stack'] && 'keep' === $state['stack'][ count( $state['stack'] ) - 1 ]['item']['t'] ) {
            return true; // Whatever became of a preserved phrase, the original has already been printed.
        }
        $text = self::decode_entities( $text );
        if ( '' !== self::trim_text( $text ) ) {
            self::mark_filled( $state['stack'] );
        }
        if ( $state['closed'] && '' !== $state['spaced'] && self::search( $state['spaced'], $text, $m ) ) {
            $text = substr( $text, strlen( $m[0] ) );
        }
        $state['out'] .= $this->out( $text );
        return true;
    }

    private function match_tag( string $tag, array &$state ): bool {
        self::search( '/^<(\/?)([a-z]+)/i', $tag, $m );
        $closing = '/' === $m[1];
        $name    = strtolower( $m[2] );

        $state['closed'] = $closing;
        if ( $closing ) {
            if ( 'br' === $name ) {
                return true;
            }
            $frame = array_pop( $state['stack'] );
            // Every element sent as a pair holds text, so one that comes back empty has lost it.
            if ( ! $frame || $frame['name'] !== $name || ! $frame['filled'] ) {
                return false;
            }
            if ( 'open' === $frame['item']['t'] ) {
                $state['out'] .= $frame['item']['close'];
            }
            return true;
        }

        $id   = self::search( '/\sid\s*=\s*["\']?(\d+)/i', $tag, $found ) ? (int) $found[1] : 0;
        $item = $state['by_id'][ $id ] ?? null;
        $open = array_column( $state['stack'], 'name' );
        if ( ! $item || $item['name'] !== $name || 'span' === end( $open ) || ( 'a' === $name && in_array( 'a', $open, true ) ) ) {
            return false; // Nothing goes inside a preserved phrase, and no link goes inside a link.
        }
        unset( $state['by_id'][ $id ] );

        if ( 'keep' === $item['t'] ) {
            self::mark_filled( $state['stack'] );
        }
        $state['out'] .= $item['html'];
        if ( 'br' !== $name ) {
            $state['stack'][] = [ 'name' => $name, 'item' => $item, 'filled' => 'keep' === $item['t'] ];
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
        self::search_all( self::TOKEN, $html, $matches );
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

            if ( ! self::search( '/^<(\/?)([a-zA-Z][^\s\/>]*+)/', $token, $m ) ) {
                $this->items[] = [ 't' => 'atom', 'name' => 'br', 'html' => $token ];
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
                $this->items[]  = [ 't' => 'atom', 'name' => 'br', 'html' => substr( $html, $offset, $end - $offset ) ];
                $at            = $end;
            } else {
                // A link opened inside a link can never come back that way (see match_tag), so buy the runs.
                if ( 'a' === $name && in_array( 'a', array_column( array_intersect_key( $this->items, array_flip( $stack ) ), 'name' ), true ) ) {
                    $this->balanced = false;
                }
                $stack[]       = count( $this->items );
                $this->items[] = [ 't' => 'open', 'name' => $name, 'html' => $token ];
            }
        }
        $this->add_text( (string) substr( $html, $at ) );
        $this->balanced = $this->balanced && ! $stack;
    }

    private function add_text( string $raw ): void {
        if ( self::search( '/<[a-zA-Z\/!?]/', $raw, $m ) ) {
            throw new UnexpectedValueException( 'Markup that could not be read.' );
        }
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
                    $item = [ 't' => 'atom', 'name' => 'br', 'html' => $item['raw'] ];
                }
            }
            unset( $item );
        }
        $this->items[] = [ 't' => 'atom', 'name' => 'br', 'html' => $token ];
    }

    private static function is_opaque( string $name, string $tag ): bool {
        return in_array( $name, self::OPAQUE_TAGS, true )
            || self::search( '/\stranslate\s*=\s*["\']?no\b/i', $tag, $m )
            || self::search( '/\sclass\s*=\s*(?:"[^"]*?\b(?:no|skip)translate\b|\'[^\']*?\b(?:no|skip)translate\b|(?:no|skip)translate\b)/i', $tag, $m );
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
            if ( ! self::search( $pattern, $next, $m ) ) {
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
            $this->collapse();
            $this->peel();
        }
        $this->split_text( self::sort_phrases( $preserve ) );

        $this->has_words = (bool) array_filter( array_column( $this->items, 'letters' ) );
        if ( ! $this->has_words ) {
            $this->items = [];
            return;
        }
        if ( $this->balanced ) {
            $this->number();
        }
    }

    /**
     * Turn every element that holds no text, with all that is in it, into one atom of its original bytes:
     * nothing can then be moved into it or pulled out of it. The same for an element with nothing but an
     * address, which is kept as it is. Links 'open' and 'close' items to each other.
     */
    private function collapse(): void {
        $out  = [];
        $open = [];
        foreach ( $this->items as $item ) {
            if ( 'open' === $item['t'] ) {
                $open[] = [ count( $out ), false, '' ];
                $out[]  = $item;
                continue;
            }
            if ( 'close' !== $item['t'] ) {
                if ( $open && 'text' === $item['t'] ) {
                    $last              = count( $open ) - 1;
                    $open[ $last ][1]  = $open[ $last ][1] || '' !== self::trim_text( $item['text'] );
                    $open[ $last ][2] .= $item['text'];
                }
                $out[] = $item;
                continue;
            }
            [ $start, $has_text, $text ] = array_pop( $open );
            $address = $has_text && self::search( '/\p{L}/u', $text, $m ) && self::is_address( $text );
            if ( $open ) {
                $open[ count( $open ) - 1 ][1] = $open[ count( $open ) - 1 ][1] || $has_text;
                $open[ count( $open ) - 1 ][2] .= $text;
            }
            if ( ! $has_text || $address ) {
                $html = '';
                foreach ( array_splice( $out, $start ) as $inner ) {
                    $html .= $inner['raw'] ?? $inner['html'];
                }
                $html .= $item['html'];
                $out[] = $address
                    ? [ 't' => 'keep', 'name' => 'span', 'text' => $text, 'html' => $html ]
                    : [ 't' => 'atom', 'name' => 'br', 'html' => $html ];
                continue;
            }
            $out[ $start ]['match'] = count( $out );
            $item['open']           = $start;
            $out[]                  = $item;
        }
        $this->items = $out;
    }

    /** Move everything billable-but-pointless at both edges into prefix and suffix. */
    private function peel(): void {
        $items = $this->items;
        $lo    = 0;
        $hi    = count( $items ) - 1;

        while ( $lo <= $hi ) {
            if ( 'text' === $items[ $lo ]['t'] ) {
                [ $lead, $core, $trail ] = self::split_space( $items[ $lo ]['text'] );
                $this->prefix           .= $this->out( $lead );
                $items[ $lo ]['text']    = $core . $trail;
                if ( '' === $core ) {
                    $lo++;
                    continue;
                }
            }
            if ( 'text' === $items[ $hi ]['t'] ) {
                [ $lead, $core, $trail ] = self::split_space( $items[ $hi ]['text'] );
                if ( '' === $core ) { // All space, which split_space() reports as leading.
                    $this->suffix = $this->out( $items[ $hi ]['text'] ) . $this->suffix;
                    $hi--;
                    continue;
                }
                $this->suffix         = $this->out( $trail ) . $this->suffix;
                $items[ $hi ]['text'] = $lead . $core;
            }

            $first = $items[ $lo ];
            $last  = $items[ $hi ];
            if ( 'atom' === $first['t'] ) {
                $this->prefix .= $first['html'];
                $lo++;
            } elseif ( 'atom' === $last['t'] ) {
                $this->suffix = $last['html'] . $this->suffix;
                $hi--;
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

    /** @return array[] [ 'keep'|'text', text ] */
    private static function split_addresses( string $text ): array {
        if ( false === strpos( $text, '@' ) && false === strpos( $text, '://' ) || self::is_address( $text ) ) {
            return [ [ 'text', $text ] ];
        }
        $parts = preg_split( self::ADDRESS, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( false === $parts ) {
            throw new UnexpectedValueException( 'The regex engine gave up.' );
        }
        $pieces = [];
        foreach ( $parts as $index => $part ) {
            if ( '' !== $part ) {
                $pieces[] = [ $index % 2 ? 'keep' : 'text', $part ];
            }
        }
        return $pieces;
    }

    /** Break text items at addresses and preserved phrases and set aside each run's surrounding whitespace. */
    private function split_text( array $phrases ): void {
        $out = [];
        foreach ( $this->items as $item ) {
            if ( 'text' !== $item['t'] ) {
                $out[] = $item;
                continue;
            }
            $pieces = self::split_addresses( $item['text'] );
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
                [ $lead, $core, $trail ] = self::split_space( $text );
                $words = self::search( '/\p{L}/u', $core, $m ) && ! self::is_address( $core );
                $out[] = [ 't' => 'text', 'text' => $core, 'lead' => $lead, 'trail' => $trail, 'letters' => $words ];
            }
        }
        $this->items = $out;
    }

    /**
     * Nothing but email and web addresses, with any punctuation around them: there is nothing to translate,
     * and nothing that should leave the site.
     */
    private static function is_address( string $text ): bool {
        if ( false === strpos( $text, '.' ) ) {
            return false;
        }
        $address = '~^(?:[a-z0-9._%+-]+@[^\s@]+\.[^\s@.]+'                // name@host.tld
            . '|(?:https?://|www\.)\S+'                                  // a full web address
            . '|(?:[a-z0-9-]+\.)+(?-i:com|org|net|edu|gov|info|biz|io|co|us|uk|ca|au|de)(?:[/?#]\S*)?)$~iu'; // a bare one; "Contact.Us" is words
        foreach ( explode( ' ', strtr( $text, "\t\r\n|,;", '      ' ) ) as $word ) {
            $word = trim( $word, '()[]<>{}.:!?"\'-' );
            if ( '' !== $word && ! self::search( $address, $word, $m ) ) {
                return false;
            }
        }
        return true;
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
                    $item['wire'] = '<br id="' . $id . '">';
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
        $text = preg_replace( self::RESPONSE_TAG, '', $translated );
        if ( null === $text ) {
            throw new UnexpectedValueException( 'The regex engine gave up.' );
        }
        return self::trim_text( self::decode_entities( $text ) );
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

    /**
     * Surrounding whitespace, without a regex: a trailing-space pattern backtracks badly on a long run.
     *
     * @return string[] [ leading space, the rest, trailing space ]; joined they are $text again.
     */
    private static function split_space( string $text ): array {
        $length = strlen( $text );
        $start  = 0;
        while ( $start < $length && ( $size = self::space_at( $text, $start, 1 ) ) ) {
            $start += $size;
        }
        $end = $length;
        while ( $end > $start && ( $size = self::space_at( $text, $end, -1 ) ) ) {
            $end -= $size;
        }
        return [ substr( $text, 0, $start ), substr( $text, $start, $end - $start ), substr( $text, $end ) ];
    }

    /** Bytes of the whitespace character starting (direction 1) or ending (-1) at $at; 0 when there is none. */
    private static function space_at( string $text, int $at, int $direction ): int {
        if ( false !== strpos( " \t\n\r\x0B\x0C", $text[ $direction > 0 ? $at : $at - 1 ] ) ) {
            return 1;
        }
        foreach ( self::WIDE_SPACES as $space ) {
            $size = strlen( $space );
            $from = $direction > 0 ? $at : $at - $size;
            if ( $from >= 0 && $from + $size <= strlen( $text ) && 0 === substr_compare( $text, $space, $from, $size ) ) {
                return $size;
            }
        }
        return 0;
    }

    private static function trim_text( string $text ): string {
        return self::split_space( $text )[1];
    }

    /** preg_match() that cannot be mistaken for "no match" when the engine gives up. */
    private static function search( string $pattern, string $subject, &$matches ): bool {
        $result = preg_match( $pattern, $subject, $matches );
        if ( false === $result ) {
            throw new UnexpectedValueException( 'The regex engine gave up.' );
        }
        return 1 === $result;
    }

    /** As search(), for every match, with byte offsets. */
    private static function search_all( string $pattern, string $subject, &$matches ): bool {
        $result = preg_match_all( $pattern, $subject, $matches, PREG_OFFSET_CAPTURE );
        if ( false === $result ) {
            throw new UnexpectedValueException( 'The regex engine gave up.' );
        }
        return $result > 0;
    }
}
