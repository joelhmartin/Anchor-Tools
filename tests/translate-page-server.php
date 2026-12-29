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
define( 'WP_DEBUG_DISPLAY', false ); // As in production: with display_errors off PHP answers a fatal error with a 500.
$_SERVER['HTTP_HOST'] = 'example.org';

$table_prefix = 'wptests_';
require getenv( 'AT_CONFIG' );
require dirname( getenv( 'AT_CONFIG' ) ) . '/includes/functions.php';

$at_page = static function ( string $path ): string {
	$size = [ '/large/' => 20000, '/huge/' => 60000, '/grows/' => 900, '/grows-less/' => 900 ][ $path ] ?? 3;
	$html = '<!DOCTYPE html><html lang="en"><body>';
	for ( $i = 0; $i < $size; $i++ ) {
		$html .= "<p>Paragraph <b>number</b> $i of $path</p>\n";
	}
	$html .= '</body></html>';
	if ( strpos( $path, '-linked/' ) ) { // With our hreflang block in its head.
		$html = str_replace( '<body>', "<head><!-- anchor-translate:hreflang -->\n<link rel=\"alternate\" hreflang=\"es\" href=\"http://example.org/es$path\" />\n<!-- /anchor-translate:hreflang -->\n</head><body>", $html );
	}
	if ( 0 === strpos( $path, '/enormous' ) ) { // Too much to collect, with our hreflang block in its head.
		$html = "<!DOCTYPE html><html lang=\"en\"><head><!-- anchor-translate:hreflang -->\n<link rel=\"alternate\" hreflang=\"es\" href=\"http://example.org/es$path\" />\n<!-- /anchor-translate:hreflang -->\n</head><body><p>" . str_repeat( 'x ', 2300000 ) . '</p></body></html>';
	}
	return $html;
};

// Who sends what, and when. "banner" is the consent banner: "default" sends nothing on a first visit, "always" does.
$at_send    = static function ( string $value ): callable {
	return static function () use ( $value ) {
		header( 'Cache-Control: ' . $value );
	};
};
$at_session = static function () {
	session_start();
};
$at_orders  = [
	'no-store-then-session'                => [ 'init' => $at_send( 'no-store' ), 'wp' => $at_session ],
	'no-store-then-session-default-banner' => [ 'banner' => 'default', 'init' => $at_send( 'no-store' ), 'wp' => $at_session ],
	'private-then-session'                 => [ 'template_redirect' => $at_send( 'private, max-age=0' ), 'template' => $at_session ],
	'banner-no-store-then-session'         => [ 'banner' => 'always', 'wp' => $at_send( 'no-store, max-age=0' ), 'template_redirect' => $at_session ],
	'template-header-then-session'         => [ 'template' => $at_send( 'private' ), 'wp_head' => $at_session ],
	'no-store-then-public'                 => [ 'wp_loaded' => $at_send( 'no-store' ), 'template_redirect' => $at_send( 'public, max-age=600' ) ],
	'ordinary-session-banner'              => [ 'banner' => 'always', 'init' => $at_session ],
	'ordinary-banner-session'              => [ 'banner' => 'always', 'wp' => $at_session ],
	'ordinary-session-default-banner'      => [ 'banner' => 'default', 'init' => $at_session ],
];
// Named by the path, or by a cookie for the English home page.
$at_order = $at_orders[ $_COOKIE['at_order'] ?? trim( substr( $_SERVER['REQUEST_URI'], 3 ), '/' ) ] ?? null;

if ( ! $at_order && 0 !== strpos( $_SERVER['REQUEST_URI'], '/es/' ) ) {
	echo $at_page( $_SERVER['REQUEST_URI'] );
	return;
}

$at_consent = 0 === strpos( $_SERVER['REQUEST_URI'], '/es/consent' ) || isset( $at_order['banner'] );
tests_add_filter( 'pre_option_anchor_schema_settings', static function () use ( $at_consent ) {
	return [ 'modules' => [ 'translate' => true, 'compliance' => $at_consent ], 'google_api_key' => 'test-key' ];
} );
tests_add_filter( 'pre_option_anchor_compliance_options', static function () use ( $at_order ) {
	// Not cache-friendly: a first visit is no-store.
	return [ '_rev' => 99, 'general' => [ 'enabled' => true ], 'advanced' => [ 'cache_friendly' => 'default' === ( $at_order['banner'] ?? '' ) ] ];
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
	$path = str_replace( '-linked/', '/', $_SERVER['REQUEST_URI'] );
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
	// Translations far longer than any estimate can expect: too much to put together, or only to finish the page.
	$grow = [ '/grows/' => 30000, '/grows-less/' => 12000 ][ $path ] ?? 0;
	$rows = [];
	foreach ( json_decode( $args['body'], true )['q'] as $text ) {
		$rows[] = [ 'translatedText' => strtr( $text, [ 'Paragraph' => 'Párrafo' ] ) . str_repeat( ' x', $grow ) ];
	}
	return [ 'headers' => [], 'body' => wp_json_encode( [ 'data' => [ 'translations' => $rows ] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
}, PHP_INT_MAX, 3 );
foreach ( array_diff_key( (array) $at_order, [ 'banner' => 1, 'template' => 1 ] ) as $at_hook => $at_call ) {
	tests_add_filter( $at_hook, $at_call, 10, 0 );
}
tests_add_filter( 'template_redirect', static function () use ( $at_page, $at_order ) {
	if ( $at_order ) {
		return; // Its template is at the end of this file.
	}
	if ( '/stuck-buffer/' === $_SERVER['REQUEST_URI'] ) {
		ob_start( null, 0, 0 ); // Nobody may flush, clean or remove it.
	}
	if ( '/enormous-missing/' === $_SERVER['REQUEST_URI'] ) {
		http_response_code( 404 );
	}
	if ( in_array( $_SERVER['REQUEST_URI'], [ '/own-headers/', '/no-memory/' ], true ) ) { // Cacheable, and with a length.
		status_header( 200 );
		header( 'Cache-Control: public, max-age=600' );
		header( 'Expires: Wed, 01 Jan 2031 00:00:00 GMT' );
		header( 'Content-Length: 5000' );
		header( 'Vary: X-Its-Own' );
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

if ( $at_order ) {
	ob_start(); // So that headers can be sent from inside the page.
	if ( isset( $at_order['template'] ) ) {
		$at_order['template']();
	}
	wp_head();
	$at_head = ob_get_clean();
	echo str_replace( '<body>', '<head>' . $at_head . '</head><body>', $at_page( $_SERVER['REQUEST_URI'] ) );
}
