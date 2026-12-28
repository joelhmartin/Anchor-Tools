<?php
/**
 * One visitor's reservation in its own PHP process, for the parallel-spend test in test-translate-budget.php.
 * Arguments: wp-tests-config path, plugin directory, daily cap, characters to reserve, and optionally "install" to
 * run the schema install first, as the first requests after an upgrade do.
 * Prints "ready", waits for a line on stdin, then prints the bucket charged or "refused".
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

[ , $config, $plugin_dir, $cap, $chars ] = $argv;
$install = 'install' === ( $argv[5] ?? '' );

require $config;
define( 'SHORTINIT', ! $install ); // Database and hooks only: no plugins, no theme.
$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
require ABSPATH . 'wp-settings.php';

require $plugin_dir . 'anchor-translate/includes/class-schema.php';
require $plugin_dir . 'anchor-translate/includes/class-spend-ledger.php';
add_filter( 'anchor_translate_daily_character_limit', static function () use ( $cap ) {
	return (int) $cap;
} );

echo "ready\n";
fgets( STDIN );
if ( $install && ! Anchor_Translate_Schema::maybe_install() ) {
	exit( 'not ready' );
}
echo Anchor_Translate_Spend_Ledger::reserve( (int) $chars ) ?? 'refused';
