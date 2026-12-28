<?php
/**
 * Anchor Translate — one read through a page, noting by byte offset what may be translated or re-linked.
 *
 * Nothing is changed here. Elements are tracked the way a browser closes them, closely enough that excluded
 * content neither leaks out nor swallows the rest of the page.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Page_Scan {

    /** Elements that stay inside a sentence. Anything else ends one. */
    const INLINE = [ 'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'data', 'del', 'dfn', 'em', 'font', 'i', 'img', 'input', 'ins', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr' ];

    /** Kept whole inside a sentence; their content is never sent. */
    const INLINE_OPAQUE = [ 'code', 'kbd', 'math', 'samp', 'svg' ];

    /** Content never translated. A select is not here: its options are. */
    const OPAQUE = [ 'audio', 'canvas', 'code', 'iframe', 'kbd', 'math', 'noscript', 'object', 'pre', 'samp', 'script', 'style', 'svg', 'template', 'textarea', 'video' ];

    /** Not even their own title or label is translated. */
    const SEALED = [ 'code', 'kbd', 'math', 'pre', 'samp', 'script', 'style', 'svg' ];

    /** The reader takes these whole, content and closing tag, as one token. */
    const WHOLE = [ 'iframe', 'noembed', 'noframes', 'script', 'style', 'textarea', 'title', 'xmp' ];

    const VOID_TAGS = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr' ];

    /** opened element => [ what it closes, how far up to look ]. */
    const IMPLIED_END = [
        'li'       => [ [ 'li' ], [ 'menu', 'ol', 'ul' ] ],
        'dt'       => [ [ 'dd', 'dt' ], [ 'dl' ] ],
        'dd'       => [ [ 'dd', 'dt' ], [ 'dl' ] ],
        'option'   => [ [ 'option' ], [ 'datalist', 'optgroup', 'select' ] ],
        'optgroup' => [ [ 'optgroup', 'option' ], [ 'select' ] ],
        'tr'       => [ [ 'tr' ], [ 'table' ] ],
        'td'       => [ [ 'td', 'th' ], [ 'table', 'tr' ] ],
        'th'       => [ [ 'td', 'th' ], [ 'table', 'tr' ] ],
    ];

    /** Opening one of these ends an open paragraph. */
    const ENDS_PARAGRAPH = [ 'address', 'article', 'aside', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul' ];

    /** A tag inside one of these cannot close, or end by implication, an element around it. */
    const BOUNDARY = [ 'applet', 'caption', 'html', 'marquee', 'object', 'table', 'td', 'template', 'th' ];

    /** Parts of a table can be closed from inside a cell or caption, up to the table they belong to. */
    const TABLE_PARTS    = [ 'caption', 'colgroup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr' ];
    const TABLE_BOUNDARY = [ 'html', 'table', 'template' ];

    const META_TEXT = [ 'description', 'og:description', 'og:title', 'twitter:description', 'twitter:title' ];

    /** Hidden fields that say where to go after a form: wp_nonce_field()'s and the one WordPress uses itself. */
    const RETURN_FIELDS = [ '_wp_http_referer', 'redirect_to' ];

    /** @var array start => [ 'src' => opening tag bytes, 'set' => [ attribute => new value ] ] */
    public $tags = [];
    /** @var array [ tag start, attribute, decoded value ] */
    public $attributes = [];
    /** @var array [ start, end ] of each sentence. */
    public $runs = [];
    /** @var array [ start, end, decoded text ] of each <title>'s content. */
    public $titles = [];
    /** @var array tag start => [ 'has_value' => bool, 'texts' => [ [ start, end, decoded ] ], 'mixed' => bool ] */
    public $options = [];
    /** @var array [ start, end ] of each script element that is not excluded. */
    public $scripts = [];
    /** @var array|null [ 'start' => int, 'lang' => mixed, 'dir' => mixed ] of <html>. */
    public $root = null;

    private $html;
    private $reader;
    private $classes;
    private $ids;
    private $localize;
    private $base;
    private $based = false;

    /** @var array Open elements: [ name, excluded, opaque, start ]. */
    private $stack = [];
    /** @var array name => how many are open. */
    private $open     = [];
    private $excluded = 0;
    private $opaque   = 0;
    private $foreign  = false;
    /** @var array|null The sentence being read: [ start, end, has text ]. */
    private $run = null;

    /**
     * @param string[] $classes  Excluded class names.
     * @param string[] $ids      Excluded ids.
     * @param callable $localize fn( string $url, string $base ): string
     * @param string   $base     The page's own URL, for relative links.
     */
    public function __construct( string $html, array $classes, array $ids, callable $localize, string $base ) {
        $this->html     = $html;
        $this->classes  = array_merge( [ 'notranslate', 'skiptranslate' ], $classes );
        $this->ids      = $ids;
        $this->localize = $localize;
        $this->base     = $base;
        $this->reader   = new Anchor_Translate_Html_Reader( $html );
        $this->read();
    }

    /** Where the reader stops early (a truncated document), the rest is simply never noted. */
    private function read(): void {
        while ( $this->reader->next_token() ) {
            Anchor_Translate_Memory::check();
            $type = $this->reader->get_token_type();
            if ( '#text' !== $type && '#tag' !== $type ) {
                continue; // Comments and the like neither start nor end a sentence.
            }
            $span = $this->reader->span();
            if ( null === $span ) {
                break;
            }
            if ( '#text' === $type ) {
                $this->text( $span[0], $span[1] );
            } elseif ( $this->reader->is_tag_closer() ) {
                $this->closer( strtolower( $this->reader->get_tag() ), $span[1] );
            } else {
                $this->opener( strtolower( $this->reader->get_tag() ), $span[0], $span[1] );
            }
        }
        $this->flush();
    }

    private function skipping(): bool {
        return $this->excluded > 0 || $this->opaque > 0;
    }

    private function text( int $start, int $end ): void {
        if ( $this->skipping() || strspn( $this->html, " \t\r\n\f", $start, $end - $start ) === $end - $start ) {
            return;
        }
        if ( empty( $this->open['option'] ) ) {
            $this->extend( $start, $end, true );
            return;
        }
        $top = $this->stack[ count( $this->stack ) - 1 ];
        if ( 'option' === $top['name'] && isset( $this->options[ $top['start'] ] ) ) {
            $this->options[ $top['start'] ]['texts'][] = [ $start, $end, $this->reader->get_modifiable_text() ];
        }
    }

    private function opener( string $name, int $start, int $end ): void {
        $this->close_implied( $name );

        $excluded = $this->is_excluded();
        $hidden   = $excluded || $this->skipping();
        $inline   = in_array( $name, self::INLINE, true );
        $foreign  = 'svg' === $name || 'math' === $name || ! empty( $this->open['svg'] ) || ! empty( $this->open['math'] );
        $empty    = in_array( $name, self::VOID_TAGS, true )
            || ( $foreign && $this->reader->has_self_closing_flag() )
            || ( ! $this->foreign && in_array( $name, self::WHOLE, true ) );

        $this->note_links( $name, $start, $end );
        if ( ! $hidden ) {
            $this->note_text( $name, $start, $end );
            if ( 'script' === $name && $empty ) {
                $this->scripts[] = [ $start, $end ];
            }
        }

        if ( $excluded || ( ! $inline && ! in_array( $name, self::INLINE_OPAQUE, true ) && ! $this->opaque ) ) {
            $this->flush();
        } elseif ( $inline && ! $hidden ) {
            $this->extend( $start, $end, false );
        }
        if ( ! empty( $this->open['option'] ) ) {
            $this->spoil_option();
        }
        if ( $empty ) {
            return;
        }

        $opaque        = in_array( $name, self::OPAQUE, true );
        $this->stack[] = [ 'name' => $name, 'excluded' => $excluded, 'opaque' => $opaque, 'start' => $start ];
        $this->open[ $name ] = ( $this->open[ $name ] ?? 0 ) + 1;
        $this->excluded     += (int) $excluded;
        $this->opaque       += (int) $opaque;
        if ( ( 'svg' === $name || 'math' === $name ) && ! $this->foreign ) {
            $this->foreign = $this->reader->read_as( $name );
        }
    }

    /** Markup inside an option means its text could not be pinned as its value: leave that option alone. */
    private function spoil_option(): void {
        for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
            $start = $this->stack[ $i ]['start'];
            if ( isset( $this->options[ $start ] ) ) {
                $this->options[ $start ]['mixed'] = true;
                return;
            }
        }
    }

    private function closer( string $name, int $end ): void {
        if ( 'br' === $name ) {
            return;
        }
        $inline = in_array( $name, self::INLINE, true );
        // As in a browser, a stray </span> does not reach past a block to close something outside it, nor a stray
        // </div> out of a table cell.
        $limits = self::boundary( $name );
        $at     = $this->find( [ $name ], static function ( $open ) use ( $inline, $limits ) {
            return $inline ? ! in_array( $open, self::INLINE, true ) : in_array( $open, $limits, true );
        } );
        if ( null === $at ) {
            if ( ! $inline && ! $this->skipping() ) {
                $this->flush();
            }
            return;
        }

        $popped = $this->pop( $at );
        if ( $this->skipping() ) {
            return;
        }
        if ( array_filter( array_column( $popped, 'excluded' ) ) ) {
            $this->flush();
        } elseif ( 1 === count( $popped ) && in_array( $name, self::INLINE_OPAQUE, true ) ) {
            $this->extend( $popped[0]['start'], $end, false );
        } elseif ( ! $inline || array_filter( array_column( $popped, 'opaque' ) ) ) {
            $this->flush();
        } elseif ( $this->run ) {
            $this->extend( $this->run[0], $end, false );
        }
    }

    private function close_implied( string $name ): void {
        if ( isset( self::IMPLIED_END[ $name ] ) ) {
            [ $closes, $limits ] = self::IMPLIED_END[ $name ];
            $limits              = array_merge( $limits, self::boundary( $name ) );
            do {
                $at = $this->find( $closes, static function ( $open ) use ( $limits ) {
                    return in_array( $open, $limits, true );
                } );
                if ( null !== $at ) {
                    $this->pop( $at );
                }
            } while ( null !== $at && 'optgroup' === $name ); // An open option, and then the group it is in.
        }
        if ( in_array( $name, self::ENDS_PARAGRAPH, true ) ) {
            $at = $this->find( [ 'p' ], static function ( $open ) {
                return ! in_array( $open, self::INLINE, true );
            } );
            if ( null !== $at ) {
                $this->pop( $at );
            }
        }
    }

    /** @return string[] Open elements that a tag of this name does not reach past. */
    private static function boundary( string $name ): array {
        if ( in_array( $name, self::TABLE_PARTS, true ) ) {
            return self::TABLE_BOUNDARY;
        }
        return 'li' === $name ? array_merge( self::BOUNDARY, [ 'ol', 'ul' ] ) : self::BOUNDARY;
    }

    /** @return int|null Stack position of the innermost of $names, looking no further than $stops allows. */
    private function find( array $names, callable $stops ): ?int {
        $any = false;
        foreach ( $names as $name ) {
            $any = $any || ! empty( $this->open[ $name ] );
        }
        if ( ! $any ) {
            return null;
        }
        for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
            if ( in_array( $this->stack[ $i ]['name'], $names, true ) ) {
                return $i;
            }
            if ( $stops( $this->stack[ $i ]['name'] ) ) {
                break;
            }
        }
        return null;
    }

    /** Close the element at $at and everything inside it. */
    private function pop( int $at ): array {
        $popped = [];
        while ( count( $this->stack ) > $at ) {
            $entry = array_pop( $this->stack );
            $this->open[ $entry['name'] ]--;
            $this->excluded -= (int) $entry['excluded'];
            $this->opaque   -= (int) $entry['opaque'];
            array_unshift( $popped, $entry );
        }
        if ( $this->foreign && empty( $this->open['svg'] ) && empty( $this->open['math'] ) ) {
            $this->foreign = ! $this->reader->read_as( 'html' );
        }
        return $popped;
    }

    private function extend( int $start, int $end, bool $has_text ): void {
        if ( ! $this->run ) {
            $this->run = [ $start, $end, $has_text ];
            return;
        }
        $this->run[1] = $end;
        $this->run[2] = $this->run[2] || $has_text;
    }

    private function flush(): void {
        if ( $this->run && $this->run[2] ) {
            $this->runs[] = [ $this->run[0], $this->run[1] ];
        }
        $this->run = null;
    }

    private function value( string $attribute ): ?string {
        $value = $this->reader->get_attribute( $attribute );
        return is_string( $value ) ? $value : null;
    }

    private function is_excluded(): bool {
        if ( 'no' === strtolower( trim( (string) $this->value( 'translate' ) ) ) ) {
            return true;
        }
        $class = $this->value( 'class' );
        if ( null !== $class && array_intersect( preg_split( '/[ \t\r\n\f]+/', $class ), $this->classes ) ) {
            return true;
        }
        return $this->ids && in_array( $this->value( 'id' ), $this->ids, true );
    }

    /** Remember the current tag so attributes can be set on it later. */
    private function tag( int $start, int $end ): void {
        if ( isset( $this->tags[ $start ] ) ) {
            return;
        }
        $src = substr( $this->html, $start, $end - $start );
        // A token that holds its content and closing tag as well: keep the opening tag only.
        if ( in_array( strtolower( $this->reader->get_tag() ), self::WHOLE, true ) && preg_match( Anchor_Translate_Segment::TOKEN, $src, $m ) ) {
            $src = $m[0];
        }
        $this->tags[ $start ] = [ 'src' => $src, 'set' => [] ];
    }

    /** Links are localised wherever they are, translated or not. */
    private function note_links( string $name, int $start, int $end ): void {
        if ( 'html' === $name && ! $this->root ) {
            $this->tag( $start, $end );
            $this->root = [ 'start' => $start, 'lang' => $this->value( 'lang' ), 'dir' => $this->value( 'dir' ) ];
        }
        if ( 'base' === $name && ! $this->based && null !== $this->value( 'href' ) ) {
            $this->based = true;
            $this->base  = WP_Http::make_absolute_url( $this->value( 'href' ), $this->base );
        }
        $attribute = [ 'a' => 'href', 'area' => 'href', 'form' => 'action' ][ $name ] ?? null;
        if ( 'input' === $name && 'hidden' === strtolower( (string) $this->value( 'type' ) ) && in_array( $this->value( 'name' ), self::RETURN_FIELDS, true )
            && preg_match( '#^(?:https?://|/(?!/))#i', (string) $this->value( 'value' ) ) ) {
            $attribute = 'value'; // A page address, not a keyword such as "refresh".
        }
        $url       = $attribute ? $this->value( $attribute ) : null;
        if ( null === $url || '' === $url || in_array( 'anchor-translate-link', preg_split( '/[ \t\r\n\f]+/', (string) $this->value( 'class' ) ), true ) ) {
            return;
        }
        // A form handler may expect a whole address where it was given one.
        $whole     = 'value' === $attribute && '/' !== $url[0];
        $localized = ( $this->localize )( $url, $whole ? '' : $this->base );
        if ( $localized !== $url ) {
            $this->tag( $start, $end );
            $this->tags[ $start ]['set'][ $attribute ] = $localized;
        }
    }

    /** The current tag's own visible text: attributes, a <title>, an option to come. */
    private function note_text( string $name, int $start, int $end ): void {
        if ( 'title' === $name ) {
            $this->note_title( $start, $end );
        }
        if ( 'option' === $name ) {
            $this->tag( $start, $end );
            $this->options[ $start ] = [ 'has_value' => null !== $this->reader->get_attribute( 'value' ), 'texts' => [], 'mixed' => false ];
        }
        // A <link> title names a feed or stylesheet; nobody reads it on the page.
        if ( 'link' === $name || in_array( $name, self::SEALED, true ) ) {
            return;
        }

        $names = [ 'title', 'placeholder', 'aria-label' ];
        if ( 'img' === $name || 'area' === $name ) {
            $names[] = 'alt';
        } elseif ( 'option' === $name || 'optgroup' === $name ) {
            $names[] = 'label'; // Shown instead of an option's text.
        } elseif ( 'input' === $name ) {
            $type = strtolower( trim( $this->value( 'type' ) ?? 'text' ) );
            if ( 'image' === $type ) {
                $names[] = 'alt';
            } elseif ( 'button' === $type || 'reset' === $type || ( 'submit' === $type && null === $this->reader->get_attribute( 'name' ) ) ) {
                $names[] = 'value'; // A named submit button sends its value with the form.
            }
        } elseif ( 'meta' === $name ) {
            $key = strtolower( $this->value( 'property' ) ?? $this->value( 'name' ) ?? '' );
            if ( in_array( $key, self::META_TEXT, true ) ) {
                $names[] = 'content';
            }
        }
        foreach ( $names as $attribute ) {
            $value = $this->value( $attribute );
            if ( null !== $value && '' !== $value ) {
                $this->tag( $start, $end );
                $this->attributes[] = [ $start, $attribute, $value ];
            }
        }
    }

    private function note_title( int $start, int $end ): void {
        $token = substr( $this->html, $start, $end - $start );
        $close = strripos( $token, '</title' );
        if ( $close && preg_match( Anchor_Translate_Segment::TOKEN, $token, $m ) ) {
            $this->titles[] = [ $start + strlen( $m[0] ), $start + $close, $this->reader->get_modifiable_text() ];
        }
    }
}
