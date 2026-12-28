<?php
/**
 * Shared base case for the Translate suite.
 *
 * The module is not enabled in the bootstrap's module list, so its files are loaded here.
 *
 * @package Anchor\Translate\Tests
 */

abstract class Anchor_Translate_TestCase extends WP_UnitTestCase {

	/** @var array $_SERVER as it was before the test. */
	private $server_backup;

	/** @var array Decoded request bodies sent to the stubbed Google endpoint. */
	private $google_calls = [];

	public function set_up() {
		parent::set_up();
		$this->server_backup = $_SERVER;
		$this->google_calls  = [];

		require_once ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/anchor-translate.php';
		Anchor_Translate_Module::load_includes();
		$this->forget_caching_signals();
	}

	/** A constant stays for the whole test run: one defined by an earlier test says nothing about this one's page. */
	private function forget_caching_signals(): void {
		foreach ( [ 'own_constant' => defined( 'DONOTCACHEPAGE' ), 'own_header' => '', 'deferred' => false ] as $name => $value ) {
			if ( property_exists( 'Anchor_Translate_Public_Page', $name ) ) {
				$property = new ReflectionProperty( 'Anchor_Translate_Public_Page', $name );
				$property->setAccessible( true );
				$property->setValue( null, $value );
			}
		}
	}

	public function tear_down() {
		$_SERVER = $this->server_backup;
		parent::tear_down();
	}

	/**
	 * Real tables instead of the per-test TEMPORARY ones: other processes must see them (race test) and
	 * dbDelta needs to find them again. Created once per class; rows roll back with the test transaction.
	 * The schema version is set each time: the rollback after the installing test removes it.
	 */
	protected function use_real_tables(): void {
		global $wpdb;
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		if ( Anchor_Translate_Schema::ledger_table() !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Anchor_Translate_Schema::ledger_table() ) ) ) {
			Anchor_Translate_Schema::install(); // DDL commits; autocommit stays off, so a fresh transaction follows.
		}
		update_option( Anchor_Translate_Schema::VERSION_OPTION, Anchor_Translate_Schema::VERSION, false );
	}

	/**
	 * Run PHP scripts at the same moment, each in its own process with its own database connection. Each prints
	 * "ready", waits for a line on stdin and prints its result.
	 *
	 * @param array[] $commands Script, then its arguments; the tests config and plugin path are put first.
	 * @return string[]
	 */
	protected function run_workers( array $commands ): array {
		$config  = defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ? WP_TESTS_CONFIG_FILE_PATH : ( getenv( 'WP_TESTS_DIR' ) ?: '/tmp/wordpress-tests-lib' ) . '/wp-tests-config.php';
		$workers = [];
		foreach ( $commands as $command ) {
			$pipes   = [];
			$process = proc_open( array_merge( [ PHP_BINARY, array_shift( $command ), $config, ANCHOR_TOOLS_PLUGIN_DIR ], $command ), [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes );
			$this->assertIsResource( $process );
			$workers[] = [ $process, $pipes ];
		}
		foreach ( $workers as [ , $pipes ] ) {
			$this->assertSame( "ready\n", fgets( $pipes[1] ) );
		}
		foreach ( $workers as [ , $pipes ] ) {
			fwrite( $pipes[0], "go\n" );
		}
		$results = [];
		foreach ( $workers as [ $process, $pipes ] ) {
			$results[] = trim( stream_get_contents( $pipes[1] ) );
			$errors    = stream_get_contents( $pipes[2] );
			array_map( 'fclose', $pipes );
			$this->assertSame( 0, proc_close( $process ), $errors );
		}
		return $results;
	}

	public static function tear_down_after_class() {
		global $wpdb;
		if ( class_exists( 'Anchor_Translate_Schema', false ) ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Anchor_Translate_Schema::phrase_table() . ', ' . Anchor_Translate_Schema::ledger_table() ); // phpcs:ignore WordPress.DB
			delete_option( Anchor_Translate_Schema::VERSION_OPTION );
		}
		parent::tear_down_after_class();
	}

	/**
	 * Answer Google Translation requests locally. Nothing else is intercepted.
	 * Also stores a dummy API key, without which the provider never sends a request.
	 *
	 * @param callable $fn Maps one source string to one translated string.
	 */
	protected function stub_google( callable $fn ): void {
		$settings                   = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['google_api_key'] = 'test-key';
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $fn ) {
				if ( 'translation.googleapis.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
					return $pre;
				}
				$body                 = json_decode( $args['body'], true );
				$this->google_calls[] = $body;

				$rows = [];
				foreach ( $body['q'] as $text ) {
					$rows[] = [ 'translatedText' => $fn( $text ) ];
				}

				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'data' => [ 'translations' => $rows ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
	}

	/** @return array Decoded request bodies, in the order they were sent. */
	protected function google_calls(): array {
		return $this->google_calls;
	}
}
