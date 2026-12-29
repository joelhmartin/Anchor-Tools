<?php
/**
 * Anchor Translate — translate a page in place.
 *
 * The page is never re-serialised: translated text and changed tags are spliced into the original bytes by
 * offset, so everything not deliberately changed stays exactly as it was. Anything that goes wrong leaves the
 * original.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-request.php';
require_once __DIR__ . '/class-html-reader.php';
require_once __DIR__ . '/class-page-scan.php';
require_once __DIR__ . '/class-memory.php';
require_once __DIR__ . '/class-snippets.php';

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
     * @param Anchor_Translate_Snippets|null $snippets HTML inside the page's scripts to translate with it. It is bought
     *         after the page's own text and has no part in stored_share: it shows only when someone opens it.
     * @return array{html: string, missing: int, total: int, stored_share: float, blocked: bool, failed: bool, too_large?: bool}
     *         total: pieces with something to translate. missing: those left in the original language.
     *         stored_share: how much of the page's text is translated, 0 to 1, by characters of the original. Counting
     *         pieces would let a long menu outvote the article.
     *         blocked: buying them was refused or failed. Missing without blocked is a normal, final state.
     *         failed: something broke, or the page is too large for the memory there is: it is as it came.
     */
    public function translate( string $html, string $lang, bool $cache_only, ?Anchor_Translate_Snippets $snippets = null ): array {
        $unchanged = [ 'html' => $html, 'missing' => 0, 'total' => 0, 'stored_share' => 1.0, 'blocked' => false, 'failed' => false ];
        if ( '' === $html || ! $this->language->is_enabled( $lang ) || ! class_exists( 'Anchor_Translate_Html_Reader', false ) ) {
            return $unchanged;
        }
        try {
            wp_raise_memory_limit( 'anchor_translate' ); // Filter: anchor_translate_memory_limit.
            if ( ! Anchor_Translate_Memory::fits( $html ) ) {
                throw new Anchor_Translate_Too_Large( 'Not enough memory to translate this page.' );
            }
            if ( $snippets ) {
                $snippets->exclude( $this->excluded()[0] );
            }
            if ( $snippets && ! Anchor_Translate_Memory::fits( $html, $snippets->all() ) ) {
                $snippets = null; // The page can still be done without them.
            }
            return Anchor_Translate_Memory::guard( $html, function () use ( $html, $lang, $cache_only, $snippets ) {
                $page = $this->rebuild( $html, $lang, $cache_only, $snippets );
                Anchor_Translate_Memory::check( 4 * strlen( $page['html'] ) ); // Its head is still to be adapted, and then it is sent.
                return $page;
            } );
        } catch ( Throwable $e ) {
            if ( class_exists( 'Anchor_Schema_Logger' ) ) {
                Anchor_Schema_Logger::log( 'translate:page', [ 'error' => get_class( $e ), 'bytes' => strlen( $html ) ] );
            }
            return [ 'missing' => 1, 'total' => 1, 'failed' => true, 'too_large' => $e instanceof Anchor_Translate_Too_Large ] + $unchanged;
        }
    }

    /** A piece of HTML without html, head or body. (Popups and menus go with their page: see translate().) */
    public function translate_fragment( string $html, string $lang, bool $cache_only ): string {
        return $this->translate( $html, $lang, $cache_only )['html'];
    }

    private function rebuild( string $html, string $lang, bool $cache_only, ?Anchor_Translate_Snippets $snippets ): array {
        $scan = $this->scan( $html, $lang );

        [ $own, $marks ] = $this->segments( $html, $scan );
        $places   = $snippets ? $snippets->find( $html, $scan->scripts ) : [];
        $pieces   = $places ? $this->read_snippets( $snippets, array_column( $places, 2, 2 ), $lang ) : [];
        $others   = [];
        foreach ( $pieces as $id => $piece ) {
            foreach ( $piece['segments'] as $key => $segment ) {
                $others[ $id . ':' . $key ] = $segment;
            }
        }
        $bought = $own || $others
            ? $this->buyer->translate( $own, $lang, $cache_only, $others )
            : [ 'found' => [], 'missing' => [], 'blocked' => false ];

        $missing = self::characters( $own, $bought['missing'] );
        $all     = $missing + self::characters( $own, array_keys( $bought['found'] ) );

        $out = $this->splice( $html, $scan, $bought['found'], $marks, $lang, $this->rewrite_snippets( $pieces, $places, $bought['found'], $lang ) );

        return [
            'html'    => '' === $out ? $html : $out,
            'missing' => count( $bought['missing'] ),
            'total'   => count( $bought['missing'] ) + count( $bought['found'] ),
            'stored_share' => $all ? 1 - $missing / $all : 1.0,
            'blocked' => $bought['blocked'],
            'failed'  => false,
        ];
    }

    /**
     * @param array $ids Keys: the ones on this page.
     * @return array id => [ html, scan, segments, marks ]. One that cannot be read is left out: it stays as it is.
     */
    private function read_snippets( Anchor_Translate_Snippets $snippets, array $ids, string $lang ): array {
        $pieces = [];
        foreach ( array_intersect_key( $snippets->all(), $ids ) as $id => $html ) {
            try {
                $scan                 = $this->scan( $html, $lang );
                [ $segments, $marks ] = $snippets->is_excluded( $id ) ? [ [], [] ] : $this->segments( $html, $scan ); // Links in excluded parts still keep the language.
                $pieces[ $id ]        = compact( 'html', 'scan', 'segments', 'marks' );
            } catch ( Anchor_Translate_Too_Large $e ) {
                throw $e;
            } catch ( Throwable $e ) {
                continue;
            }
        }
        return $pieces;
    }

    /** @return array [ start, end, new JSON string ] for each place in the page that carries a snippet. */
    private function rewrite_snippets( array $pieces, array $places, array $found, string $lang ): array {
        $json = [];
        foreach ( $pieces as $id => $piece ) {
            $own = [];
            foreach ( $piece['segments'] as $key => $segment ) {
                if ( isset( $found[ $id . ':' . $key ] ) ) {
                    $own[ $key ] = $found[ $id . ':' . $key ];
                }
            }
            try {
                $out = $this->splice( $piece['html'], $piece['scan'], $own, $piece['marks'], $lang );
            } catch ( Anchor_Translate_Too_Large $e ) {
                throw $e;
            } catch ( Throwable $e ) {
                continue;
            }
            if ( '' !== $out && $out !== $piece['html'] ) {
                $json[ $id ] = Anchor_Translate_Snippets::encode( $out );
            }
        }
        $changes = [];
        foreach ( $places as [ $start, $end, $id ] ) {
            if ( isset( $json[ $id ] ) ) {
                $changes[] = [ $start, $end, $json[ $id ] ];
            }
        }
        return $changes;
    }

    /** @param Anchor_Translate_Segment[] $segments */
    private static function characters( array $segments, array $keys ): int {
        $sum = 0;
        foreach ( $keys as $key ) {
            $sum += isset( $segments[ $key ] ) ? $segments[ $key ]->characters() : 0;
        }
        return $sum;
    }

    /** @return array [ class names, ids ] the owner excluded. */
    private function excluded(): array {
        $classes = [];
        $ids     = [ 'wpadminbar' ]; // Staff tools, in the language staff use.
        foreach ( self::lines( $this->options['exclude_selectors'] ?? '' ) as $selector ) {
            if ( '.' === $selector[0] ) {
                $classes[] = substr( $selector, 1 );
            } elseif ( '#' === $selector[0] ) {
                $ids[] = substr( $selector, 1 );
            }
        }
        return [ $classes, $ids ];
    }

    private function scan( string $html, string $lang ): Anchor_Translate_Page_Scan {
        [ $classes, $ids ] = $this->excluded();

        $seen     = [];
        $localize = function ( string $url, string $base ) use ( $lang, &$seen ) {
            return $seen[ $base ][ $url ] ?? ( $seen[ $base ][ $url ] = $this->language->localize_url( $url, $lang, $base ) );
        };
        return new Anchor_Translate_Page_Scan( $html, $classes, $ids, $localize, Anchor_Translate_Request::url() );
    }

    /**
     * @return array [ segments, marks ]. Segments are keyed by kind and position, so one provider call covers
     *         the page. Marks: run number => [ marked tag => [ offset, tag as the page has it ] ].
     */
    private function segments( string $html, Anchor_Translate_Page_Scan $scan ): array {
        $preserve = self::lines( $this->options['preserve_phrases'] ?? '' );
        // Menus, buttons and labels repeat: read each distinct string once.
        $made  = [];
        $plain = static function ( string $text ) use ( &$made, $preserve ) {
            return $made[ $text ] ?? ( $made[ $text ] = Anchor_Translate_Segment::plain( $text, $preserve ) );
        };

        $segments = [];
        $marks    = [];
        foreach ( self::mark( $html, $scan ) as $i => [ $source, $marked ] ) {
            Anchor_Translate_Memory::check();
            $segments[ 'run' . $i ] = Anchor_Translate_Segment::encode( $source, $preserve );
            $marks[ $i ]            = $marked;
        }
        foreach ( $scan->attributes as $i => [ , , $value ] ) {
            Anchor_Translate_Memory::check();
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
        return [ $segments, $marks ];
    }

    /**
     * Each sentence's source, with every tag that may be changed made unique by a throwaway attribute. The
     * translation carries the mark wherever it moves the tag, so the tag can be swapped without touching the
     * same bytes elsewhere (in another attribute, inside <code>). Attributes are not sent, so nothing about
     * what is bought changes.
     *
     * @return iterable run number => [ marked source, [ marked tag => [ offset, original tag ] ] ]
     */
    private static function mark( string $html, Anchor_Translate_Page_Scan $scan ): iterable {
        $name    = ' data-at' . bin2hex( random_bytes( 6 ) ) . '="';
        $offsets = array_keys( $scan->tags );
        sort( $offsets );

        $next = 0;
        foreach ( $scan->runs as $i => [ $start, $end ] ) {
            while ( $next < count( $offsets ) && $offsets[ $next ] < $start ) {
                $next++;
            }
            $source = '';
            $marked = [];
            $at     = $start;
            for ( ; $next < count( $offsets ) && $offsets[ $next ] < $end; $next++ ) {
                $offset = $offsets[ $next ];
                $tag    = $scan->tags[ $offset ]['src'];
                $split  = 1 + strcspn( $tag, " \t\r\n\f/>", 1 );
                $mark   = substr( $tag, 0, $split ) . $name . $offset . '"' . substr( $tag, $split );

                $source        .= substr( $html, $at, $offset - $at ) . $mark;
                $marked[ $mark ] = [ $offset, $tag ];
                $at              = $offset + strlen( $tag );
            }
            yield $i => [ $source . substr( $html, $at, $end - $at ), $marked ];
        }
    }

    /**
     * Put translations and changed tags into the original bytes.
     *
     * @param array $more Further changes, none of them inside a sentence or a tag: [ start, end, replacement ].
     */
    private function splice( string $html, Anchor_Translate_Page_Scan $scan, array $found, array $marks, string $lang, array $more = [] ): string {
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
            Anchor_Translate_Memory::check();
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
                $edits[ $start ] = [ $start, $start + strlen( $tag['src'] ), $new ];
            }
        }

        $sentences = self::sentences( $html, $scan->runs, $found, $marks, $edits );
        return self::join( $html, array_merge( $texts, array_values( $options ), $sentences, array_values( $edits ), $more ) );
    }

    /**
     * A translated sentence carries the marked tags, so changed tags inside it are written into the result and
     * dropped from $edits.
     */
    private static function sentences( string $html, array $runs, array $found, array $marks, array &$edits ): array {
        $out = [];
        foreach ( $runs as $i => [ $start, $end ] ) {
            Anchor_Translate_Memory::check();
            if ( ! isset( $found[ 'run' . $i ] ) ) {
                continue;
            }
            $unmarked = [];
            $changed  = [];
            foreach ( $marks[ $i ] as $mark => [ $offset, $tag ] ) {
                $unmarked[ $mark ] = $tag;
                $changed[ $mark ]  = isset( $edits[ $offset ] ) ? $edits[ $offset ][2] : $tag;
            }
            // Keep the page's own spelling (entities and all) when nothing was actually changed.
            $plain = $unmarked ? strtr( $found[ 'run' . $i ], $unmarked ) : $found[ 'run' . $i ];
            if ( self::decoded( $plain ) === self::decoded( substr( $html, $start, $end - $start ) ) ) {
                continue;
            }
            foreach ( $marks[ $i ] as [ $offset ] ) {
                unset( $edits[ $offset ] );
            }
            $out[] = [ $start, $end, $changed ? strtr( $found[ 'run' . $i ], $changed ) : $found[ 'run' . $i ] ];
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
            $url  = 'href' === $name || 'action' === $name;
            if ( $read !== $value && ! ( $url && is_string( $read ) && self::only_encoded( $value, $read ) ) ) {
                return null;
            }
        }
        return '' === $closer ? $out : substr( $out, 0, -strlen( $closer ) );
    }

    /**
     * Whether $url came back with nothing but some characters percent-encoded (spaces, [ and ] in a query),
     * which addresses the same thing. Characters that give a URL its structure must come back as they were.
     */
    private static function only_encoded( string $url, string $read ): bool {
        $at = 0;
        for ( $i = 0, $n = strlen( $url ); $i < $n; $i++ ) {
            $char = $url[ $i ];
            if ( $char === ( $read[ $at ] ?? '' ) ) {
                $at++;
            } elseif ( false === strpos( '%/?#&=+:', $char ) && 0 === strcasecmp( substr( $read, $at, 3 ), '%' . bin2hex( $char ) ) ) {
                $at += 3;
            } else {
                return false;
            }
        }
        return strlen( $read ) === $at;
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
