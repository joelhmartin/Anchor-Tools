<?php
/**
 * Anchor Translate — the elements open at one point of a page, closed the way a browser closes them.
 *
 * Follows the tree construction rules of the HTML standard, so that excluded content neither leaks out through a stray
 * closing tag nor swallows the rest of the page. Where those rules are only approximated, an element stays open longer:
 * English left on the page is acceptable, excluded text that is sent is not.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Open_Elements {

    /** The standard's "special" elements that can be open: no closing tag of an ordinary element reaches past one. */
    const SPECIAL = [ 'address', 'annotation-xml', 'applet', 'article', 'aside', 'blockquote', 'button', 'caption', 'center', 'colgroup', 'dd', 'desc', 'details', 'dir', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'foreignobject', 'form', 'frameset', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'header', 'hgroup', 'li', 'listing', 'main', 'marquee', 'menu', 'mi', 'mn', 'mo', 'ms', 'mtext', 'nav', 'noscript', 'object', 'ol', 'p', 'plaintext', 'pre', 'search', 'section', 'select', 'summary', 'table', 'tbody', 'td', 'template', 'tfoot', 'th', 'thead', 'title', 'tr', 'ul' ];

    /** Closed by their own tag from inside anything but a SCOPE element. */
    const BLOCKS = [ 'address', 'applet', 'article', 'aside', 'blockquote', 'button', 'center', 'dd', 'details', 'dialog', 'dir', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'header', 'hgroup', 'li', 'listing', 'main', 'marquee', 'menu', 'nav', 'object', 'ol', 'p', 'pre', 'search', 'section', 'select', 'summary', 'template', 'ul' ];

    /** A noscript is one here too: with JavaScript on, a browser reads its content as plain text. */
    const SCOPE       = [ 'annotation-xml', 'applet', 'caption', 'desc', 'foreignobject', 'marquee', 'mi', 'mn', 'mo', 'ms', 'mtext', 'noscript', 'object', 'select', 'table', 'td', 'template', 'th', 'title' ];
    /** Older browsers ignore a paragraph in a select, so there it may not end an option. */
    const PARAGRAPH_SCOPE = [ ...self::SCOPE, 'button', 'optgroup', 'option' ];
    const TABLE_SCOPE = [ 'noscript', 'table', 'template' ];
    const TABLE_PARTS = [ 'caption', 'col', 'colgroup', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr' ];

    /** Left open, these continue in whatever follows, until their own closing tag or the end of a MARKER element. */
    const FORMATTING = [ 'a', 'b', 'big', 'code', 'em', 'font', 'i', 'nobr', 's', 'small', 'strike', 'strong', 'tt', 'u' ];
    const MARKERS    = [ 'applet', 'caption', 'marquee', 'object', 'td', 'template', 'th' ];

    /** Between a table and one of these, only the table's own parts count. */
    const CELLS = [ 'caption', 'noscript', 'td', 'template', 'th' ];

    const HEADINGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

    /** Need no closing tag of their own before a closing tag further out. */
    const IMPLIED_END = [ 'dd', 'dt', 'li', 'optgroup', 'option', 'p', 'rb', 'rp', 'rt', 'rtc' ];

    /** Opening one of these ends an open paragraph. */
    const ENDS_PARAGRAPH = [ 'address', 'article', 'aside', 'blockquote', 'center', 'dd', 'details', 'dialog', 'dir', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'li', 'listing', 'main', 'menu', 'nav', 'ol', 'p', 'plaintext', 'pre', 'search', 'section', 'summary', 'table', 'ul', 'xmp' ];

    /** What may be in a head; anything else ends it. */
    const IN_HEAD = [ 'base', 'basefont', 'bgsound', 'link', 'meta', 'noframes', 'noscript', 'script', 'style', 'template', 'title' ];

    /** HTML that ends the SVG or MathML it is found in, and the elements in those that may hold HTML. */
    const ENDS_FOREIGN = [ 'b', 'big', 'blockquote', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'embed', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing', 'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var' ];
    const HOLDS_HTML   = [ 'annotation-xml', 'desc', 'foreignobject', 'mi', 'mn', 'mo', 'ms', 'mtext', 'title' ];

    /** @var array Open elements: [ name, excluded, opaque, start, foreign ]. A name is '' once its closing tag was read. */
    private $stack = [];
    /** @var array name => how many are open. */
    private $open = [];
    /** @var array name => [ marker, depth, excluded ][]: formatting elements left open by what was around them. */
    private $left_open = [];
    /** @var bool Whether a form was opened and not yet closed by its tag. Till then a browser ignores other forms. */
    private $in_form  = false;
    /** @var int|null How many tables were open at an excluded form straight inside one. See make_room(). */
    private $form_in_table = null;
    private $excluded = 0;
    private $opaque   = 0;

    public function skipping(): bool {
        return $this->excluded > 0 || $this->opaque > 0;
    }

    public function in_excluded(): bool {
        return $this->excluded > 0;
    }

    public function in_opaque(): bool {
        return $this->opaque > 0;
    }

    public function has( string $name ): bool {
        return ! empty( $this->open[ $name ] );
    }

    public function top(): ?array {
        return $this->stack ? $this->stack[ count( $this->stack ) - 1 ] : null;
    }

    /** @return iterable Innermost first. */
    public function innermost_first(): iterable {
        for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
            yield $this->stack[ $i ];
        }
    }

    /** The whole page from here on: nothing closes a body. */
    public function exclude_the_rest(): void {
        $this->excluded++;
    }

    /**
     * Close what an opening tag of this name ends by implication.
     *
     * @return string|null The name to open the element under, or null when it does not stay open. A tag that a browser
     *         ignores gets a name of its own if it is excluded: the owner still asked for what follows to be left alone.
     */
    public function make_room( string $name, bool $excluded ): ?string {
        $top = $this->top();
        if ( $top && $top['foreign'] && ! in_array( $top['name'], self::HOLDS_HTML, true ) ) {
            if ( ! in_array( $name, self::ENDS_FOREIGN, true ) ) {
                return $name;
            }
            while ( ( $top = $this->top() ) && $top['foreign'] && ! in_array( $top['name'], self::HOLDS_HTML, true ) ) {
                $this->pop( count( $this->stack ) - 1 );
            }
        }
        if ( $top && 'head' === $top['name'] && ! in_array( $name, self::IN_HEAD, true ) ) {
            $this->pop( count( $this->stack ) - 1 );
        }
        if ( in_array( $name, self::TABLE_PARTS, true ) ) {
            return $this->make_room_in_table( $name, $excluded );
        }
        if ( 'form' === $name && ! $this->has( 'template' ) ) {
            if ( $this->in_form ) {
                return $excluded ? 'ignored-form' : null;
            }
            $this->in_form = true;
            if ( null !== $this->find( [ 'table' ], self::CELLS ) ) {
                // Straight inside a table a form stays empty. Its rows were meant all the same: up to its closing tag,
                // or the end of the table.
                if ( $excluded ) {
                    $this->form_in_table = $this->open['table'];
                    $this->excluded++;
                }
                return null;
            }
        }

        if ( 'li' === $name ) {
            $this->end_item( [ 'li' ] );
        } elseif ( 'dt' === $name || 'dd' === $name ) {
            $this->end_item( [ 'dd', 'dt' ] );
        } elseif ( 'option' === $name || 'optgroup' === $name ) {
            $this->pop_from_top( 'optgroup' === $name && $this->has( 'select' ) ? [ 'optgroup', 'option' ] : [ 'option' ] );
        } elseif ( in_array( $name, [ 'rb', 'rp', 'rt', 'rtc' ], true ) && null !== $this->find( [ 'ruby' ], self::SCOPE ) ) {
            $this->pop_from_top( 'rp' === $name || 'rt' === $name ? array_diff( self::IMPLIED_END, [ 'rtc' ] ) : self::IMPLIED_END );
        }
        if ( in_array( $name, self::ENDS_PARAGRAPH, true ) ) {
            $this->pop_found( [ 'p' ], self::PARAGRAPH_SCOPE );
        }
        if ( in_array( $name, self::HEADINGS, true ) && $this->top_is( self::HEADINGS ) ) {
            $this->pop( count( $this->stack ) - 1 );
        } elseif ( 'button' === $name ) {
            $this->pop_found( [ 'button' ], self::SCOPE );
        } elseif ( 'a' === $name || 'nobr' === $name ) {
            $this->close_formatting( $name );
        } elseif ( 'table' === $name ) {
            // Straight inside a table, not in a cell of it, the second one takes its place.
            $this->pop_found( [ 'table' ], self::CELLS );
        } elseif ( in_array( $name, [ 'input', 'keygen', 'select', 'textarea' ], true )
            && null !== $this->pop_found( [ 'select' ], array_diff( self::SCOPE, [ 'select' ] ) ) && 'select' === $name ) {
            return null;
        }
        return $name;
    }

    public function open( string $name, bool $excluded, bool $opaque, int $start ): void {
        $top           = $this->top();
        $foreign       = 'svg' === $name || 'math' === $name || ( $top && $top['foreign'] && ! in_array( $top['name'], self::HOLDS_HTML, true ) );
        $this->stack[] = compact( 'name', 'excluded', 'opaque', 'start', 'foreign' );
        $this->open[ $name ] = ( $this->open[ $name ] ?? 0 ) + 1;
        $this->excluded     += (int) $excluded;
        $this->opaque       += (int) $opaque;
    }

    /** @return array[]|null What a closing tag of this name closes, outermost first; null when it closes nothing. */
    public function close( string $name ): ?array {
        // In SVG and MathML any element of that name, up to the HTML around it.
        for ( $i = count( $this->stack ) - 1; $i >= 0 && $this->stack[ $i ]['foreign']; $i-- ) {
            if ( $name === $this->stack[ $i ]['name'] ) {
                return $this->pop( $i );
            }
        }
        if ( in_array( $name, self::TABLE_PARTS, true ) || 'table' === $name ) {
            if ( 'table' === $name || $this->in_table() ) {
                return $this->pop_found( [ $name ], self::TABLE_SCOPE );
            }
            return $this->close_ordinary( 'ignored-' . $name );
        }
        if ( 'form' === $name ) {
            return $this->close_form();
        }
        if ( in_array( $name, self::FORMATTING, true ) ) {
            return $this->close_formatting( $name );
        }
        if ( 'noscript' === $name ) {
            return $this->pop_found( [ $name ], [] );
        }
        if ( in_array( $name, self::HEADINGS, true ) ) {
            return $this->pop_found( self::HEADINGS, self::SCOPE );
        }
        if ( in_array( $name, self::BLOCKS, true ) ) {
            return $this->pop_found( [ $name ], 'p' === $name ? self::PARAGRAPH_SCOPE : array_merge( self::SCOPE, 'li' === $name ? [ 'ol', 'ul' ] : [] ) );
        }
        return $this->close_ordinary( $name );
    }

    private function close_ordinary( string $name ): ?array {
        return $this->pop_found( [ $name ], self::SPECIAL );
    }

    /** Only the form itself ends; what was opened in it and is still open stays open. */
    private function close_form(): ?array {
        $at = $this->in_form || $this->has( 'template' ) ? $this->find( [ 'form' ], self::SCOPE ) : null;

        $this->in_form = false;
        $this->end_form_in_table();
        if ( null === $at ) {
            return $this->close_ordinary( 'ignored-form' );
        }
        $this->pop_from_top( self::IMPLIED_END, $at + 1 );
        if ( count( $this->stack ) === $at + 1 && $this->top_is( [ 'form' ] ) ) {
            return $this->pop( $at );
        }
        $this->forget( $at );
        return null;
    }

    private function end_form_in_table(): void {
        if ( null !== $this->form_in_table ) {
            $this->form_in_table = null;
            $this->excluded--;
        }
    }

    /** Whether the innermost element is one of these. It is not when formatting left open continues inside it. */
    private function top_is( array $names ): bool {
        return $this->stack && in_array( $this->top()['name'], $names, true ) && ! $this->is_formatting_left_open();
    }

    private function is_formatting_left_open(): bool {
        $marker = $this->left_open ? $this->innermost( self::MARKERS ) : -1;
        foreach ( $this->left_open as $entries ) {
            if ( $entries && end( $entries )['marker'] === $marker ) {
                return true;
            }
        }
        return false;
    }

    /** The standard's "adoption agency", as far as it matters for what comes after the closing tag. */
    private function close_formatting( string $name ): ?array {
        $at   = $this->find( [ $name ], self::SCOPE );
        $left = empty( $this->left_open[ $name ] ) ? null : end( $this->left_open[ $name ] );
        if ( $left && $left['depth'] > $this->innermost( self::SCOPE ) && ( null === $at || $at < $left['depth'] ) ) {
            array_pop( $this->left_open[ $name ] );
            $this->excluded -= (int) $left['excluded'];
            $this->drop_forgotten();
            return null;
        }
        if ( null === $at ) {
            return null;
        }
        for ( $i = $at + 1; $i < count( $this->stack ); $i++ ) {
            if ( in_array( $this->stack[ $i ]['name'], self::SPECIAL, true ) ) {
                $this->forget( $at );
                return null;
            }
        }
        return $this->pop( $at );
    }

    /** A new list item or term ends the one before, if only plain blocks are in between. */
    private function end_item( array $names ): void {
        $this->pop_found( $names, array_diff( self::SPECIAL, [ 'address', 'div', 'p' ] ) );
    }

    private function make_room_in_table( string $name, bool $excluded ): ?string {
        if ( ! $this->in_table() ) {
            return $excluded ? 'ignored-' . $name : null;
        }
        $inside = self::TABLE_SCOPE;
        if ( 'tr' === $name || 'td' === $name || 'th' === $name ) {
            $inside = array_merge( $inside, [ 'tbody', 'tfoot', 'thead' ], 'tr' === $name ? [] : [ 'tr' ] );
        }
        for ( $i = count( $this->stack ) - 1; ! in_array( $this->stack[ $i ]['name'], $inside, true ); ) {
            $i--;
        }
        if ( isset( $this->stack[ $i + 1 ] ) ) {
            $this->pop( $i + 1, false );
        }
        return $name;
    }

    private function in_table(): bool {
        return null !== $this->find( [ 'table', 'template' ], [ 'noscript' ] );
    }

    /** @return int Stack position of the innermost of $names, or -1. */
    private function innermost( array $names ): int {
        for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
            if ( in_array( $this->stack[ $i ]['name'], $names, true ) ) {
                return $i;
            }
        }
        return -1;
    }

    /** @return int|null Stack position of the innermost of $names, looking no further than the first of $stops. */
    private function find( array $names, array $stops ): ?int {
        $any = false;
        foreach ( $names as $name ) {
            $any = $any || $this->has( $name );
        }
        for ( $i = $any ? count( $this->stack ) - 1 : -1; $i >= 0; $i-- ) {
            if ( ! $this->stack[ $i ]['foreign'] && in_array( $this->stack[ $i ]['name'], $names, true ) ) {
                return $i;
            }
            if ( in_array( $this->stack[ $i ]['name'], $stops, true ) ) {
                break;
            }
        }
        return null;
    }

    private function pop_found( array $names, array $stops ): ?array {
        $at = $this->find( $names, $stops );
        return null === $at ? null : $this->pop( $at );
    }

    private function pop_from_top( array $names, int $down_to = 0 ): void {
        while ( count( $this->stack ) > $down_to && $this->top_is( $names ) ) {
            $this->pop( count( $this->stack ) - 1 );
        }
    }

    /** Its closing tag was read, but elements inside it are still open: it goes when they have gone. */
    private function forget( int $at ): void {
        $this->open[ $this->stack[ $at ]['name'] ]--;
        $this->opaque -= (int) $this->stack[ $at ]['opaque'];

        $this->stack[ $at ]['name']   = '';
        $this->stack[ $at ]['opaque'] = false;
    }

    /**
     * Close the element at $at and everything inside it.
     *
     * @param bool $closed Whether the element at $at is itself what ends here, rather than one more left open.
     */
    private function pop( int $at, bool $closed = true ): array {
        $popped = array_splice( $this->stack, $at );
        $marked = false;
        $left   = [];
        foreach ( $popped as $i => $entry ) {
            if ( '' !== $entry['name'] ) {
                $this->open[ $entry['name'] ]--;
            }
            $this->excluded -= (int) $entry['excluded'];
            $this->opaque   -= (int) $entry['opaque'];
            $marked          = $marked || in_array( $entry['name'], self::MARKERS, true );
            if ( ! $marked && ( $i || ! $closed ) && ! $entry['foreign'] && in_array( $entry['name'], self::FORMATTING, true ) ) {
                $left[] = $entry;
            }
        }
        if ( null !== $this->form_in_table && ( $this->open['table'] ?? 0 ) < $this->form_in_table ) {
            $this->end_form_in_table();
        }
        if ( $marked ) {
            foreach ( $this->left_open as $name => $entries ) {
                while ( $entries && end( $entries )['marker'] >= $at ) {
                    $this->excluded -= (int) array_pop( $entries )['excluded'];
                }
                $this->left_open[ $name ] = $entries;
            }
        }
        if ( $left ) {
            $marker = $this->innermost( self::MARKERS );
            foreach ( $left as $entry ) {
                $this->left_open[ $entry['name'] ][] = [ 'marker' => $marker, 'depth' => $at, 'excluded' => $entry['excluded'] ];
                $this->excluded                     += (int) $entry['excluded'];
            }
        }
        $this->drop_forgotten();
        return $popped;
    }

    private function drop_forgotten(): void {
        while ( $this->top_is( [ '' ] ) ) {
            $this->excluded -= (int) array_pop( $this->stack )['excluded'];
        }
    }
}
