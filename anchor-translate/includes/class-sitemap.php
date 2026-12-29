<?php
/**
 * Anchor Translate — /anchor-translate-sitemap.xml: the translated addresses of the site's public posts.
 *
 * An index of parts (/anchor-translate-sitemap-1.xml). The English addresses are in the site's own sitemap, and here
 * as alternates. What is left out is decided in the query, apart from a few rare cases that need the post itself: they
 * only make a part shorter, or missing if they are all it had: the index does not read every post to find out.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Sitemap {

    const NAME = 'anchor-translate-sitemap';

    /** Addresses in one part. */
    const URLS = 1000;
    /** Posts in memory at once: page-builder content can be large. */
    const CHUNK = 100;

    private $language;
    private $seo;
    /** @var int|null 0 for the index, or the part this request is for. */
    private $requested = null;

    public function __construct( Anchor_Translate_Language $language, Anchor_Translate_Seo $seo ) {
        $this->language = $language;
        $this->seo      = $seo;
    }

    public function hook(): void {
        add_action( 'parse_request', [ $this, 'claim' ], PHP_INT_MIN );
        // After plugins that keep visitors out of a whole site, which do it at 10.
        add_action( 'template_redirect', [ $this, 'serve' ], 11 );
        add_filter( 'robots_txt', [ $this, 'add_to_robots' ], PHP_INT_MAX, 2 ); // SEO plugins may replace the text.
    }

    /** @return int|null 0 for the index, or the number of a part; null for any other address. */
    public static function requested( string $uri ): ?int {
        $path = substr( $uri, 0, strcspn( $uri, '?' ) );
        $home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        return preg_match( '#^' . preg_quote( $home, '#' ) . '/' . self::NAME . '(?:-([1-9]\d{0,5}))?\.xml$#D', $path, $m ) ? (int) ( $m[1] ?? 0 ) : null;
    }

    /** Yoast and Rank Math answer 404 for any *-sitemap.xml they do not know, so they must not see this one. */
    public function claim( WP $wp ): void {
        $this->requested = self::requested( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
        if ( null !== $this->requested ) {
            $wp->query_vars = [];
            add_filter( 'redirect_canonical', '__return_false' );
            add_filter( 'anchor_compliance_should_run', '__return_false' ); // It rewrites HTML.
        }
    }

    public function serve(): void {
        if ( null === $this->requested ) {
            return;
        }
        $xml = $this->requested ? $this->part( $this->requested ) : $this->index();
        if ( null === $xml ) {
            $GLOBALS['wp_query']->set_404();
            status_header( 404 );
            nocache_headers();
            return; // The theme's own page for that.
        }
        status_header( 200 );
        header( 'Content-Type: application/xml; charset=UTF-8' );
        header( 'X-Robots-Tag: noindex, follow' ); // The file itself is no search result.
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is put together.
        exit;
    }

    public function add_to_robots( $output, $public ) {
        $url = home_url( '/' . self::NAME . '.xml' );
        if ( ! $public || ! $this->codes() || false !== strpos( (string) $output, $url ) ) {
            return $output;
        }
        return ltrim( rtrim( (string) $output ) . "\n\nSitemap: " . esc_url_raw( $url ) . "\n" );
    }

    /** @return string|null Null when there is nothing to offer. */
    public function index(): ?string {
        global $wpdb;
        if ( ! $this->codes() ) {
            return null;
        }
        $posts = (int) $wpdb->get_var( 'SELECT COUNT(*) ' . $this->public_posts() ); // phpcs:ignore WordPress.DB.PreparedSQL -- prepared there.
        $xml   = '';
        for ( $part = 1; $part <= ceil( $posts / $this->posts_per_part() ); $part++ ) {
            $xml .= '<sitemap><loc>' . esc_url( home_url( '/' . self::NAME . '-' . $part . '.xml' ) ) . "</loc></sitemap>\n";
        }
        return '' === $xml ? null : self::document( 'sitemapindex', '', $xml );
    }

    /** @return string|null Null when there is no such part. */
    public function part( int $number ): ?string {
        global $wpdb;
        if ( $number < 1 || ! $this->codes() ) {
            return null;
        }
        $limit = $this->posts_per_part();
        // phpcs:ignore WordPress.DB.PreparedSQL -- prepared there, and two integers.
        $ids = array_map( 'intval', $wpdb->get_col( 'SELECT p.ID ' . $this->public_posts() . ' ORDER BY p.ID LIMIT ' . $limit . ' OFFSET ' . ( $number - 1 ) * $limit ) );
        if ( ! $ids ) {
            return null;
        }
        $xml = '';
        foreach ( array_chunk( $ids, self::CHUNK ) as $i => $chunk ) {
            if ( $i && wp_cache_supports( 'flush_runtime' ) ) {
                wp_cache_flush_runtime(); // This process's copies only.
            }
            self::load( $chunk );
            foreach ( $chunk as $id ) {
                $xml .= $this->entries( $id );
            }
        }
        if ( '' === $xml ) {
            return null; // All left out by entries(). An empty list is not a valid sitemap.
        }
        return self::document( 'urlset', ' xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml );
    }

    /** Everything the permalinks need, parents included, in a few queries. */
    private static function load( array $ids ): void {
        for ( $level = 0; $ids && $level < 10; $level++ ) {
            _prime_post_caches( $ids, 0 === $level, 0 === $level );
            $ids = array_unique( array_filter( array_map( 'wp_get_post_parent_id', $ids ) ) );
        }
    }

    private function entries( int $id ): string {
        $url = get_permalink( $id );
        if ( ! $url || ! Anchor_Translate_Seo::names_public_content( $url ) || $this->is_copy( $id, $url ) || self::is_shop_page( $id ) ) {
            return '';
        }
        /**
         * Whether the sitemap offers a post's translated addresses. For pages that code makes private or personal, which
         * nothing stored says: anchor_translate_is_personal is only asked while a page is being shown.
         *
         * @param bool    $include Default true.
         * @param WP_Post $post
         */
        if ( ! apply_filters( 'anchor_translate_sitemap_includes_post', true, get_post( $id ) ) ) {
            return '';
        }
        $modified = strtotime( get_post( $id )->post_modified_gmt . ' UTC' );
        $links    = $modified > 0 ? '<lastmod>' . gmdate( 'c', $modified ) . '</lastmod>' : ''; // Before the links, says the schema.
        foreach ( $this->seo->alternates( $url ) as $code => $href ) {
            $links .= sprintf( '<xhtml:link rel="alternate" hreflang="%s" href="%s"/>', esc_attr( $code ), esc_url( $href ) );
        }

        $xml = '';
        foreach ( $this->codes() as $code ) {
            $translated = $this->language->localize_url( $url, $code, '', true );
            if ( $translated !== $url ) { // Else it has no translated version: another host, a file.
                $xml .= '<url><loc>' . esc_url( $translated ) . '</loc>' . $links . "</url>\n";
            }
        }
        return $xml;
    }

    /** Whether the SEO plugin names another address as the original: such a page offers no languages either. */
    private function is_copy( int $id, string $url ): bool {
        foreach ( [ '_yoast_wpseo_canonical', 'rank_math_canonical_url' ] as $key ) {
            $canonical = get_post_meta( $id, $key, true );
            if ( is_string( $canonical ) && '' !== trim( $canonical ) && ! Anchor_Translate_Seo::is_same_page( WP_Http::make_absolute_url( trim( $canonical ), $url ), $url ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether this is one more cart, checkout or account page, beside those set in WooCommerce. Told by its content, and
     * so not in the query, which would have to read that of every page.
     */
    private static function is_shop_page( int $id ): bool {
        $post = get_post( $id );
        return 'page' === $post->post_type && function_exists( 'wc_get_page_id' )
            && preg_match( '#\[woocommerce_(?:cart|checkout|my_account)|<!-- wp:woocommerce/(?:cart|checkout) #i', $post->post_content );
    }

    /** @return string[] Languages to list; none when this site has no translated pages to offer. */
    private function codes(): array {
        return get_option( 'blog_public' ) ? $this->seo->offered_codes() : [];
    }

    private function posts_per_part(): int {
        return max( 1, intdiv( static::URLS, count( $this->codes() ) ) );
    }

    /**
     * FROM and WHERE for the posts to list. The settings of an SEO plugin count while it is switched off too: a page
     * missing here is still found through its hreflang links, one listed by mistake is not wanted there.
     */
    private function public_posts(): string {
        global $wpdb;
        // Core's list, so that whatever keeps a type out of its sitemap keeps it out of this one.
        $types   = array_keys( ( new WP_Sitemaps_Posts() )->get_object_subtypes() );
        $meta    = "SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND ";
        $yoast   = "m.meta_key = '_yoast_wpseo_meta-robots-noindex' AND m.meta_value = ";
        $rank    = "m.meta_key = 'rank_math_robots' AND m.meta_value LIKE ";
        $any     = static function ( array $values ) use ( $wpdb ) {
            return $wpdb->prepare( '(' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')', $values ); // phpcs:ignore WordPress.DB.PreparedSQL
        };
        $noindex = self::noindexed_types( $types );
        $like    = static function ( string $text ) use ( $wpdb ) {
            return $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $text ) . '%' );
        };

        $where = [
            $types ? 'p.post_type IN ' . $any( $types ) : '1 = 0',
            "p.post_status = 'publish'",
            "p.post_password = ''",
            "NOT EXISTS ( $meta $yoast '1' )",
            "NOT EXISTS ( $meta $rank " . $like( '"noindex"' ) . ' )',
        ];
        // A type that is noindex as a whole, apart from posts set to "index" themselves.
        if ( $noindex['yoast'] ) {
            $where[] = '( p.post_type NOT IN ' . $any( $noindex['yoast'] ) . " OR EXISTS ( $meta $yoast '2' ) )";
        }
        if ( $noindex['rank_math'] ) {
            $where[] = '( p.post_type NOT IN ' . $any( $noindex['rank_math'] ) . " OR EXISTS ( $meta $rank " . $like( '"index"' ) . ' ) )';
        }
        if ( function_exists( 'wc_get_page_id' ) ) {
            $where[] = 'p.ID NOT IN (' . implode( ',', array_map( 'intval', array_map( 'wc_get_page_id', [ 'cart', 'checkout', 'myaccount' ] ) ) ) . ')';
        }
        return $wpdb->remove_placeholder_escape( "FROM {$wpdb->posts} p WHERE " . implode( ' AND ', $where ) );
    }

    /** @return array{yoast: string[], rank_math: string[]} Types whose posts are noindex unless they say otherwise. */
    private static function noindexed_types( array $types ): array {
        $yoast = (array) get_option( 'wpseo_titles', [] );
        $rank  = (array) get_option( 'rank-math-options-titles', [] );
        return [
            'yoast'     => array_values( array_filter( $types, static function ( $type ) use ( $yoast ) {
                return ! empty( $yoast[ "noindex-$type" ] );
            } ) ),
            'rank_math' => array_values( array_filter( $types, static function ( $type ) use ( $rank ) {
                $own = 'on' === ( $rank[ "pt_{$type}_custom_robots" ] ?? '' );
                return Anchor_Translate_Head_Signals::says_noindex( (array) ( $rank[ $own ? "pt_{$type}_robots" : 'robots_global' ] ?? [] ) );
            } ) ),
        ];
    }

    private static function document( string $root, string $namespaces, string $xml ): string {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<$root xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"$namespaces>\n$xml</$root>\n";
    }
}
