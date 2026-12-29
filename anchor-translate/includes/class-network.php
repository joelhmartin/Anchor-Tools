<?php
/**
 * Anchor Translate — which site of a network a path belongs to.
 *
 * In a network with sites in sub-directories, /practice/ on the main site's host is another WordPress site: its
 * Spanish pages are at /practice/es/, not /es/practice/, and only if it is translated into Spanish itself.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Network {

    /** @var array first part of a path => [ site id, its home path, its languages or null when it has none ] */
    private $sites = [];

    /**
     * @param string $path An absolute path on this site's host.
     * @return array|null [ home path, Anchor_Translate_Language|null ] of the other site it is on. Null when it is on this one.
     */
    public function other_site( string $path ): ?array {
        if ( ! is_multisite() || is_subdomain_install() ) {
            return null;
        }
        // As WordPress itself looks for the site: one part deeper than the network.
        $depth = 1 + count( array_filter( explode( '/', get_network()->path ), 'strlen' ) );
        $first = implode( '/', array_slice( explode( '/', trim( $path, '/' ) ), 0, $depth ) );
        if ( ! isset( $this->sites[ $first ] ) ) {
            $this->sites[ $first ] = self::describe( get_site_by_path( get_site()->domain, "/$first/", $depth ) );
        }
        [ $id, $home_path, $language ] = $this->sites[ $first ];
        return 0 === $id || get_current_blog_id() === $id ? null : [ $home_path, $language ];
    }

    /** @param WP_Site|false $site */
    private static function describe( $site ): array {
        if ( ! $site ) {
            return [ 0, '/', null ];
        }
        $id        = (int) $site->blog_id;
        $home_path = rtrim( (string) wp_parse_url( get_home_url( $id, '/' ), PHP_URL_PATH ), '/' ) . '/';
        return [ $id, $home_path, self::is_translated( $site ) ? new Anchor_Translate_Language( (array) get_blog_option( $id, Anchor_Translate_Module::OPTION_KEY ) + Anchor_Translate_Module::DEFAULTS ) : null ];
    }

    private static function is_translated( WP_Site $site ): bool {
        $id     = (int) $site->blog_id;
        $plugin = plugin_basename( ANCHOR_TOOLS_PLUGIN_FILE );
        return ! $site->archived && ! $site->deleted && ! $site->spam
            && ( isset( get_site_option( 'active_sitewide_plugins', [] )[ $plugin ] ) || in_array( $plugin, (array) get_blog_option( $id, 'active_plugins', [] ), true ) )
            && ! empty( get_blog_option( $id, Anchor_Schema_Admin::OPTION_KEY, [] )['modules']['translate'] )
            && ! empty( get_blog_option( $id, Anchor_Translate_Module::OPTION_KEY, [] )['enabled'] );
    }
}
