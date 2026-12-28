<?php
/**
 * Anchor Translate — the robots and canonical values of the current page, noted as core and SEO plugins compute
 * them.
 *
 * Every filter here hands its value on untouched. Nothing is buffered: PHP closes output buffers by position, so
 * one of ours around wp_head would take another plugin's place.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Head_Signals {

    /** filter => [ who prints it, what it carries ]. Names and types checked against each plugin's source. */
    const FILTERS = [
        'wp_robots'                          => [ 'core', 'robots' ],
        'wpseo_robots'                       => [ 'yoast', 'robots' ],            // String; false for none at all.
        'wpseo_robots_array'                 => [ 'yoast', 'robots' ],
        'wpseo_canonical'                    => [ 'yoast', 'canonical' ],
        'rank_math/frontend/robots'          => [ 'rankmath', 'robots' ],
        'rank_math/frontend/canonical'       => [ 'rankmath', 'canonical' ],
        'aioseo_robots_meta'                 => [ 'aioseo', 'robots' ],
        'aioseo_canonical_url'               => [ 'aioseo', 'canonical' ],
        'seopress_titles_robots'             => [ 'seopress', 'html' ],           // The whole tag.
        'seopress_titles_canonical'          => [ 'seopress', 'html' ],
        'the_seo_framework_meta_render_data' => [ 'tsf', 'tags' ],                // Every tag it prints.
    ];

    /** @var array source => whether it says noindex. */
    private $noindex = [];
    /** @var array source => canonical URL. */
    private $canonicals = [];

    public function hook(): void {
        foreach ( self::FILTERS as $filter => [ $source, $kind ] ) {
            add_filter(
                $filter,
                function ( $value ) use ( $source, $kind ) {
                    // Yoast answers for other posts too (related posts, sitemaps).
                    if ( 'yoast' !== $source || doing_action( 'wp_head' ) ) {
                        $this->note( $source, $kind, $value );
                    }
                    return $value;
                },
                PHP_INT_MAX
            );
        }
    }

    public function noindex(): bool {
        return in_array( true, $this->noindex, true );
    }

    /** @return string[] */
    public function canonicals(): array {
        return array_values( $this->canonicals );
    }

    private function note( string $source, string $kind, $value ): void {
        if ( 'robots' === $kind ) {
            $this->noindex[ $source ] = self::says_noindex( $value );
        } elseif ( 'canonical' === $kind ) {
            unset( $this->canonicals[ $source ] );
            if ( is_string( $value ) && '' !== $value ) {
                $this->canonicals[ $source ] = $value;
            }
        } elseif ( 'html' === $kind ) {
            $tag = new WP_HTML_Tag_Processor( (string) $value );
            while ( $tag->next_tag() ) {
                $this->note_tag( $source, [ 'name' => $tag->get_attribute( 'name' ), 'content' => $tag->get_attribute( 'content' ), 'rel' => $tag->get_attribute( 'rel' ), 'href' => $tag->get_attribute( 'href' ) ] );
            }
        } else {
            foreach ( (array) $value as $data ) {
                $this->note_tag( $source, (array) ( $data['attributes'] ?? [] ) );
            }
        }
    }

    private function note_tag( string $source, array $attributes ): void {
        if ( 'robots' === ( $attributes['name'] ?? null ) ) {
            $this->note( $source, 'robots', $attributes['content'] ?? '' );
        } elseif ( 'canonical' === ( $attributes['rel'] ?? null ) ) {
            $this->note( $source, 'canonical', $attributes['href'] ?? '' );
        }
    }

    /** @param mixed $value A directive string, or an array of directives as core and the plugins shape them. */
    public static function says_noindex( $value ): bool {
        if ( false === $value ) {
            return true; // Yoast's way of saying noindex, nofollow.
        }
        if ( ! is_array( $value ) ) {
            return (bool) preg_match( '/(?:^|,)\s*(?:noindex|none)\s*(?:,|$)/i', (string) $value );
        }
        foreach ( $value as $key => $directive ) {
            if ( ( ( 'noindex' === $key || 'none' === $key ) && $directive ) || 'noindex' === $directive || ( is_int( $key ) && 'none' === $directive ) ) {
                return true;
            }
        }
        return false;
    }
}
