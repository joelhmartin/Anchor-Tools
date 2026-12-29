<?php
/**
 * Translate, from outside the process: a visitor gets a page even when PHP runs out of memory or time while
 * translating it, and headers say what they should, which cannot be seen on the command line.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Survival extends Anchor_Translate_TestCase {

	private static $server;
	private static $port;

	/** Kinsta stores a page whatever its Cache-Control says, but never one with this. */
	const REFUSES_EVERY_CACHE = '/^vary: \*\r?$/m';

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->use_real_tables();
		$wpdb->query( 'COMMIT' ); // The server has its own connection.
		if ( ! self::$server ) {
			$this->serve( '64M' ); // Also when an earlier test got no answer.
		}
	}

	public static function tear_down_after_class() {
		self::stop();
		parent::tear_down_after_class();
	}

	private static function stop(): void {
		if ( self::$server ) {
			proc_terminate( self::$server, 9 );
			proc_close( self::$server );
			self::$server = null;
		}
	}

	/**
	 * After a request without an answer: how the server ended, or null when it is still there after five seconds.
	 *
	 * The connection closes before the process is gone. The kernel frees opcache's shared memory in between, which
	 * takes milliseconds, or a few hundred on a busy machine, and the process counts as running meanwhile. So
	 * wait, and never leave such a server to the next test.
	 */
	private static function exit_code(): ?int {
		$until = microtime( true ) + 5;
		do {
			$state = proc_get_status( self::$server ); // Gives the exit code once, the first time it is not running.
		} while ( $state['running'] && microtime( true ) < $until && ! usleep( 5000 ) );
		self::stop();
		return $state['running'] ? null : $state['exitcode'];
	}

	private function serve( string $limit ): void {
		self::stop();
		$socket     = stream_socket_server( 'tcp://127.0.0.1:0' );
		self::$port = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
		fclose( $socket );
		$env = getenv();
		unset( $env['PHP_CLI_SERVER_WORKERS'] );
		$env['AT_CONFIG'] = defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ? WP_TESTS_CONFIG_FILE_PATH : ( getenv( 'WP_TESTS_DIR' ) ?: '/tmp/wordpress-tests-lib' ) . '/wp-tests-config.php';
		$env['AT_PLUGIN'] = ANCHOR_TOOLS_PLUGIN_DIR;
		$command          = [ PHP_BINARY, '-d', "memory_limit=$limit", '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', '127.0.0.1:' . self::$port, __DIR__ . '/translate-page-server.php' ];
		self::$server     = proc_open( $command, [ [ 'file', '/dev/null', 'r' ], [ 'file', '/dev/null', 'w' ], [ 'file', '/dev/null', 'w' ] ], $pipes, null, $env );
		for ( $i = 0; $i < 100 && ! @fsockopen( '127.0.0.1', self::$port ); $i++ ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			usleep( 50000 );
		}
	}

	/** @return array [ status, headers in lower case, body ] */
	private function get( string $path, string $method = 'GET', string $cookie = '' ): array {
		$answer = $this->ask( $path, $method, $cookie );
		if ( ! $answer ) {
			$code = self::exit_code();
			$this->fail( "No answer to $path: the test server " . ( null === $code ? 'is still running.' : "died with exit code $code." ) );
		}
		return $answer;
	}

	/** @return array|null As get(); null without an answer. */
	private function ask( string $path, string $method = 'GET', string $cookie = '' ): ?array {
		$context = stream_context_create( [ 'http' => [ 'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'content' => 'POST' === $method ? 'a=b' : '', 'header' => '' === $cookie ? [] : [ 'Cookie: ' . $cookie ] ] ] );
		$body    = @file_get_contents( 'http://127.0.0.1:' . self::$port . $path, false, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( empty( $http_response_header ) ) {
			return null;
		}
		return [ (int) explode( ' ', $http_response_header[0] )[1], strtolower( implode( "\n", $http_response_header ) ), $body ];
	}

	private function assert_english( string $path ): void {
		[ $status, $headers, $body ] = $this->get( '/es' . $path );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( 'no-cache', $headers );
		$this->assertSame( 1, preg_match( self::REFUSES_EVERY_CACHE, $headers ), $path );
		$this->assertSame( md5( $this->get( $path )[2] ), md5( $body ), 'Complete, once, byte for byte. Got ' . strlen( $body ) . ' bytes: ' . substr( $body, 0, 200 ) );
	}

	public function test_an_ordinary_page_is_translated() {
		[ $status, , $body ] = $this->get( '/es/small/' );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( '<html lang="es"><body><p>Párrafo <b>number</b> 0 of /small/</p>', $body );
	}

	public function test_a_page_that_will_not_fit_is_sent_in_english_and_listed_for_staff() {
		global $wpdb;
		delete_option( Anchor_Translate_Large_Pages::OPTION );
		$wpdb->query( 'COMMIT' );

		$this->assert_english( '/large/' );
		$this->assert_english( '/huge/' );

		wp_cache_flush(); // The server wrote it.
		$listed = Anchor_Translate_Large_Pages::paths();
		delete_option( Anchor_Translate_Large_Pages::OPTION );
		$wpdb->query( 'COMMIT' );
		$this->assertSame( [ '/huge/', '/large/' ], $listed );
	}

	public function test_a_page_too_big_to_collect_is_sent_in_english_without_hreflang() {
		global $wpdb;
		delete_option( Anchor_Translate_Large_Pages::OPTION );
		$wpdb->query( 'COMMIT' );

		foreach ( [ '/enormous/' => 200, '/enormous-missing/' => 404 ] as $path => $expected ) {
			[ $status, $headers, $body ] = $this->get( '/es' . $path );
			$this->assertSame( $expected, $status );
			$this->assertStringContainsString( 'no-cache', $headers, $path );
			$this->assertSame( 1, preg_match( self::REFUSES_EVERY_CACHE, $headers ), $path );
			$this->assertStringNotContainsString( 'hreflang', $body, $path );
			$english = $this->get( $path )[2];
			$block   = strpos( $english, '<!-- /anchor-translate:hreflang -->' ) + 36 - strpos( $english, '<!-- anchor-translate:hreflang -->' );
			$this->assertSame( strlen( $english ) - $block, strlen( $body ), 'Nothing else is lost' );
		}

		wp_cache_flush(); // The server wrote it.
		$listed = Anchor_Translate_Large_Pages::paths();
		delete_option( Anchor_Translate_Large_Pages::OPTION );
		$wpdb->query( 'COMMIT' );
		$this->assertSame( [ '/enormous/' ], $listed );
	}

	public function test_a_page_that_needs_more_than_expected_is_sent_in_english() {
		$this->assert_english( '/grows/' );
		$this->assert_english( '/grows-less/' );
	}

	public function test_a_timeout_or_an_exit_still_gives_the_english_page() {
		$this->assert_english( '/no-time/' );
		$this->assert_english( '/exits/' );
	}

	/**
	 * What a visitor gets depends on how PHP ends the request; see Anchor_Translate_Safety_Net. A PHP that stops the
	 * whole process at the limit (8.1 with the fix for CVE-2026-109618 as some packages have it) sends nothing.
	 */
	public function test_running_out_of_memory_anyway_leads_to_the_english_page() {
		$started = microtime( true );
		$answer  = $this->ask( '/es/no-memory/' );
		$this->assertLessThan( 20, microtime( true ) - $started, 'Nobody is left waiting.' );
		if ( ! $answer ) {
			$code = self::exit_code();
			$this->assertNotNull( $code, 'A PHP that lives must answer.' );
			$this->assertContains( $code, [ 1, 137 ], 'Ended by PHP itself, not by a crash.' );
			return;
		}
		[ $status, $headers, $body ] = $answer;
		$this->assertSame( 302, $status );
		$this->assertStringContainsString( "\nlocation: http://example.org/no-memory/", $headers );
		$this->assertSame( 1, substr_count( $headers, 'cache-control:' ) );
		$this->assertStringContainsString( 'no-store', $headers );
		$this->assertSame( 1, preg_match( self::REFUSES_EVERY_CACHE, $headers ) );
		$this->assertStringNotContainsString( 'content-length: 5', $headers, 'The length of the page that was not sent.' );
		$this->assertSame( '', $body );
	}

	public function test_a_page_keeps_its_own_headers_when_nothing_goes_wrong() {
		[ $status, $headers, $body ] = $this->get( '/es/own-headers/' );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( "\ncache-control: public, max-age=600", $headers );
		$this->assertStringContainsString( "\nexpires: wed, 01 jan 2031", $headers );
		$this->assertStringContainsString( "\nvary: x-its-own", $headers );
		$this->assertSame( 0, preg_match( self::REFUSES_EVERY_CACHE, $headers ) );
		$this->assertSame( 1, substr_count( $headers, 'cache-control:' ) );
		$this->assertStringNotContainsString( 'location:', $headers );
		$this->assertStringNotContainsString( 'content-length: 5000', $headers, 'That was the English page.' );
		$this->assertStringContainsString( 'Párrafo <b>number</b> 0', $body );
	}

	public function test_the_english_page_after_a_fault_offers_no_translations() {
		foreach ( [ '/no-time-linked/', '/exits-linked/' ] as $path ) {
			$body = $this->get( '/es' . $path )[2];
			$this->assertStringContainsString( 'Paragraph <b>number</b> 2', $body );
			$this->assertStringNotContainsString( 'hreflang=', $body );
		}
	}

	public function test_a_buffer_nobody_can_close_gives_one_complete_page() {
		[ $status, , $body ] = $this->get( '/es/stuck-buffer/' );
		$this->assertSame( 200, $status );
		$this->assertSame( 1, substr_count( $body, '</html>' ) );
		// Closed by PHP after shutdown, where nothing can be bought: with nothing stored it is the English page.
		$this->assertStringContainsString( '<html lang="en"', $body );
	}

	private function assert_bought( string $path ): string {
		[ $status, $headers, $body ] = $this->get( "/es$path" );
		$this->assertSame( 200, $status, $path );
		$this->assertStringContainsString( "Párrafo <b>number</b> 0 of $path", $body );
		$this->assertStringContainsString( 'no-store', $headers, 'The signal was there.' );
		$this->assertSame( 0, preg_match( self::REFUSES_EVERY_CACHE, $headers ), 'The host may store it as it does the English page.' );
		return $body;
	}

	private function assert_not_bought( string $path, string $cookie = '' ): void {
		[ , $headers, $body ] = $this->get( "/es$path", 'GET', $cookie );
		$this->assertSame( 1, preg_match( self::REFUSES_EVERY_CACHE, $headers ), $path );
		$this->assertStringNotContainsString( 'Párrafo', $body, $path );
		$this->assertStringContainsString( "Paragraph <b>number</b> 0 of $path", $body );
	}

	public function test_a_theme_that_starts_a_session_on_every_page_is_translated() {
		$this->assert_not_bought( '/session-back/', 'PHPSESSID=' . str_repeat( 'a', 32 ) );
		$this->assert_not_bought( '/session-own-header/' );
		$this->assert_bought( '/session/' );
	}

	public function test_the_consent_banner_does_not_stop_a_page_from_being_translated_or_page_caches_from_seeing_it() {
		$this->assertStringEndsWith( '<!-- not cached -->', $this->assert_bought( '/consent/' ) );
		foreach ( [ 'own-header', 'own-constant', 'early-header' ] as $page ) {
			$this->assert_not_bought( "/consent-$page/" );
		}
	}

	public function headers_lost_later(): array {
		return [
			'no-store, then a session'                          => [ 'no-store-then-session' ],
			'no-store, then a session, banner in default mode'  => [ 'no-store-then-session-default-banner' ],
			'private, then a session'                           => [ 'private-then-session' ],
			'the banner, then no-store, then a session'         => [ 'banner-no-store-then-session' ],
			'private in the template, then a session in head'   => [ 'template-header-then-session' ],
			'no-store, then public from a cache plugin'         => [ 'no-store-then-public' ],
		];
	}

	/** @dataProvider headers_lost_later */
	public function test_a_private_header_counts_even_when_something_replaces_it( string $order ) {
		$this->assert_not_bought( "/$order/" );
		$this->assertStringNotContainsString( 'hreflang=', $this->english_home( $order ), 'Nor is a translation offered.' );
	}

	public function test_an_ordinary_page_with_the_banner_and_a_session_on_every_visit_is_translated() {
		foreach ( [ 'ordinary-session-banner', 'ordinary-banner-session', 'ordinary-session-default-banner' ] as $order ) {
			$this->assert_bought( "/$order/" );
			$this->assertStringContainsString( 'hreflang="es"', $this->english_home( $order ), $order );
		}
	}

	private function english_home( string $order ): string {
		[ $status, , $body ] = $this->get( '/', 'GET', "at_order=$order" );
		$this->assertSame( 200, $status );
		$this->assertStringContainsString( 'Paragraph <b>number</b> 0 of /<', $body );
		return $body;
	}
}
