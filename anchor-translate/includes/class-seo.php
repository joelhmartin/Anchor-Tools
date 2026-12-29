<?php
/**
 * Anchor Translate — the head tags that decide what Google indexes.
 *
 * A translated page is the English page translated, so whatever WordPress or an SEO plugin printed in its head
 * names the English address. localize_head() re-points those tags on the finished page. print_hreflang() ties the
 * language versions together while WordPress renders, going by what core and the SEO plugin computed, so that an
 * English page is byte for byte what it would be without this module, plus the hreflang lines.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Seo {

    /** Around our hreflang tags, so that they and only they can be taken out again. */
    const OPEN  = "<!-- anchor-translate:hreflang -->\n";
    const CLOSE = "<!-- /anchor-translate:hreflang -->\n";

    /** Language code => Open Graph locale. A code that is neither here nor carries a region has none. */
    const LOCALES = [
        'af' => 'af_ZA', 'am' => 'am_ET', 'ar' => 'ar_AR', 'az' => 'az_AZ', 'be' => 'be_BY', 'bg' => 'bg_BG',
        'bn' => 'bn_IN', 'bs' => 'bs_BA', 'ca' => 'ca_ES', 'cs' => 'cs_CZ', 'cy' => 'cy_GB', 'da' => 'da_DK',
        'de' => 'de_DE', 'el' => 'el_GR', 'en' => 'en_US', 'es' => 'es_ES', 'et' => 'et_EE', 'eu' => 'eu_ES',
        'fa' => 'fa_IR', 'fi' => 'fi_FI', 'fr' => 'fr_FR', 'ga' => 'ga_IE', 'gl' => 'gl_ES', 'gu' => 'gu_IN',
        'he' => 'he_IL', 'hi' => 'hi_IN', 'hr' => 'hr_HR', 'ht' => 'ht_HT', 'hu' => 'hu_HU', 'hy' => 'hy_AM',
        'id' => 'id_ID', 'is' => 'is_IS', 'it' => 'it_IT', 'ja' => 'ja_JP', 'ka' => 'ka_GE', 'kk' => 'kk_KZ',
        'km' => 'km_KH', 'kn' => 'kn_IN', 'ko' => 'ko_KR', 'lo' => 'lo_LA', 'lt' => 'lt_LT', 'lv' => 'lv_LV',
        'mk' => 'mk_MK', 'ml' => 'ml_IN', 'mn' => 'mn_MN', 'mr' => 'mr_IN', 'ms' => 'ms_MY', 'my' => 'my_MM',
        'nb' => 'nb_NO', 'ne' => 'ne_NP', 'nl' => 'nl_NL', 'no' => 'nb_NO', 'pa' => 'pa_IN', 'pl' => 'pl_PL',
        'pt' => 'pt_BR', 'ro' => 'ro_RO', 'ru' => 'ru_RU', 'si' => 'si_LK', 'sk' => 'sk_SK', 'sl' => 'sl_SI',
        'so' => 'so_SO', 'sq' => 'sq_AL', 'sr' => 'sr_RS', 'sv' => 'sv_SE', 'sw' => 'sw_KE', 'ta' => 'ta_IN',
        'te' => 'te_IN', 'th' => 'th_TH', 'tl' => 'tl_PH', 'tr' => 'tr_TR', 'uk' => 'uk_UA', 'ur' => 'ur_PK',
        'uz' => 'uz_UZ', 'vi' => 'vi_VN', 'zh' => 'zh_CN', 'zh-hans' => 'zh_CN', 'zh-hant' => 'zh_TW', 'zu' => 'zu_ZA',
    ];

    private $language;
    /** @var Anchor_Translate_Head_Signals|null Set by hook(). */
    private $signals;
    /** @var Anchor_Translate_Public_Page|null Set by hook(). */
    private $public_page;

    public function __construct( Anchor_Translate_Language $language ) {
        $this->language = $language;
    }

    /** For pages being rendered: call as the plugin loads, so that nothing computed or called is missed. */
    public function hook(): void {
        $this->signals     = new Anchor_Translate_Head_Signals();
        $this->public_page = new Anchor_Translate_Public_Page();
        $this->signals->hook();
        add_action( 'wp_head', [ $this, 'print_hreflang' ], PHP_INT_MAX ); // After SEO plugins computed theirs.
        add_action( 'wp_head', [ $this, 'page_was_judged' ], PHP_INT_MAX, 0 );
    }

    /** On an English page nothing more depends on who asked for no caching. Under /es/ the whole page is judged at its end. */
    public function page_was_judged(): void {
        if ( $this->language->is_default() ) {
            Anchor_Translate_Public_Page::define_deferred();
        }
    }

    /**
     * One reciprocal set, printed on every language's version of an indexable page: all with the same
     * absolute URLs.
     */
    public function print_hreflang(): void {
        $url = $this->offered_codes() ? $this->indexable_url() : null;
        if ( null === $url ) {
            return;
        }
        echo self::OPEN; // phpcs:ignore WordPress.Security.EscapeOutput -- a constant.
        foreach ( $this->alternates( $url ) as $code => $href ) {
            printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $code ), esc_url( $href ) );
        }
        echo self::CLOSE; // phpcs:ignore WordPress.Security.EscapeOutput
    }

    /**
     * Languages whose pages may be offered to search engines, the site's own not included. None while another
     * plugin looks after translations. A code Google does not know has no translated pages to offer.
     *
     * @return string[]
     */
    public function offered_codes(): array {
        return $this->another_translator() ? [] : array_values( array_filter( $this->language->get_non_default_codes(), [ Anchor_Translate_Target_Codes::class, 'canonical' ] ) );
    }

    /** @return string[] hreflang code => address of this page: every language, then x-default. */
    public function alternates( string $url ): array {
        $urls = [];
        foreach ( array_merge( [ $this->language->get_default() ], $this->offered_codes() ) as $code ) {
            $urls[ self::hreflang_code( $code ) ] = $this->language->localize_url( $url, $code, '', true );
        }
        $urls['x-default'] = $this->language->localize_url( $url, $this->language->get_default(), '', true );
        return $urls;
    }

    /** Whether every query arg only says which content this is. Content named by ?cat= and the like is never translated anew. */
    public static function names_public_content( string $url ): bool {
        parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
        foreach ( $args as $name => $value ) {
            if ( ! Anchor_Translate_Public_Page::is_content_arg( $name, $value ) ) {
                return false;
            }
        }
        return true;
    }

    /** Whatever the scheme or final slash. */
    public static function is_same_page( string $one, string $other ): bool {
        return self::identity( $one ) === self::identity( $other );
    }

    /**
     * The address of this page, if it is one to offer to search engines: public content that can be translated,
     * not marked noindex and not canonicalised to another page.
     */
    private function indexable_url(): ?string {
        if ( is_404() || is_search() || is_feed() || is_preview() || is_embed() || is_customize_preview()
            || Anchor_Translate_Redirects::is_visitor_page()
            || ! $this->public_page->may_be_bought( $this->headers() )
            || $this->signals->noindex() || self::header_says_noindex( $this->headers() ) ) {
            return null;
        }
        $url = self::queried_url();
        // Reached by some other address (a second spelling, an endpoint): that one is not to be indexed.
        if ( null === $url || self::path( $url ) !== self::path( Anchor_Translate_Request::url() ) ) {
            return null;
        }
        if ( ! self::names_public_content( $url ) ) {
            return null;
        }

        $declared = $this->signals->canonicals();
        // Core's own answer, when no SEO plugin gave one.
        if ( ! $declared && is_singular() ) {
            $declared = [ (string) wp_get_canonical_url( get_queried_object_id() ) ];
        }
        foreach ( $declared as $canonical ) {
            $canonical = self::absolute( $canonical );
            if ( ! self::is_same_page( $canonical, $url ) ) {
                return null;
            }
            $url = $canonical; // Ours, spelled the way the page itself spells it.
        }
        return Anchor_Translate_Language::strip_tracking_params( $url );
    }

    /** WPML, Polylang, TranslatePress or Weglot: the languages and their hreflang are theirs. */
    protected function another_translator(): bool {
        return defined( 'ICL_SITEPRESS_VERSION' ) || defined( 'POLYLANG_VERSION' ) || defined( 'WEGLOT_VERSION' )
            || class_exists( 'TRP_Translate_Press', false );
    }

    /** @return string[] Response headers so far. */
    protected function headers(): array {
        return headers_list();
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
     * attributes change; every other byte stays. Nothing is added. Our hreflang block is taken out again when
     * the finished page shows something no filter did: a hard-coded noindex, canonical or hreflang.
     */
    public function localize_head( string $html, string $lang ): string {
        if ( $this->language->is_default( $lang ) || ! $this->language->is_enabled( $lang ) ) {
            return $html;
        }
        try {
            $processor  = new WP_HTML_Tag_Processor( $html );
            $noindex    = false;
            $canonicals = [];
            $alternates = 0;
            $english    = null;
            foreach ( self::head_tags( $processor ) as $tag ) {
                if ( 'META' === $tag ) {
                    $noindex = $noindex || self::is_noindex( $processor );
                    $this->localize_meta( $processor, $lang );
                    continue;
                }
                $rel  = self::rel( $processor );
                $href = (string) $processor->get_attribute( 'href' );
                if ( in_array( 'alternate', $rel, true ) ) {
                    $code = $processor->get_attribute( 'hreflang' );
                    $alternates += null === $code ? 0 : 1;
                    $english     = 'x-default' === $code ? $href : $english;
                } elseif ( array_intersect( $rel, [ 'canonical', 'prev', 'next' ] ) ) {
                    if ( in_array( 'canonical', $rel, true ) ) {
                        $canonicals[] = $href;
                    }
                    $this->localize_attribute( $processor, 'href', $lang );
                }
            }
            $out = $processor->get_updated_html();
            return $noindex || self::contradicts_block( $out, $canonicals, $alternates, $english ) ? self::without_block( $out ) : $out;
        } catch ( Throwable $e ) {
            return $html;
        }
    }

    /**
     * The translated copy of a page that is mostly still English: point it at the English original and let it
     * claim nothing. $original is the page as WordPress made it.
     */
    public function disown( string $translated, string $original ): string {
        $was = new WP_HTML_Tag_Processor( $original );
        $is  = new WP_HTML_Tag_Processor( $translated );
        if ( $translated !== $original && $was->next_tag( 'html' ) && $is->next_tag( 'html' ) ) {
            foreach ( [ 'lang', 'dir' ] as $name ) {
                $value = $was->get_attribute( $name );
                null === $value ? $is->remove_attribute( $name ) : $is->set_attribute( $name, $value );
            }
            $translated = $is->get_updated_html();
        }
        return self::without_block( $translated );
    }

    /** The page without our hreflang block. A string operation: safe on a page too large to parse. */
    public static function without_block( string $html ): string {
        $block = '#' . preg_quote( self::OPEN, '#' ) . '.*?' . preg_quote( self::CLOSE, '#' ) . '#s';
        return preg_replace( $block, '', $html ) ?? $html;
    }

    /** Whether the page's own head disagrees with our block: more hreflang than ours, or a canonical elsewhere. */
    private static function contradicts_block( string $html, array $canonicals, int $alternates, ?string $english ): bool {
        $start = strpos( $html, self::OPEN );
        $end   = strpos( $html, self::CLOSE );
        if ( false === $start || false === $end ) {
            return false;
        }
        if ( $alternates > substr_count( substr( $html, $start, $end - $start ), ' hreflang=' ) ) {
            return true;
        }
        foreach ( $canonicals as $canonical ) {
            if ( '' !== $canonical && ! self::is_same_page( self::absolute( $canonical ), (string) $english ) ) {
                return true;
            }
        }
        return false;
    }

    private function localize_meta( WP_HTML_Tag_Processor $processor, string $lang ): void {
        $property = strtolower( (string) $processor->get_attribute( 'property' ) );
        $content  = $processor->get_attribute( 'content' );
        if ( 'og:url' === $property ) {
            $this->localize_attribute( $processor, 'content', $lang );
            return;
        }
        $locale = self::og_locale( $lang );
        if ( '' === $locale ) {
            return; // Better the English one than one that does not exist.
        }
        if ( 'og:locale' === $property ) {
            $processor->set_attribute( 'content', $locale );
        } elseif ( 'og:locale:alternate' === $property && $locale === $content && '' !== self::og_locale( $this->language->get_default() ) ) {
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
        $url       = Anchor_Translate_Language::strip_tracking_params( self::absolute( $value ) );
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
            && Anchor_Translate_Head_Signals::says_noindex( (string) $processor->get_attribute( 'content' ) );
    }

    /** An X-Robots-Tag meant for everyone or for Google. "bot: rules" is meant for that bot alone. */
    private static function header_says_noindex( array $headers ): bool {
        foreach ( $headers as $header ) {
            if ( ! preg_match( '/^x-robots-tag\s*:(.*)$/i', $header, $m ) ) {
                continue;
            }
            $rules = $m[1];
            // Some rules carry a colon themselves.
            if ( preg_match( '/^\s*(?!(?:max-snippet|max-image-preview|max-video-preview|unavailable_after)\s*:)([a-z0-9_-]+)\s*:(.*)$/i', $rules, $bot ) ) {
                if ( ! in_array( strtolower( $bot[1] ), [ 'googlebot', 'robots' ], true ) ) {
                    continue;
                }
                $rules = $bot[2];
            }
            if ( Anchor_Translate_Head_Signals::says_noindex( $rules ) ) {
                return true;
            }
        }
        return false;
    }

    private static function absolute( string $url ): string {
        return WP_Http::make_absolute_url( trim( $url ), Anchor_Translate_Request::url() );
    }

    private static function path( string $url ): string {
        return rtrim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
    }

    /** What makes two addresses the same page: host, path and query, whatever the scheme or final slash. */
    private static function identity( string $url ): array {
        parse_str( (string) wp_parse_url( Anchor_Translate_Language::strip_tracking_params( $url ), PHP_URL_QUERY ), $query );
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

    /** '' when no locale is known for the code: a made-up one is worse than none. */
    public static function og_locale( string $code ): string {
        $tag    = self::hreflang_code( $code );
        $parts  = explode( '-', $tag );
        $region = count( $parts ) > 1 && preg_match( '/^[A-Z]{2}$/', (string) end( $parts ) ) ? end( $parts ) : '';
        $locale = $region ? $parts[0] . '_' . $region : self::LOCALES[ strtolower( $tag ) ] ?? self::LOCALES[ $parts[0] ] ?? '';
        return (string) apply_filters( 'anchor_translate_og_locale', $locale, $code );
    }
}
