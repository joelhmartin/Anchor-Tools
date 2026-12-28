<?php
/**
 * Anchor Translate — the head tags that decide what Google indexes.
 *
 * A translated page is the English page translated, so whatever WordPress or an SEO plugin printed in its head
 * names the English address. localize_head() re-points those tags. print_hreflang() ties the language versions
 * together, and reads what the rest of wp_head printed so as never to contradict it, whichever plugin did it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Seo {

    /** Around our hreflang tags, so that they and only they can be taken out again. */
    const OPEN  = "<!-- anchor-translate:hreflang -->\n";
    const CLOSE = "<!-- /anchor-translate:hreflang -->\n";

    /** Language code => Open Graph locale, where it is not xx_XX. */
    const LOCALES = [
        'ar' => 'ar_AR', 'cs' => 'cs_CZ', 'da' => 'da_DK', 'el' => 'el_GR', 'en' => 'en_US', 'fa' => 'fa_IR',
        'he' => 'he_IL', 'hi' => 'hi_IN', 'ja' => 'ja_JP', 'ko' => 'ko_KR', 'nb' => 'nb_NO', 'pt' => 'pt_BR',
        'sv' => 'sv_SE', 'tl' => 'tl_PH', 'uk' => 'uk_UA', 'ur' => 'ur_PK', 'vi' => 'vi_VN', 'zh' => 'zh_CN',
        'zh-hans' => 'zh_CN', 'zh-hant' => 'zh_TW',
    ];

    private $language;
    /** @var int Output buffer level of our look at wp_head; 0 when not looking. */
    private $level = 0;

    public function __construct( Anchor_Translate_Language $language ) {
        $this->language = $language;
    }

    public function hook(): void {
        add_action( 'wp_head', [ $this, 'watch_head' ], PHP_INT_MIN );
        add_action( 'wp_head', [ $this, 'print_hreflang' ], PHP_INT_MAX );
    }

    /** Hold what wp_head prints for as long as it takes to read it. */
    public function watch_head(): void {
        ob_start();
        $this->level = ob_get_level();
    }

    /**
     * One reciprocal set, printed on every language's version of an indexable page: all with the same
     * absolute URLs.
     */
    public function print_hreflang(): void {
        $head  = $this->release_head();
        $codes = array_unique( array_merge( [ $this->language->get_default() ], $this->language->get_non_default_codes() ) );
        $url   = count( $codes ) < 2 ? null : $this->indexable_url( $head );
        if ( null === $url ) {
            return;
        }
        $urls = [];
        foreach ( $codes as $code ) {
            $urls[ self::hreflang_code( $code ) ] = $this->language->localize_url( $url, $code, '', true );
        }
        $urls['x-default'] = $this->language->localize_url( $url, $this->language->get_default(), '', true );

        echo self::OPEN; // phpcs:ignore WordPress.Security.EscapeOutput -- a constant.
        foreach ( $urls as $code => $href ) {
            printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $code ), esc_url( $href ) );
        }
        echo self::CLOSE; // phpcs:ignore WordPress.Security.EscapeOutput
    }

    /** @return string What wp_head printed so far, now sent on; '' when it could not be held. */
    private function release_head(): string {
        // Someone else's buffer on top, or ours already gone: touch nothing.
        $ours        = $this->level && ob_get_level() === $this->level;
        $this->level = 0;
        if ( ! $ours ) {
            return '';
        }
        $head = (string) ob_get_clean();
        echo $head; // phpcs:ignore WordPress.Security.EscapeOutput -- as it was.
        return $head;
    }

    /**
     * The address of this page, if it is one to offer to search engines: public content, not marked noindex,
     * not canonicalised to another page, and not already given hreflang by another plugin.
     */
    private function indexable_url( string $head ): ?string {
        if ( is_404() || is_search() || is_feed() || is_preview() || is_embed() || is_customize_preview()
            || Anchor_Translate_Redirects::is_visitor_page() || self::robots_say_noindex() ) {
            return null;
        }
        $url = self::queried_url();
        // Reached by some other address (a second spelling, an endpoint): that one is not to be indexed.
        if ( null === $url || self::path( $url ) !== self::path( Anchor_Translate_Request::url() ) ) {
            return null;
        }

        $declared  = [];
        $processor = new WP_HTML_Tag_Processor( $head );
        foreach ( self::head_tags( $processor ) as $tag ) {
            if ( 'META' === $tag && self::is_noindex( $processor ) ) {
                return null;
            }
            if ( 'LINK' !== $tag ) {
                continue;
            }
            $rel = self::rel( $processor );
            if ( in_array( 'alternate', $rel, true ) && null !== $processor->get_attribute( 'hreflang' ) ) {
                return null; // WPML, Polylang or the theme got there first.
            }
            if ( in_array( 'canonical', $rel, true ) && is_string( $processor->get_attribute( 'href' ) ) ) {
                $declared[] = $processor->get_attribute( 'href' );
            }
        }
        // Core's own answer, for a theme that prints it some other way.
        if ( ! $declared && is_singular() ) {
            $declared = [ (string) wp_get_canonical_url( get_queried_object_id() ) ];
        }

        foreach ( $declared as $canonical ) {
            $canonical = self::absolute( $canonical );
            if ( self::identity( $canonical ) !== self::identity( $url ) ) {
                return null;
            }
            $url = $canonical; // Ours, spelled the way the page itself spells it.
        }
        return self::without_tracking( $url );
    }

    /** The proper address of what was queried, built from the content so that no stray query arg gets in. */
    private static function queried_url(): ?string {
        $page = (int) get_query_var( 'paged' );
        if ( is_singular() && ! is_front_page() ) {
            $post = get_queried_object();
            if ( ! $post instanceof WP_Post || ! is_post_type_viewable( $post->post_type ) ) {
                return null;
            }
            // Knows <!--nextpage--> and comment pages; false for anything unpublished.
            return wp_get_canonical_url( $post ) ?: null;
        }

        $url = null;
        if ( is_front_page() ) {
            $url  = home_url( '/' );
            $page = max( $page, (int) get_query_var( 'page' ) );
        } elseif ( is_home() ) {
            $url = get_permalink( (int) get_option( 'page_for_posts' ) );
        } elseif ( is_category() || is_tag() || is_tax() ) {
            $term = get_queried_object();
            $url  = $term instanceof WP_Term && is_taxonomy_viewable( $term->taxonomy ) ? get_term_link( $term ) : null;
        } elseif ( is_post_type_archive() ) {
            $type = (array) get_query_var( 'post_type' );
            $url  = get_post_type_archive_link( reset( $type ) );
        } elseif ( is_author() ) {
            $url = get_author_posts_url( get_queried_object_id() );
        } elseif ( is_date() ) {
            $url = self::date_url();
        }
        return is_string( $url ) && '' !== $url ? self::paged( $url, $page ) : null;
    }

    private static function date_url(): string {
        $month = (string) get_query_var( 'm' ); // Plain permalinks: ?m=202403.
        $year  = get_query_var( 'year' ) ?: substr( $month, 0, 4 );
        if ( is_year() ) {
            return get_year_link( $year );
        }
        $number = get_query_var( 'monthnum' ) ?: substr( $month, 4, 2 );
        return is_month() ? get_month_link( $year, $number ) : get_day_link( $year, $number, get_query_var( 'day' ) ?: substr( $month, 6, 2 ) );
    }

    private static function paged( string $url, int $page ): string {
        global $wp_rewrite;
        if ( $page < 2 ) {
            return $url;
        }
        if ( ! $wp_rewrite->using_permalinks() || false !== strpos( $url, '?' ) ) {
            return add_query_arg( 'paged', $page, $url );
        }
        return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $page, 'paged' );
    }

    /**
     * Re-point a translated page's own canonical, og:url, og:locale and previous/next links. Only those
     * attributes change; every other byte stays. Nothing is added.
     */
    public function localize_head( string $html, string $lang ): string {
        if ( $this->language->is_default( $lang ) || ! $this->language->is_enabled( $lang ) ) {
            return $html;
        }
        try {
            $processor = new WP_HTML_Tag_Processor( $html );
            $noindex   = false;
            foreach ( self::head_tags( $processor ) as $tag ) {
                if ( 'LINK' === $tag ) {
                    $rel = self::rel( $processor );
                    if ( array_intersect( $rel, [ 'canonical', 'prev', 'next' ] ) && ! in_array( 'alternate', $rel, true ) ) {
                        $this->localize_attribute( $processor, 'href', $lang );
                    }
                    continue;
                }
                $noindex = $noindex || self::is_noindex( $processor );
                $this->localize_meta( $processor, $lang );
            }
            $out = $processor->get_updated_html();
            // Marked noindex outside wp_head, where print_hreflang() could not see it.
            $block = '#' . preg_quote( self::OPEN, '#' ) . '.*?' . preg_quote( self::CLOSE, '#' ) . '#s';
            return $noindex ? preg_replace( $block, '', $out ) ?? $out : $out;
        } catch ( Throwable $e ) {
            return $html;
        }
    }

    private function localize_meta( WP_HTML_Tag_Processor $processor, string $lang ): void {
        $property = strtolower( (string) $processor->get_attribute( 'property' ) );
        $content  = $processor->get_attribute( 'content' );
        if ( 'og:url' === $property ) {
            $this->localize_attribute( $processor, 'content', $lang );
        } elseif ( 'og:locale' === $property ) {
            $processor->set_attribute( 'content', self::og_locale( $lang ) );
        } elseif ( 'og:locale:alternate' === $property && self::og_locale( $lang ) === $content ) {
            // This page's own locale now; the one it gave up takes its place.
            $processor->set_attribute( 'content', self::og_locale( $this->language->get_default() ) );
        }
    }

    /** Same-site addresses move under the language; anything else keeps its bytes. */
    private function localize_attribute( WP_HTML_Tag_Processor $processor, string $name, string $lang ): void {
        $value = $processor->get_attribute( $name );
        if ( ! is_string( $value ) || '' === trim( $value ) ) {
            return;
        }
        $url       = self::without_tracking( self::absolute( $value ) );
        $localized = $this->language->localize_url( $url, $lang, '', true );
        if ( $localized !== $url ) {
            $processor->set_attribute( $name, $localized );
        }
    }

    /** The <link> and <meta> tags of the head: not those in comments, scripts, templates or noscript. */
    private static function head_tags( WP_HTML_Tag_Processor $processor ): Generator {
        $inert = 0;
        while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
            $tag = $processor->get_tag();
            if ( 'TEMPLATE' === $tag || 'NOSCRIPT' === $tag ) {
                $inert = max( 0, $inert + ( $processor->is_tag_closer() ? -1 : 1 ) );
            } elseif ( 'BODY' === $tag ) {
                return;
            } elseif ( ! $inert && ( 'LINK' === $tag || 'META' === $tag ) ) {
                yield $tag;
            }
        }
    }

    /** @return string[] */
    private static function rel( WP_HTML_Tag_Processor $processor ): array {
        return preg_split( '/\s+/', strtolower( (string) $processor->get_attribute( 'rel' ) ), -1, PREG_SPLIT_NO_EMPTY );
    }

    private static function is_noindex( WP_HTML_Tag_Processor $processor ): bool {
        return in_array( strtolower( (string) $processor->get_attribute( 'name' ) ), [ 'robots', 'googlebot' ], true )
            && preg_match( '/(?:^|,)\s*(?:noindex|none)\s*(?:,|$)/i', (string) $processor->get_attribute( 'content' ) );
    }

    /** Core's robots settings (a private site, a plugin using the filter) and the X-Robots-Tag header. */
    private static function robots_say_noindex(): bool {
        $robots = (array) apply_filters( 'wp_robots', [] );
        return ! empty( $robots['noindex'] ) || ! empty( $robots['none'] )
            || preg_grep( '/^x-robots-tag:.*\b(?:noindex|none)\b/i', headers_list() );
    }

    private static function absolute( string $url ): string {
        return WP_Http::make_absolute_url( trim( $url ), Anchor_Translate_Request::url() );
    }

    private static function without_tracking( string $url ): string {
        [ $base, $query ] = explode( '?', $url, 2 ) + [ 1 => null ];
        if ( null === $query ) {
            return $url;
        }
        $kept = array_filter( explode( '&', $query ), static function ( $pair ) {
            return ! in_array( urldecode( explode( '=', $pair, 2 )[0] ), Anchor_Translate_Language::TRACKING_PARAMS, true );
        } );
        return $kept ? $base . '?' . implode( '&', $kept ) : $base;
    }

    private static function path( string $url ): string {
        return rtrim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
    }

    /** What makes two addresses the same page: host, path and query, whatever the scheme or final slash. */
    private static function identity( string $url ): array {
        parse_str( (string) wp_parse_url( self::without_tracking( $url ), PHP_URL_QUERY ), $query );
        ksort( $query );
        return [ strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), self::path( $url ), $query ];
    }

    /** BCP 47 casing, whatever the settings use: es, pt-BR, zh-Hans. */
    public static function hreflang_code( string $code ): string {
        $parts = explode( '-', strtolower( str_replace( '_', '-', $code ) ) );
        foreach ( $parts as $i => $part ) {
            if ( $i && 2 === strlen( $part ) ) {
                $parts[ $i ] = strtoupper( $part );
            } elseif ( $i && 4 === strlen( $part ) ) {
                $parts[ $i ] = ucfirst( $part );
            }
        }
        return implode( '-', $parts );
    }

    public static function og_locale( string $code ): string {
        $tag      = self::hreflang_code( $code );
        $parts    = explode( '-', $tag );
        $region   = preg_match( '/^[A-Z]{2}$/', (string) end( $parts ) ) && count( $parts ) > 1 ? end( $parts ) : '';
        $fallback = self::LOCALES[ strtolower( $tag ) ] ?? self::LOCALES[ $parts[0] ] ?? $parts[0] . '_' . strtoupper( $parts[0] );
        return (string) apply_filters( 'anchor_translate_og_locale', $region ? $parts[0] . '_' . $region : $fallback, $code );
    }
}
