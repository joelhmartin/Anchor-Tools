<?php
/**
 * Fixtures for e2e/translate.spec.js. Run with: wp eval-file bin/e2e-translate-fixtures.php
 *
 * Safe to run again: pages are found by slug, and stored translations are dropped so the next visit is a
 * first visit. Needs define( 'ANCHOR_TOOLS_E2E', true ), which only test sites have.
 */

if ( ! defined( 'ANCHOR_TOOLS_E2E' ) || ! ANCHOR_TOOLS_E2E ) {
	WP_CLI::error( 'ANCHOR_TOOLS_E2E is not defined: refusing to put a Google stub on this site.' );
}

// The stub goes in first: from here on nothing can reach the real API.
wp_mkdir_p( WPMU_PLUGIN_DIR );
if ( ! copy( __DIR__ . '/e2e-translate-mu-plugin.php', WPMU_PLUGIN_DIR . '/anchor-e2e-translate.php' ) ) {
	WP_CLI::error( 'Could not install the Google stub.' );
}

$at_page = static function ( $slug, $title, $content, $type = 'page' ) {
	$found = get_posts( [ 'post_type' => $type, 'name' => $slug, 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ] );
	$id    = wp_insert_post( [ 'ID' => $found[0] ?? 0, 'post_type' => $type, 'post_name' => $slug, 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish' ], true );
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( $id );
	}
	return $id;
};

$at_page( 'translate-basic', 'Our clinic', '[anchor_translate_switcher style="text"]<p id="hello">Call <strong>today</strong> for a free visit</p><p><a id="next" href="/translate-form/">Write to us</a></p>' );
$at_page( 'translate-form', 'Write to us', '[e2e_translate_form]' );
$at_page( 'translate-booking', 'Book a visit', '[e2e_translate_booking]' );
$at_page( 'translate-offsite', 'Partner', 'Never seen' );
$at_page( 'translate-unclosed', 'Open buffer', '<p id="hello">Still complete</p>' );
$at_page( 'translate-exit', 'Own template', 'Never seen' );
$at_renamed = $at_page( 'translate-new-name', 'Renamed article', '<p>Moved here</p>', 'post' );
delete_post_meta( $at_renamed, '_wp_old_slug' );
add_post_meta( $at_renamed, '_wp_old_slug', 'translate-old-name' );

// A popup and a mega menu: their HTML is data for a script. The popup's own page only, not every page of the site.
$at_page( 'translate-snippets', 'Popup and menu', '<p id="hello">Popup and menu below</p><p><button class="e2e-translate-popup" type="button">Offer</button> <a class="e2e-translate-menu" href="#menu">Services</a></p>' );
$at_snippets = [
	'anchor_popup'        => [ 'up_', [
		'html'          => '<div id="popup-text">Free <strong>checkup</strong> today <a href="/translate-form/">Write to us</a></div>',
		'trigger_type'  => 'class',
		'trigger_value' => 'e2e-translate-popup',
		'scope_mode'    => 'include',
		'include_urls'  => '/translate-snippets/',
	] ],
	'anchor_mega_snippet' => [ 'mm_', [
		'html'          => '<ul id="menu-text"><li><a href="/translate-basic/">Dental implants</a></li></ul>',
		'trigger_class' => 'e2e-translate-menu',
	] ],
];
foreach ( $at_snippets as $at_type => [ $at_prefix, $at_meta ] ) {
	$at_id = $at_page( 'translate-snippet', 'E2E translate', '', $at_type );
	foreach ( $at_meta + [ 'css' => '.free-checkup{color:#123456}', 'js' => 'window.e2eSnippet = "Free checkup today";' ] as $at_key => $at_value ) {
		update_post_meta( $at_id, $at_prefix . $at_key, $at_value );
	}
}
$at_page( 'translate-noindex', 'Not for search engines', 'Never listed' );
update_post_meta( get_page_by_path( 'translate-noindex' )->ID, '_yoast_wpseo_meta-robots-noindex', '1' );

$at_settings                         = (array) get_option( 'anchor_schema_settings', [] );
$at_settings['modules']['translate'] = true;
$at_settings['modules']['universal_popups'] = true;
$at_settings['modules']['mega_menu']        = true;
$at_settings['google_api_key']       = ( $at_settings['google_api_key'] ?? '' ) ?: 'e2e-not-a-key';
update_option( 'anchor_schema_settings', $at_settings, false );
update_option( 'anchor_translate_options', [
	'enabled'           => true,
	'default_language'  => 'en',
	'languages'         => "en:English\nes:Español",
	'exclude_selectors' => '',
	'preserve_phrases'  => '',
], false );

global $wpdb;
$wpdb->suppress_errors( true ); // The tables appear on the first visit.
$wpdb->query( "DELETE FROM {$wpdb->prefix}anchor_translate_phrases" );
$wpdb->query( "DELETE FROM {$wpdb->prefix}anchor_translate_ledger" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'e2e\\_google\\_%'" );
delete_option( 'anchor_translate_breaker' );
delete_option( 'e2e_translate_saved' );

WP_CLI::log( 'Translate fixtures ready.' );
