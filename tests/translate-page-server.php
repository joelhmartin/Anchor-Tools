<?php
/**
 * Router for PHP's built-in web server: a real WordPress with the real Translate module, for what can only be seen
 * from outside the process (running out of memory or time). Used by tests/test-translate-survival.php.
 *
 * Environment: AT_CONFIG (wp-tests-config.php), AT_PLUGIN (plugin directory). The path chooses the page.
 */

if ( PHP_SAPI !== 'cli-server' ) {
	exit;
}

$at_limit = ini_get( 'memory_limit' );
define( 'WP_MEMORY_LIMIT', $at_limit );
define( 'WP_MAX_MEMORY_LIMIT', $at_limit ); // So wp_raise_memory_limit() cannot help.
define( 'DISABLE_WP_CRON', true );
$_SERVER['HTTP_HOST'] = 'example.org';

$table_prefix = 'wptests_';
require getenv( 'AT_CONFIG' );
require dirname( getenv( 'AT_CONFIG' ) ) . '/includes/functions.php';

$at_page = static function ( string $path ): string {
	$size = [ '/large/' => 12000, '/huge/' => 60000, '/grows/' => 900 ][ $path ] ?? 3;
	$html = '<!DOCTYPE html><html lang="en"><body>';
	for ( $i = 0; $i < $size; $i++ ) {
		$html .= "<p>Paragraph <b>number</b> $i of $path</p>\n";
	}
	$html .= '</body></html>';
	if ( 0 === strpos( $path, '/enormous' ) ) { // Too much to collect, with our hreflang block in its head.
		$html = "<!DOCTYPE html><html lang=\"en\"><head><!-- anchor-translate:hreflang -->\n<link rel=\"alternate\" hreflang=\"es\" href=\"http://example.org/es$path\" />\n<!-- /anchor-translate:hreflang -->\n</head><body><p>" . str_repeat( 'x ', 2300000 ) . '</p></body></html>';
	}
	return $html;
};
if ( 0 !== strpos( $_SERVER['REQUEST_URI'], '/es/' ) ) {
	echo $at_page( $_SERVER['REQUEST_URI'] );
	return;
}

$at_consent = 0 === strpos( $_SERVER['REQUEST_URI'], '/es/consent' );
tests_add_filter( 'pre_option_anchor_schema_settings', static function () use ( $at_consent ) {
	return [ 'modules' => [ 'translate' => true, 'compliance' => $at_consent ], 'google_api_key' => 'test-key' ];
} );
tests_add_filter( 'pre_option_anchor_compliance_options', static function () {
	return [ '_rev' => 99, 'general' => [ 'enabled' => true ], 'advanced' => [ 'cache_friendly' => false ] ]; // So that a first visit is no-store.
} );
if ( 0 === strpos( $_SERVER['REQUEST_URI'], '/es/session' ) ) {
	tests_add_filter( 'init', 'session_start', 10, 0 ); // As some themes do on every page.
}
if ( $at_consent ) {
	ob_start( static function ( $html ) { // A page cache around everything, which looks at the constant.
		return $html . ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ? '<!-- not cached -->' : '<!-- cached -->' );
	} );
}
if ( '/es/consent-early-header/' === $_SERVER['REQUEST_URI'] ) {
	tests_add_filter( 'init', static function () {
		header( 'Cache-Control: private, max-age=0' ); // The banner replaces it later.
	} );
}
tests_add_filter( 'pre_option_anchor_translate_options', static function () {
	return [ 'enabled' => true, 'default_language' => 'en', 'languages' => "en:English\nes:Español" ];
} );
tests_add_filter( 'pre_option_anchor_translate_legacy_removed', static function () {
	return '1';
} );
tests_add_filter( 'anchor_translate_daily_character_limit', static function () {
	return 100000000;
} );
tests_add_filter( 'muplugins_loaded', static function () {
	require getenv( 'AT_PLUGIN' ) . 'anchor-tools.php';
} );
tests_add_filter( 'pre_handle_404', '__return_true' );
tests_add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$path = $_SERVER['REQUEST_URI'];
	if ( '/no-memory/' === $path ) {
		$eaten = [];
		while ( true ) {
			$eaten[] = str_repeat( 'x', 100000 ) . count( $eaten );
		}
	}
	if ( '/no-time/' === $path ) {
		set_time_limit( 1 );
		while ( true ) {
			md5( 'x' );
		}
	}
	if ( '/exits/' === $path ) {
		exit( 'Printed by code that gives up' );
	}
	$grow = '/grows/' === $path ? 30000 : 0; // Translations far longer than any estimate can expect.
	$rows = [];
	foreach ( json_decode( $args['body'], true )['q'] as $text ) {
		$rows[] = [ 'translatedText' => strtr( $text, [ 'Paragraph' => 'Párrafo' ] ) . str_repeat( ' x', $grow ) ];
	}
	return [ 'headers' => [], 'body' => wp_json_encode( [ 'data' => [ 'translations' => $rows ] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
}, PHP_INT_MAX, 3 );
tests_add_filter( 'template_redirect', static function () use ( $at_page ) {
	if ( '/stuck-buffer/' === $_SERVER['REQUEST_URI'] ) {
		ob_start( null, 0, 0 ); // Nobody may flush, clean or remove it.
	}
	if ( '/enormous-missing/' === $_SERVER['REQUEST_URI'] ) {
		http_response_code( 404 );
	}
	if ( '/session-own-header/' === $_SERVER['REQUEST_URI'] ) {
		header( 'Cache-Control: no-store, no-cache, must-revalidate' ); // The very value PHP sends.
	}
	if ( '/consent-own-header/' === $_SERVER['REQUEST_URI'] ) {
		header( 'Cache-Control: no-store' );
	}
	if ( '/consent-own-constant/' === $_SERVER['REQUEST_URI'] ) {
		define( 'DONOTCACHEPAGE', true );
	}
	echo $at_page( $_SERVER['REQUEST_URI'] );
	exit;
}, 0 );

require ABSPATH . 'wp-settings.php';
wp();
do_action( 'template_redirect' );
