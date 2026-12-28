<?php
/**
 * Test sites only: copied to mu-plugins by bin/e2e-translate-fixtures.php for e2e/translate.spec.js.
 *
 * Stands in for Google Translation, so no test can reach the real, billed API, and plays the third-party
 * code the spec needs. Does nothing unless ANCHOR_TOOLS_E2E is defined, and bin/ is not in the release ZIP.
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'ANCHOR_TOOLS_E2E' ) || ! ANCHOR_TOOLS_E2E ) {
	return;
}

// Last in line, so nothing can turn the answer back into a real request. "Translates" to upper case.
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( ! preg_match( '#^(?:translation|translate)\.googleapis\.com$#i', (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
		return $pre;
	}
	$body = json_decode( (string) ( $args['body'] ?? '' ), true );
	$rows = [];
	foreach ( (array) ( $body['q'] ?? [] ) as $text ) {
		$rows[] = [ 'translatedText' => preg_replace_callback( '/(<[^>]*>|&[#\w]+;)|([^<&]+)/u', static function ( $m ) {
			return isset( $m[2] ) ? mb_strtoupper( $m[2] ) : $m[0];
		}, $text ) ];
	}
	add_option( 'e2e_google_' . uniqid( '', true ), [ 'target' => $body['target'] ?? '', 'q' => $body['q'] ?? [] ], '', false );
	usleep( 300000 ); // About what the real one takes.
	return [
		'headers'  => [],
		'body'     => wp_json_encode( [ 'data' => [ 'translations' => $rows ] ] ),
		'response' => [ 'code' => 200, 'message' => 'OK' ],
		'cookies'  => [],
		'filename' => null,
	];
}, PHP_INT_MAX, 3 );

// What was "sent to Google" so far: /?e2e_google_log=1
add_action( 'init', static function () {
	if ( isset( $_GET['e2e_google_log'] ) ) {
		global $wpdb;
		wp_send_json( array_map( 'maybe_unserialize', $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'e2e\\_google\\_%' ORDER BY option_id" ) ) );
	}
} );

// A form plugin that answers in the same request.
add_shortcode( 'e2e_translate_form', static function () {
	if ( isset( $_POST['visitor_name'] ) ) {
		$name = sanitize_text_field( wp_unslash( $_POST['visitor_name'] ) );
		update_option( 'e2e_translate_saved', $name, false );
		return '<p id="thanks">Thank you, ' . esc_html( $name ) . '</p>';
	}
	return '<form method="post"><input name="visitor_name"><button>Send it</button></form><p id="last">' . esc_html( get_option( 'e2e_translate_saved', '' ) ) . '</p>';
} );

add_action( 'template_redirect', static function () {
	if ( is_page( 'translate-offsite' ) ) {
		wp_redirect( 'https://partner.example/landing/?from=us', 307 ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}
	if ( is_page( 'translate-unclosed' ) ) {
		ob_start( static function ( $html ) {
			return str_replace( '</body>', '<p id="late">Added by a plugin</p></body>', $html );
		} );
	}
	if ( is_page( 'translate-exit' ) ) {
		echo '<!DOCTYPE html><html lang="en"><head><title>Own template</title></head><body><p id="own">Printed by a template that exits</p></body></html>';
		exit;
	}
} );
