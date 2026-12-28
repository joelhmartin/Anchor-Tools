<?php
/**
 * Anchor Translate — tells page caches that a translated page changed.
 *
 * Hosts purge the English address of an edited post and do not know that /es/ shows the same post. The object
 * cache is never touched: only pages are stale after an edit.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Cache_Purger {

    private $language;
    /** @var array Translated URLs of posts changed in this request, as keys. */
    private $changed = [];
    /** @var array Translated URLs of the listings those posts appear in, as keys. */
    private $listings = [];
    /** @var array Translated URLs Kinsta was given while it purged the English ones, as keys. */
    private $given = [];

    public function __construct( Anchor_Translate_Language $language ) {
        $this->language = $language;
    }

    public function hook(): void {
        add_action( 'wp_after_insert_post', [ $this, 'post_saved' ], 10, 4 ); // Trashing is a save too.
        add_action( 'before_delete_post', [ $this, 'note' ] );
        add_action( 'shutdown', [ $this, 'flush' ] );
        add_filter( 'KinstaCache/purgeImmediate', [ $this, 'add_languages' ] );
        add_filter( 'KinstaCache/purgeThrottled', [ $this, 'add_languages' ] );
    }

    /** The state before the save matters as well: an old address, or a post that is no longer public. */
    public function post_saved( $post_id, $post, $update = false, $before = null ): void {
        $this->note( $post_id );
        if ( $before instanceof WP_Post ) {
            $this->note( $before );
        }
    }

    /** @param int|WP_Post $post */
    public function note( $post ): void {
        $post = get_post( $post );
        if ( ! $post || ! is_post_publicly_viewable( $post ) ) {
            return;
        }
        $this->changed  += $this->in_each_language( [ (string) get_permalink( $post ) ] );
        $this->listings += $this->in_each_language( self::listings( $post ) );
    }

    /** @return array Translated URLs as keys. */
    private function in_each_language( array $urls ): array {
        $out = [];
        foreach ( $this->language->get_non_default_codes() as $code ) {
            foreach ( $urls as $url ) {
                $translated = $this->translated( $url, $code );
                if ( null !== $translated ) {
                    $out[ $translated ] = true;
                }
            }
        }
        return $out;
    }

    /** @return string[] English addresses of the pages that list this post. */
    private static function listings( WP_Post $post ): array {
        $urls = [ home_url( '/' ), get_post_type_archive_link( $post->post_type ) ]; // For posts: the posts page.
        if ( post_type_supports( $post->post_type, 'author' ) ) {
            $urls[] = get_author_posts_url( (int) $post->post_author );
        }
        foreach ( array_filter( get_object_taxonomies( $post ), 'is_taxonomy_viewable' ) as $taxonomy ) {
            $terms = get_the_terms( $post, $taxonomy );
            foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                // A category shows what is in the ones below it too.
                foreach ( array_merge( [ $term->term_id ], get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) as $id ) {
                    $urls[] = get_term_link( $id, $taxonomy );
                }
            }
        }
        return array_filter( $urls, 'is_string' );
    }

    /**
     * Kinsta purges the post, the home page and its archives on its own: add each of them in every language.
     *
     * @param array $request 'single|name' or 'group|name' => URL without its scheme.
     */
    public function add_languages( $request ) {
        $out = (array) $request;
        foreach ( (array) $request as $key => $address ) {
            foreach ( $this->language->get_non_default_codes() as $code ) {
                $url = is_string( $address ) ? $this->translated( wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . $address, $code ) : null;
                if ( null !== $url ) {
                    $this->given[ $url ]      = true;
                    $out[ $key . '|' . $code ] = self::without_scheme( $url );
                }
            }
        }
        return $out;
    }

    /** Once per request, however many posts a bulk edit touched. */
    public function flush(): void {
        // Kinsta purges the listings on its own; the others purge only the English ones.
        $urls = array_keys( $this->changed + $this->listings );
        $left = array_keys( array_diff_key( $this->changed, $this->given ) );

        $this->changed  = [];
        $this->listings = [];
        $this->given    = [];
        if ( ! $urls ) {
            return;
        }
        if ( function_exists( 'rocket_clean_files' ) ) {
            rocket_clean_files( $urls );
        }
        foreach ( $urls as $url ) {
            if ( function_exists( 'w3tc_flush_url' ) ) {
                w3tc_flush_url( $url );
            }
            if ( class_exists( 'LiteSpeed\Purge' ) ) {
                do_action( 'litespeed_purge_url', $url );
            }
        }
        $this->tell_kinsta( $left );
    }

    /** For what Kinsta does not purge by itself: a permanent delete, a new post, all but the first of a bulk edit. */
    private function tell_kinsta( array $urls ): void {
        $purge = self::kinsta();
        $path  = $purge->kinsta_cache->config['immediate_path'] ?? '';
        if ( ! $urls || ! $path || ! method_exists( $purge, 'send_cache_purge_request' )
            || ( function_exists( '\Kinsta\KMP\is_autopurge_enabled' ) && ! \Kinsta\KMP\is_autopurge_enabled() )
            // The switch for post changes, which Kinsta's own initiate_purge() reads too.
            || false === ( ( (array) get_option( 'kinsta_kmp_cache_autopurge' ) )['wp_post_controller'] ?? null ) ) {
            return;
        }
        $request = [];
        foreach ( $urls as $i => $url ) {
            $request[ 'group|anchor_translate_' . $i ] = self::without_scheme( $url );
        }
        $purge->send_cache_purge_request( $path, $request );
    }

    /**
     * Every page, for a settings change. Uses the page-only calls: the "purge all" ones also empty the object cache.
     * Needs nothing else of this module: anchor-tools.php calls it when the module is switched off.
     */
    public static function purge_everything(): void {
        $kinsta = self::kinsta();
        if ( $kinsta && method_exists( $kinsta, 'purge_complete_site_cache' ) ) {
            $kinsta->purge_complete_site_cache();
            if ( method_exists( $kinsta, 'purge_complete_cdn_cache' ) ) {
                $kinsta->purge_complete_cdn_cache();
            }
        }
        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
        }
        if ( function_exists( 'wp_cache_clear_cache' ) ) {
            wp_cache_clear_cache(); // WP Super Cache: page files.
        }
        if ( function_exists( 'w3tc_flush_posts' ) ) {
            w3tc_flush_posts();
        }
        if ( class_exists( 'LiteSpeed\Purge' ) ) {
            do_action( 'litespeed_purge', '*' ); // All pages: what its Purge::purge_all_lscache() does. No object cache.
        }
        do_action( 'anchor_cache_purged' );
    }

    private static function kinsta(): ?object {
        $purge = $GLOBALS['kinsta_cache']->kinsta_cache_purge ?? null;
        return is_object( $purge ) ? $purge : null;
    }

    /** @return string|null Null for what has no translated version: files, other hosts. */
    private function translated( string $url, string $code ): ?string {
        $translated = $this->language->localize_url( $url, $code, '', true );
        return $translated === $url ? null : $translated;
    }

    private static function without_scheme( string $url ): string {
        return (string) preg_replace( '#^https?://#', '', $url );
    }
}
