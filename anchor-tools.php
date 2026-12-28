<?php
/**
 * Plugin Name: Anchor Tools
 * Description: A set of tools provided by Anchor Corps. Lightweight Mega Menu, Popups, schema, galleries, forms, and content utilities.
 * Version: 3.55.0
 * Author: Anchor Corps
 * Text Domain: anchor-tools
 */

use Dotenv\Dotenv;
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ANCHOR_TOOLS_PLUGIN_FILE', __FILE__ );
define( 'ANCHOR_TOOLS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ANCHOR_TOOLS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );


if ( ! defined( 'ANCHOR_SCHEMA_VERSION' ) ) {
    define( 'ANCHOR_SCHEMA_VERSION', '1.0.3' );
}
if ( ! defined( 'ANCHOR_SCHEMA_DIR' ) ) {
    define( 'ANCHOR_SCHEMA_DIR', ANCHOR_TOOLS_PLUGIN_DIR );
}
if ( ! defined( 'ANCHOR_SCHEMA_URL' ) ) {
    define( 'ANCHOR_SCHEMA_URL', ANCHOR_TOOLS_PLUGIN_URL );
}

/**
 * Declare WooCommerce HPOS (custom order tables) compatibility.
 *
 * Registered at file scope (NOT inside the priority-25 module bootstrap) because
 * `before_woocommerce_init` can fire before that bootstrap. Self-no-ops when
 * WooCommerce / the FeaturesUtil class is absent.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            ANCHOR_TOOLS_PLUGIN_FILE,
            true
        );
    }
} );

$acg_autoload = ANCHOR_TOOLS_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $acg_autoload ) ) {
    require_once $acg_autoload;
}

if ( class_exists( Dotenv::class ) && file_exists( ANCHOR_TOOLS_PLUGIN_DIR . '.env' ) ) {
    $dotenv = Dotenv::createImmutable( ANCHOR_TOOLS_PLUGIN_DIR );
    $dotenv->safeLoad();
    
}

if ( ! class_exists( 'Anchor_Asset_Loader' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-asset-loader.php';
}
if ( ! class_exists( 'Anchor_Icons' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-icons.php';
}
if ( ! class_exists( 'Anchor_Monaco' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-monaco.php';
}
if ( ! class_exists( 'Anchor_Vimeo_Api' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/vimeo/class-anchor-vimeo-api.php';
}
add_filter( 'wp_default_autoload_value', [ 'Anchor_Vimeo_Api', 'default_autoload' ], 10, 2 );
if ( ! class_exists( 'Anchor_Email_Tokens' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-email-tokens.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-email-sanitizer.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-email-shell.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-email-kit.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-mail-log.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-mail-log-mailgun.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-mail-log-admin.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/email/class-anchor-mail-log-import.php';
}
if ( ! class_exists( 'Anchor_Groups' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-groups.php';
}
if ( ! class_exists( 'Anchor_Schema_Logger' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-schema-logger.php';
}
if ( ! class_exists( 'Anchor_Preview_CSS' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-preview-css.php';
}
if ( ! class_exists( 'Anchor_Schema_Helper' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-schema-helper.php';
}
if ( ! class_exists( 'Anchor_Settings_Page' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-settings-page.php';
}
if ( ! class_exists( 'Anchor_Schema_Admin' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-schema-admin.php';
}
if ( ! class_exists( 'Anchor_Schema_Render' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-schema-render.php';
}
if ( ! class_exists( 'Anchor_Reviews_Google_Provider' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-reviews-provider-google.php';
}
if ( ! class_exists( 'Anchor_Reviews_Manager' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/class-anchor-reviews.php';
}
if ( ! class_exists( 'Anchor_Builder_Shell' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/builder/class-anchor-builder-device-toolbar.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/builder/class-anchor-builder-preset-picker.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/builder/class-anchor-builder-shell.php';
}
if ( ! class_exists( 'Anchor_OAuth_Connector' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-secret-box.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/providers.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-oauth-connector.php';
}
if ( ! class_exists( 'Anchor_Sheet_Adapters' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/interface-anchor-sheet-adapter.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-sheet-adapters.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-sheet-google.php';
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-sheet-excel.php';
}
if ( ! class_exists( 'Anchor_Connectors_Admin' ) ) {
    require_once ANCHOR_TOOLS_PLUGIN_DIR . 'includes/connectors/class-anchor-connectors-admin.php';
}

if ( class_exists( PucFactory::class ) ) {
    $anchor_tools_update = PucFactory::buildUpdateChecker(
        'https://github.com/joelhmartin/Anchor-Tools/',
        __FILE__,
        'anchor-tools'
    );
    $anchor_tools_update->setBranch( 'main' );

    $anchor_tools_token = $_ENV['GITHUB_ACCESS_TOKEN']
        ?? getenv( 'GITHUB_ACCESS_TOKEN' )
        ?: ( defined( 'GITHUB_ACCESS_TOKEN' ) ? GITHUB_ACCESS_TOKEN : null );

    if ( $anchor_tools_token ) {
        $anchor_tools_update->setAuthentication( $anchor_tools_token );
    }

    $anchor_tools_directory_name  = basename( rtrim( ANCHOR_TOOLS_PLUGIN_DIR, '/\\' ) );
    $anchor_tools_package_name    = ( 'Anchor-Tools' === $anchor_tools_directory_name ) ? 'anchor-tools-Anchor-Tools.zip' : 'anchor-tools.zip';
    $anchor_tools_package_pattern = '/^' . preg_quote( $anchor_tools_package_name, '/' ) . '$/';

    $anchor_tools_vcs = method_exists( $anchor_tools_update, 'getVcsApi' ) ? $anchor_tools_update->getVcsApi() : null;
    if ( $anchor_tools_vcs && method_exists( $anchor_tools_vcs, 'enableReleaseAssets' ) ) {
        $anchor_tools_vcs->enableReleaseAssets(
            $anchor_tools_package_pattern,
            \YahnisElsts\PluginUpdateChecker\v5p6\Vcs\Api::REQUIRE_RELEASE_ASSETS
        );
    }

    add_filter(
        'puc_vcs_update_detection_strategies-anchor-tools',
        function( $strategies ) {
            $release_strategy = \YahnisElsts\PluginUpdateChecker\v5p6\Vcs\Api::STRATEGY_LATEST_RELEASE;

            if ( isset( $strategies[ $release_strategy ] ) ) {
                return array( $release_strategy => $strategies[ $release_strategy ] );
            }

            return $strategies;
        }
    );
}

add_action(
    'init',
    function() {
        load_plugin_textdomain( 'anchor-schema', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }
);

add_filter(
    'plugin_action_links_' . plugin_basename( __FILE__ ),
    function( $links ) {
        $settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=anchor-schema' ) ) . '">' . __( 'Settings', 'anchor-schema' ) . '</a>';
        array_unshift( $links, $settings_link );
        return $links;
    }
);

add_action(
    'plugins_loaded',
    function() {
        if ( is_admin() && class_exists( 'Anchor_Settings_Page' ) ) {
            new Anchor_Settings_Page();
        }
        if ( is_admin() && class_exists( 'Anchor_Schema_Admin' ) ) {
            new Anchor_Schema_Admin();
        }
        if ( is_admin() && class_exists( 'Anchor_Connectors_Admin' ) ) {
            new Anchor_Connectors_Admin();
        }
        if ( is_admin() && class_exists( 'Anchor_Preview_CSS' ) ) {
            new Anchor_Preview_CSS();
        }
        if ( class_exists( 'Anchor_Schema_Render' ) ) {
            new Anchor_Schema_Render();
        }
        if ( class_exists( 'Anchor_Reviews_Manager' ) ) {
            new Anchor_Reviews_Manager();
        }
    }
);


if ( ! function_exists( 'anchor_tools_get_available_modules' ) ) {
    /**
     * Return bundled Anchor Tools submodules.
     *
     * @return array
     */
    function anchor_tools_get_available_modules() {
        return [
            'social_feed' => [
                'label'       => __( 'Anchor Social Feed', 'anchor-schema' ),
                'description' => __( 'Display curated social feeds via shortcode.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-social-feed/anchor-social-feed.php',
                'class'       => 'Anchor_Social_Feed_Module',
            ],
            'mega_menu' => [
                'label'       => __( 'Anchor Mega Menu', 'anchor-schema' ),
                'description' => __( 'Create reusable mega menu snippets.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-mega-menu/anchor-mega-menu.php',
                'class'       => 'Anchor_Mega_Menu_Module',
            ],
            'events_manager' => [
                'label'       => __( 'Anchor Events Manager', 'anchor-schema' ),
                'description' => __( 'Manage events, calendars, and registrations.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-events-manager/anchor-events-manager.php',
                'class'       => '\\Anchor\\Events\\Module',
            ],
            'store_locator' => [
                'label'       => __( 'Anchor Store Locator', 'anchor-schema' ),
                'description' => __( 'Add a map-based store locator with search and proximity filtering.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-store-locator/anchor-store-locator.php',
                'class'       => '\\Anchor\\StoreLocator\\Module',
            ],
            'webinars' => [
                'label'       => __( 'Anchor Webinars', 'anchor-schema' ),
                'description' => __( 'Publish gated webinars with Vimeo watch tracking.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-webinars/anchor-webinars.php',
                'class'       => '\\Anchor\\Webinars\\Module',
            ],
            'universal_popups' => [
                'label'       => __( 'Anchor Universal Popups', 'anchor-schema' ),
                'description' => __( 'Build reusable HTML/video popups with triggers.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-universal-popups/anchor-universal-popups.php',
                'class'       => 'Anchor_Universal_Popups_Module',
            ],
            'shortcodes' => [
                'label'       => __( 'Anchor Shortcodes', 'anchor-schema' ),
                'description' => __( 'Manage general business info + custom shortcodes.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-shortcodes/anchor-shortcodes.php',
                'class'       => 'Anchor_Shortcodes_Module',
            ],
            'site_config' => [
                'label'       => __( 'Anchor Site Config', 'anchor-schema' ),
                'description' => __( 'Brand colors, fonts, logos, business info, hours, social links + custom shortcodes. Replaces Anchor Shortcodes.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-site-config/anchor-site-config.php',
                'class'       => 'Anchor_Site_Config_Module',
            ],
            'video_slider' => [
                'label'       => __( 'Anchor Gallery', 'anchor-schema' ),
                'description' => __( 'Create galleries with slider, grid, carousel, masonry, and logo marquee layouts.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-gallery/anchor-gallery.php',
                'class'       => 'Anchor_Gallery_Module',
            ],
            'quick_edit' => [
                'label'       => __( 'Anchor Quick Edit', 'anchor-schema' ),
                'description' => __( 'Quick Edit fields for Yoast SEO and featured image editing.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-quick-edit/anchor-quick-edit.php',
                'class'       => 'Anchor_Quick_Edit_Module',
            ],
            'ctm_forms' => [
                'label'       => __( 'Anchor CTM Forms', 'anchor-schema' ),
                'description' => __( 'Create custom forms that submit to CallTrackingMetrics FormReactors.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-ctm-forms/anchor-ctm-forms.php',
                'class'       => 'Anchor_CTM_Forms_Module',
            ],
            'code_snippets' => [
                'label'       => __( 'Anchor Code Snippets', 'anchor-schema' ),
                'description' => __( 'Insert code snippets into header, body, or footer globally or per page.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-code-snippets/anchor-code-snippets.php',
                'class'       => 'Anchor_Code_Snippets_Module',
            ],
            'blocks' => [
                'label'       => __( 'Anchor Blocks', 'anchor-schema' ),
                'description' => __( 'Reusable HTML/CSS/JS content blocks placed via shortcode. From a button to a full-width section.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-blocks/anchor-blocks.php',
                'class'       => 'Anchor_Blocks_Module',
            ],
            'page_editor' => [
                'label'       => __( 'Anchor Page Editor', 'anchor-schema' ),
                'description' => __( 'Monaco raw-HTML page editor with per-page CSS/JS and an AI assistant (the Anchor Framework editor, for any theme). Replaces the block editor on pages and posts.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-page-editor/anchor-page-editor.php',
                'class'       => 'Anchor_Page_Editor_Module',
            ],
            'optimize' => [
                'label'       => __( 'Anchor Optimize', 'anchor-schema' ),
                'description' => __( 'Local image compression + WebP/AVIF conversion on upload. No external APIs.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-optimize/anchor-optimize.php',
                'class'       => 'Anchor_Optimize_Module',
            ],
            'post_display' => [
                'label'       => __( 'Anchor Post Display', 'anchor-schema' ),
                'description' => __( 'Search forms and post grids with AJAX live search and pagination.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-post-display/anchor-post-display.php',
                'class'       => 'Anchor_Post_Display_Module',
            ],
            'reviews_display' => [
                'label'       => __( 'Anchor Reviews Display', 'anchor-schema' ),
                'description' => __( 'Display Google Reviews with slider, grid, masonry, and list layouts.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-reviews/anchor-reviews.php',
                'class'       => 'Anchor_Reviews_Display_Module',
            ],
            'accessibility' => [
                'label'       => __( 'Anchor Accessibility', 'anchor-schema' ),
                'description' => __( 'Floating accessibility toolbar with font sizing, contrast, grayscale, and more.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-accessibility/anchor-accessibility.php',
                'class'       => 'Anchor_Accessibility_Module',
            ],
            'translate' => [
                'label'       => __( 'Anchor Translate', 'anchor-schema' ),
                'description' => __( 'Every page in more languages at its own address (/es/about/), translated on the server with the Google Cloud Translation API and kept up to date with the English page.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/anchor-translate.php',
                'class'       => 'Anchor_Translate_Module',
            ],
            'locations' => [
                'label'       => __( 'Anchor Locations', 'anchor-schema' ),
                'description' => __( 'Service-area & service-location pages with a linked Google map, hierarchy, and internal linking.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-locations/anchor-locations.php',
                'class'       => '\\Anchor\\Locations\\Module',
            ],
            'compliance' => [
                'label'       => __( 'Anchor Compliance', 'anchor-schema' ),
                'description' => __( 'Geo-aware cookie consent banner, script blocking, Google Consent Mode v2, consent records, and privacy requests.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-compliance/anchor-compliance.php',
                'class'       => 'Anchor_Compliance_Module',
            ],
            'courses' => [
                'label'       => __( 'Anchor Courses', 'anchor-schema' ),
                'description' => __( 'Courses, lessons, quizzes, progress, CE credits, and certificates.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-courses/anchor-courses.php',
                'class'       => '\\Anchor\\Courses\\Module',
            ],
            'agreements' => [
                'label'       => __( 'Anchor Agreements', 'anchor-schema' ),
                'description' => __( 'Require a signed agreement (drawn or generated signature) at WooCommerce checkout.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-agreements/anchor-agreements.php',
                'class'       => '\\Anchor\\Agreements\\Module',
            ],
            'announcements' => [
                'label'       => __( 'Anchor Announcements', 'anchor-schema' ),
                'description' => __( 'Compose and send tracked email announcements to filtered audiences.', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-announcements/anchor-announcements.php',
                'class'       => '\\Anchor\\Announcements\\Module',
            ],
            'shipping' => [
                'label'       => __( 'Anchor Shipping', 'anchor-schema' ),
                'description' => __( 'Carrier labels and tracking for WooCommerce orders (UPS first).', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-shipping/anchor-shipping.php',
                'class'       => '\\Anchor\\Shipping\\Module',
            ],
            'library' => [
                'label'       => __( 'Anchor Library', 'anchor-schema' ),
                'description' => __( 'Private member documents, videos and links with folder permissions (the Anchor Private File Manager, built in) and a read-only REST API for the member app. Enable this module first, then deactivate the old plugin (it waits behind a notice until you do).', 'anchor-schema' ),
                'path'        => ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-library/anchor-library.php',
                'class'       => '\\Anchor\\Library\\Module',
            ],
        ];
    }
}

if ( ! function_exists( 'anchor_tools_is_module_enabled' ) ) {
    /**
     * Determine if a module is enabled via settings.
     *
     * @param string $module_key
     * @return bool
     */
    function anchor_tools_is_module_enabled( $module_key ) {
        $settings = get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
        if ( empty( $settings['modules'] ) || ! is_array( $settings['modules'] ) ) {
            return false;
        }
        if ( ! array_key_exists( $module_key, $settings['modules'] ) ) {
            return false;
        }
        return (bool) $settings['modules'][ $module_key ];
    }
}

if ( ! function_exists( 'anchor_tools_bootstrap_modules' ) ) {
    /**
     * Load enabled modules and instantiate their classes.
     *
     * @return void
     */
    function anchor_tools_bootstrap_modules() {
        $modules = anchor_tools_get_available_modules();
        foreach ( $modules as $key => $module ) {
            if ( ! anchor_tools_is_module_enabled( $key ) ) {
                continue;
            }

            if ( isset( $module['setup'] ) && is_callable( $module['setup'] ) ) {
                call_user_func( $module['setup'] );
            }

            if ( isset( $module['path'] ) && file_exists( $module['path'] ) ) {
                require_once $module['path'];
            }

            if ( isset( $module['class'] ) && class_exists( $module['class'] ) ) {
                new $module['class']();
            }

            if ( isset( $module['loader'] ) && is_callable( $module['loader'] ) ) {
                call_user_func( $module['loader'] );
            }
        }
    }

    add_action( 'plugins_loaded', 'anchor_tools_bootstrap_modules', 25 );
}

/*
 * Anchor Announcements housekeeping that must work while the module is OFF (its
 * own code is not loaded then), so it lives here in core:
 *  - the tick is unscheduled on the request that switches the module off, and on
 *    plugin deactivation (uninstall.php clears it again by literal name);
 *  - mail already sent contains unsubscribe/open/click links that must keep
 *    working, so the tracking endpoints are registered whenever the module has
 *    ever created its tables, even if the module is disabled.
 */
if ( ! function_exists( 'anchor_tools_announcements_clear_tick' ) ) {
    /** Unschedule the announcements queue tick (literal hook name: no module code needed). */
    function anchor_tools_announcements_clear_tick() {
        wp_clear_scheduled_hook( 'anchor_announcements_tick' );
    }

    /**
     * update_option_{anchor_schema_settings} listener, same pattern as Anchor Compliance.
     *
     * @param mixed $old_value Previous settings.
     * @param mixed $value     New settings.
     */
    function anchor_tools_announcements_maybe_clear_tick( $old_value, $value ) {
        if ( ! empty( $old_value['modules']['announcements'] ) && empty( $value['modules']['announcements'] ) ) {
            anchor_tools_announcements_clear_tick();
        }
    }

    add_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, 'anchor_tools_announcements_maybe_clear_tick', 10, 2 );
    register_deactivation_hook( ANCHOR_TOOLS_PLUGIN_FILE, 'anchor_tools_announcements_clear_tick' );

    add_action(
        'plugins_loaded',
        static function () {
            if ( ! anchor_tools_is_module_enabled( 'announcements' ) && get_option( 'anchor_announcements_db_version' ) && class_exists( '\\Anchor\\Announcements\\Tracking\\Endpoints' ) ) {
                new \Anchor\Announcements\Tracking\Endpoints();
            }
        },
        26
    );
}

/**
 * Agreements: unschedule the abandoned-signature cleanup (and reset the rewrite flush) when the module is switched off
 * (literal hook name, so no module code is needed while it is off) and on deactivation.
 */
if ( ! function_exists( 'anchor_tools_agreements_clear_cleanup' ) ) {
    function anchor_tools_agreements_clear_cleanup() {
        wp_clear_scheduled_hook( 'anchor_agreements_cleanup' );
        // Forget the rewrite flush too, so switching the module back on re-adds /signed-agreement/.
        delete_option( 'anchor_agreements_rewrite_version' );
    }

    /**
     * @param mixed $old_value Previous settings.
     * @param mixed $value     New settings.
     */
    function anchor_tools_agreements_maybe_clear_cleanup( $old_value, $value ) {
        if ( ! empty( $old_value['modules']['agreements'] ) && empty( $value['modules']['agreements'] ) ) {
            anchor_tools_agreements_clear_cleanup();
        }
    }

    add_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, 'anchor_tools_agreements_maybe_clear_cleanup', 10, 2 );
    register_deactivation_hook( ANCHOR_TOOLS_PLUGIN_FILE, 'anchor_tools_agreements_clear_cleanup' );
}

/**
 * Library: unschedule the prune/storage-check events when the module is switched off (literal hook names, so no module
 * code is needed while it is off) and on plugin deactivation. The module re-schedules them on the next load once on.
 * Note: if the old Anchor Private File Manager plugin is the active owner at that moment it re-creates its own on its
 * next load, so a rollback to the plugin needs no manual step.
 */
if ( ! function_exists( 'anchor_tools_library_clear_events' ) ) {
    function anchor_tools_library_clear_events() {
        wp_clear_scheduled_hook( 'anchor_fm_prune_resume' );
        wp_clear_scheduled_hook( 'anchor_fm_storage_check' );
    }

    /**
     * @param mixed $old_value Previous settings.
     * @param mixed $value     New settings.
     */
    function anchor_tools_library_maybe_clear_events( $old_value, $value ) {
        if ( ! empty( $old_value['modules']['library'] ) && empty( $value['modules']['library'] ) ) {
            anchor_tools_library_clear_events();
        }
    }

    add_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, 'anchor_tools_library_maybe_clear_events', 10, 2 );
    register_deactivation_hook( ANCHOR_TOOLS_PLUGIN_FILE, 'anchor_tools_library_clear_events' );
}

/**
 * Translate: when the module is switched off or the plugin deactivated, unschedule the daily phrase clean-up and purge
 * the page caches, which would go on serving /es/ pages and hreflang links. Literal names and one file, so the module
 * itself is not loaded while it is off. The module re-schedules the clean-up on the next load once on.
 */
if ( ! function_exists( 'anchor_tools_translate_stopped' ) ) {
    function anchor_tools_translate_stopped() {
        wp_clear_scheduled_hook( 'anchor_translate_prune_phrases' );
        $options = (array) get_option( 'anchor_translate_options', array() );
        if ( ! empty( $options['enabled'] ) && ! has_action( 'shutdown', 'anchor_tools_translate_purge_pages' ) ) {
            // At the end of the request: before it, the plugin still counts as active and a visit would fill the cache again.
            add_action( 'shutdown', 'anchor_tools_translate_purge_pages' );
        }
    }

    function anchor_tools_translate_purge_pages() {
        require_once ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/includes/class-cache-purger.php';
        Anchor_Translate_Cache_Purger::purge_everything();
    }

    /**
     * @param mixed $old_value Previous settings.
     * @param mixed $value     New settings.
     */
    function anchor_tools_translate_maybe_stopped( $old_value, $value ) {
        if ( ! empty( $old_value['modules']['translate'] ) && empty( $value['modules']['translate'] ) ) {
            anchor_tools_translate_stopped();
        }
    }

    add_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, 'anchor_tools_translate_maybe_stopped', 10, 2 );
    register_deactivation_hook( ANCHOR_TOOLS_PLUGIN_FILE, 'anchor_tools_translate_stopped' );
}

/**
 * Shipping: unschedule the tracking poll when the module is switched off (literal hook/group names, so no module
 * code is needed while it is off) and on plugin deactivation. The module re-creates it on the next admin visit once on.
 */
if ( ! function_exists( 'anchor_tools_shipping_clear_poll' ) ) {
    function anchor_tools_shipping_clear_poll() {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'anchor_shipping_poll_tracking', array(), 'anchor-shipping' );
        }
    }

    /**
     * @param mixed $old_value Previous settings.
     * @param mixed $value     New settings.
     */
    function anchor_tools_shipping_maybe_clear_poll( $old_value, $value ) {
        if ( ! empty( $old_value['modules']['shipping'] ) && empty( $value['modules']['shipping'] ) ) {
            anchor_tools_shipping_clear_poll();
        }
    }

    add_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, 'anchor_tools_shipping_maybe_clear_poll', 10, 2 );
    register_deactivation_hook( ANCHOR_TOOLS_PLUGIN_FILE, 'anchor_tools_shipping_clear_poll' );
}
