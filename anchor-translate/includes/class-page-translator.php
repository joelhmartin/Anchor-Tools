<?php
/**
 * Anchor Translate — translate a page in place.
 *
 * The page is never re-serialised: translated text and changed tags are spliced into the original bytes by
 * offset, so everything not deliberately changed stays exactly as it was. Anything that goes wrong leaves the
 * original.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-html-reader.php';
require_once __DIR__ . '/class-page-scan.php';

class Anchor_Translate_Page_Translator {

    const RTL = [ 'ar', 'fa', 'he', 'ur' ];

    private $language;
    private $buyer;
    private $options;

    public function __construct( Anchor_Translate_Language $language, Anchor_Translate_Phrase_Buyer $buyer, array $options ) {
        $this->language = $language;
        $this->buyer    = $buyer;
        $this->options  = $options;
    }

    /**
     * @param bool $cache_only Use stored translations only; never call Google.
     * @return array{html: string, missing: int, blocked: bool}
     *         missing: pieces left in the original language. blocked: buying them was refused or failed.
     *         Missing without blocked is a normal, final state.
     */
    public function translate( string $html, string $lang, bool $cache_only ): array {
        $unchanged = [ 'html' => $html, 'missing' => 0, 'blocked' => false ];
        if ( '' === $html || ! $this->language->is_enabled( $lang ) || ! class_exists( 'Anchor_Translate_Html_Reader', false ) ) {
            return $unchanged;
        }
        try {
            return $this->rebuild( $html, $lang, $cache_only );
        } catch ( Throwable $e ) {
            if ( class_exists( 'Anchor_Schema_Logger' ) ) {
                Anchor_Schema_Logger::log( 'translate:page', [ 'error' => get_class( $e ) ] );
            }
            return [ 'missing' => 1 ] + $unchanged;
        }
    }

    /** A piece of HTML without html, head or body: a popup, a menu. */
    public function translate_fragment( string $html, string $lang, bool $cache_only ): string {
        return $this->translate( $html, $lang, $cache_only )['html'];
    }

    private function rebuild( string $html, string $lang, bool $cache_only ): array {
        $scan = $this->scan( $html, $lang );

        $segments = $this->segments( $html, $scan );
        $bought   = $segments
            ? $this->buyer->translate( $segments, $lang, $cache_only )
            : [ 'found' => [], 'missing' => [], 'blocked' => false ];

        $out = $this->splice( $html, $scan, $bought['found'], $lang );

        return [
            'html'    => '' === $out ? $html : $out,
            'missing' => count( $bought['missing'] ),
            'blocked' => $bought['blocked'],
        ];
    }

    private function scan( string $html, string $lang ): Anchor_Translate_Page_Scan {
        $classes = [];
        $ids     = [];
        foreach ( self::lines( $this->options['exclude_selectors'] ?? '' ) as $selector ) {
            if ( '.' === $selector[0] ) {
                $classes[] = substr( $selector, 1 );
            } elseif ( '#' === $selector[0] ) {
                $ids[] = substr( $selector, 1 );
            }
        }

        $seen     = [];
        $localize = function ( string $url, string $base ) use ( $lang, &$seen ) {
            return $seen[ $base ][ $url ] ?? ( $seen[ $base ][ $url ] = $this->language->localize_url( $url, $lang, $base ) );
        };
        return new Anchor_Translate_Page_Scan( $html, $classes, $ids, $localize, self::page_url() );
    }

    /** The URL of the page being rendered, its language prefix already removed. */
    private static function page_url(): string {
        $home = wp_parse_url( home_url( '/' ) );
        $uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
        if ( '/' !== substr( $uri, 0, 1 ) || '/' === substr( $uri, 1, 1 ) ) {
            return home_url( '/' );
        }
        return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
    }

    /** @return Anchor_Translate_Segment[] Keyed by kind and position, so one provider call covers the page. */
    private function segments( string $html, Anchor_Translate_Page_Scan $scan ): array {
        $preserve = self::lines( $this->options['preserve_phrases'] ?? '' );
        // Menus, buttons and labels repeat: read each distinct string once.
        $made  = [];
        $plain = static function ( string $text ) use ( &$made, $preserve ) {
            return $made[ $text ] ?? ( $made[ $text ] = Anchor_Translate_Segment::plain( $text, $preserve ) );
        };

        $segments = [];
        foreach ( $scan->runs as $i => [ $start, $end ] ) {
            $segments[ 'run' . $i ] = Anchor_Translate_Segment::encode( substr( $html, $start, $end - $start ), $preserve );
        }
        foreach ( $scan->attributes as $i => [ , , $value ] ) {
            $segments[ 'attribute' . $i ] = $plain( $value );
        }
        foreach ( $scan->titles as $i => [ , , $text ] ) {
            $segments[ 'title' . $i ] = $plain( $text );
        }
        foreach ( $scan->options as $start => $option ) {
            if ( 1 === count( $option['texts'] ) && ! $option['mixed'] ) {
                $segments[ 'option' . $start ] = $plain( $option['texts'][0][2] );
            }
        }
        return $segments;
    }

    /** Put translations and changed tags into the original bytes. */
    private function splice( string $html, Anchor_Translate_Page_Scan $scan, array $found, string $lang ): string {
        $tags = $scan->tags;
        foreach ( $scan->attributes as $i => [ $start, $name, $value ] ) {
            if ( isset( $found[ 'attribute' . $i ] ) && $found[ 'attribute' . $i ] !== $value ) {
                $tags[ $start ]['set'][ $name ] = $found[ 'attribute' . $i ];
            }
        }
        if ( $scan->root ) {
            $tags[ $scan->root['start'] ]['set'] += self::root_attributes( $scan->root, $lang );
        }

        $texts = [];
        foreach ( $scan->titles as $i => [ $start, $end, $text ] ) {
            if ( isset( $found[ 'title' . $i ] ) && $found[ 'title' . $i ] !== $text ) {
                $texts[] = [ $start, $end, self::escape( $found[ 'title' . $i ] ) ];
            }
        }
        $options = [];
        foreach ( $scan->options as $start => $option ) {
            $key = 'option' . $start;
            if ( ! isset( $found[ $key ] ) || $found[ $key ] === $option['texts'][0][2] ) {
                continue;
            }
            // Without a value attribute the text is what the form sends, so pin the original first.
            if ( ! $option['has_value'] ) {
                $tags[ $start ]['set']['value'] = trim( preg_replace( '/[\t\n\f\r ]+/', ' ', $option['texts'][0][2] ), ' ' );
            }
            $options[ $start ] = [ $option['texts'][0][0], $option['texts'][0][1], self::escape( $found[ $key ] ) ];
        }

        $edits = [];
        foreach ( $tags as $start => $tag ) {
            if ( ! $tag['set'] ) {
                continue;
            }
            $new = self::set_on_tag( $tag['src'], $tag['set'] );
            if ( null === $new ) {
                // One of them cannot be written faithfully: apply the others one by one.
                $new = $tag['src'];
                foreach ( $tag['set'] as $name => $value ) {
                    $changed = self::set_on_tag( $new, [ $name => $value ] );
                    if ( null !== $changed ) {
                        $new = $changed;
                    } elseif ( 'value' === $name ) {
                        unset( $options[ $start ] );
                    }
                }
            }
            if ( $new !== $tag['src'] ) {
                $edits[ $start ] = [ $start, $start + strlen( $tag['src'] ), $new, $tag['src'] ];
            }
        }
        ksort( $edits );

        return self::join( $html, array_merge( $texts, array_values( $options ), self::sentences( $html, $scan->runs, $found, $edits ), array_values( $edits ) ) );
    }

    /**
     * A translated sentence carries the original tags, so changed tags inside it are swapped in the result
     * and dropped from $edits.
     */
    private static function sentences( string $html, array $runs, array $found, array &$edits ): array {
        $out     = [];
        $starts  = array_keys( $edits );
        $pointer = 0;
        foreach ( $runs as $i => [ $start, $end ] ) {
            $source = substr( $html, $start, $end - $start );
            // Keep the page's own spelling (entities and all) when nothing was actually changed.
            if ( ! isset( $found[ 'run' . $i ] ) || self::decoded( $found[ 'run' . $i ] ) === self::decoded( $source ) ) {
                continue;
            }
            while ( $pointer < count( $starts ) && $starts[ $pointer ] < $start ) {
                $pointer++;
            }
            $swaps = [];
            for ( ; $pointer < count( $starts ) && $starts[ $pointer ] < $end; $pointer++ ) {
                $edit                = $edits[ $starts[ $pointer ] ];
                $swaps[ $edit[3] ] = $edit[2];
                unset( $edits[ $starts[ $pointer ] ] );
            }
            if ( $swaps ) {
                // Comments map to themselves, so a tag written inside one is not swapped.
                preg_match_all( '/<!--.*?-->/s', $source, $comments );
                $swaps += array_combine( $comments[0], $comments[0] );
            }
            $out[] = [ $start, $end, $swaps ? strtr( $found[ 'run' . $i ], $swaps ) : $found[ 'run' . $i ] ];
        }
        return $out;
    }

    /** @param array $changes [ start, end, replacement ], not overlapping. */
    private static function join( string $html, array $changes ): string {
        usort( $changes, static function ( $a, $b ) {
            return $a[0] <=> $b[0];
        } );
        $parts = [];
        $at    = 0;
        foreach ( $changes as [ $start, $end, $text ] ) {
            if ( $start < $at ) {
                throw new UnexpectedValueException( 'Overlapping changes.' );
            }
            $parts[] = substr( $html, $at, $start - $at );
            $parts[] = $text;
            $at      = $end;
        }
        $parts[] = (string) substr( $html, $at );
        return implode( '', $parts );
    }

    private static function root_attributes( array $root, string $lang ): array {
        $set = [];
        if ( $root['lang'] !== $lang ) {
            $set['lang'] = $lang;
        }
        $rtl = in_array( strtolower( strtok( $lang, '-_' ) ), self::RTL, true );
        $dir = is_string( $root['dir'] ) ? strtolower( $root['dir'] ) : '';
        if ( $rtl && 'rtl' !== $dir ) {
            $set['dir'] = 'rtl';
        } elseif ( ! $rtl && 'rtl' === $dir ) {
            $set['dir'] = 'ltr';
        }
        return $set;
    }

    /**
     * One opening tag with attributes set through WordPress's own API.
     *
     * @return string|null Null when the tag would not read back with exactly those values (WordPress drops
     *         characters from some URLs, for instance): better the original than a mangled one.
     */
    private static function set_on_tag( string $tag, array $set ): ?string {
        // Elements the reader takes whole need their closing tag to be read at all.
        $closer = preg_match( '/^<(' . implode( '|', Anchor_Translate_Page_Scan::WHOLE ) . ')(?=[\s\/>])/i', $tag, $m ) ? '</' . $m[1] . '>' : '';

        $processor = new WP_HTML_Tag_Processor( $tag . $closer );
        if ( ! $processor->next_tag() ) {
            return null;
        }
        foreach ( $set as $name => $value ) {
            if ( ! $processor->set_attribute( $name, $value ) ) {
                return null;
            }
        }
        $out   = $processor->get_updated_html();
        $check = new WP_HTML_Tag_Processor( $out );
        if ( ! $check->next_tag() ) {
            return null;
        }
        foreach ( $set as $name => $value ) {
            $read = $check->get_attribute( $name );
            // A space in a URL comes back encoded, which means the same.
            if ( $read !== $value && ! ( ( 'href' === $name || 'action' === $name ) && $read === str_replace( ' ', '%20', $value ) ) ) {
                return null;
            }
        }
        return '' === $closer ? $out : substr( $out, 0, -strlen( $closer ) );
    }

    private static function decoded( string $html ): string {
        return class_exists( 'WP_HTML_Decoder' )
            ? WP_HTML_Decoder::decode_text_node( $html )
            : html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    private static function escape( string $text ): string {
        return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }

    private static function lines( $value ): array {
        return is_string( $value ) ? array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', $value ) ), 'strlen' ) ) : [];
    }
}
