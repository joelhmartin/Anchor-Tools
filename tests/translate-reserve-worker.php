<?php
/**
 * One visitor's reservation in its own PHP process, for the parallel-spend test in test-translate-budget.php.
 * Arguments: wp-tests-config path, plugin directory, daily cap, characters to reserve.
 * Prints "ready", waits for a line on stdin, then prints the bucket charged or "refused".
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

[ , $config, $plugin_dir, $cap, $chars ] = $argv;

require $config;
define( 'SHORTINIT', true ); // Database and hooks only: no plugins, no theme.
$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
require ABSPATH . 'wp-settings.php';

require $plugin_dir . 'anchor-translate/includes/class-schema.php';
require $plugin_dir . 'anchor-translate/includes/class-spend-ledger.php';
add_filter( 'anchor_translate_daily_character_limit', static function () use ( $cap ) {
	return (int) $cap;
} );

echo "ready\n";
fgets( STDIN );
echo Anchor_Translate_Spend_Ledger::reserve( (int) $chars ) ?? 'refused';
