<?php
/**
 * Anchor Translate — finds content that a language code would hide.
 *
 * With "es" as a language, /es/ and everything under it is the Spanish site, so English content at those
 * addresses can no longer be opened.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Slug_Conflicts {

    /**
     * @param string[] $codes Language codes used as address prefixes.
     * @return string[] One warning for each thing that would be hidden.
     */
    public static function find( array $codes ): array {
        if ( ! $codes || '' === (string) get_option( 'permalink_structure' ) ) {
            return [];
        }
        $found = array_merge( self::posts( $codes ), self::terms( $codes ), self::bases( $codes ) );

        return array_map( static function ( $hit ) {
            /* translators: 1: language code, 2: what uses that address */
            return sprintf( __( '/%1$s/ is already used by %2$s. It will not open while “%1$s” is a language. Change its address, or remove the language.', 'anchor-schema' ), $hit[0], $hit[1] );
        }, $found );
    }

    /** @return array[] [ code, what ] */
    private static function posts( array $codes ): array {
        $posts = get_posts( [
            'post_name__in'    => $codes,
            'post_type'        => array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) ),
            'post_status'      => [ 'publish', 'private' ],
            'numberposts'      => -1, // Any number of child pages may share the slug, and only one at the top is hidden.
            'suppress_filters' => true,
        ] );
        $out = [];
        foreach ( $posts as $post ) {
            $code = self::first_segment( (string) get_permalink( $post ) );
            if ( in_array( $code, $codes, true ) ) {
                $type  = get_post_type_object( $post->post_type );
                $out[] = [ $code, sprintf( '%s “%s”', strtolower( $type->labels->singular_name ), $post->post_title ) ];
            }
        }
        return $out;
    }

    private static function terms( array $codes ): array {
        $terms = get_terms( [ 'taxonomy' => array_values( get_taxonomies( [ 'public' => true ] ) ), 'slug' => $codes, 'hide_empty' => false ] );
        $out   = [];
        foreach ( is_array( $terms ) ? $terms : [] as $term ) {
            $link = get_term_link( $term );
            $code = is_string( $link ) ? self::first_segment( $link ) : '';
            if ( in_array( $code, $codes, true ) ) {
                /* translators: %s: name of a category, tag or other term */
                $out[] = [ $code, sprintf( __( 'the archive “%s”', 'anchor-schema' ), $term->name ) ];
            }
        }
        return $out;
    }

    /** Address bases that whole groups of content live under. */
    private static function bases( array $codes ): array {
        global $wp_rewrite;
        $bases = [
            [ $wp_rewrite->front, __( 'the permalink structure (Settings > Permalinks)', 'anchor-schema' ) ],
            [ get_option( 'category_base' ), __( 'the category base', 'anchor-schema' ) ],
            [ get_option( 'tag_base' ), __( 'the tag base', 'anchor-schema' ) ],
        ];
        $registered = array_merge( get_post_types( [ 'public' => true ], 'objects' ), get_taxonomies( [ 'public' => true ], 'objects' ) );
        foreach ( $registered as $object ) {
            if ( ! empty( $object->rewrite['slug'] ) ) {
                $front = empty( $object->rewrite['with_front'] ) ? '' : $wp_rewrite->front;
                /* translators: %s: a kind of content, such as Events */
                $bases[] = [ trim( $front, '/' ) . '/' . $object->rewrite['slug'], sprintf( __( 'the addresses of “%s”', 'anchor-schema' ), $object->label ) ];
                if ( is_string( $object->has_archive ?? null ) && $object->has_archive !== $object->rewrite['slug'] ) { // true means the one above.
                    /* translators: %s: a kind of content, such as Events */
                    $bases[] = [ trim( $front, '/' ) . '/' . $object->has_archive, sprintf( __( 'the archive “%s”', 'anchor-schema' ), $object->label ) ];
                }
            }
        }

        $out = [];
        foreach ( $bases as [ $base, $what ] ) {
            $code = explode( '/', trim( (string) $base, '/' ) )[0];
            if ( in_array( $code, $codes, true ) ) {
                $out[] = [ $code, $what ];
            }
        }
        return $out;
    }

    private static function first_segment( string $url ): string {
        $home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        $path = (string) wp_parse_url( $url, PHP_URL_PATH );
        return 0 === strpos( $path, $home ) ? explode( '/', (string) substr( $path, strlen( $home ) ) )[0] : '';
    }
}
