<?php
/**
 * Translate: phrase table, schema install and the carry-over of the old budget option.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Store extends Anchor_Translate_TestCase {

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
	}

	private function age( string $text, int $days ): void {
		global $wpdb;
		$wpdb->update(
			Anchor_Translate_Schema::phrase_table(),
			[ 'last_used' => gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ],
			[ 'hash' => Anchor_Translate_Phrase_Store::hash( $text ) ]
		);
	}

	private function last_used( string $text ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare(
			'SELECT last_used FROM ' . Anchor_Translate_Schema::phrase_table() . ' WHERE hash = %s',
			Anchor_Translate_Phrase_Store::hash( $text )
		) );
	}

	public function test_phrase_survives_an_object_cache_flush() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola' ], 'es' );
		wp_cache_flush();

		$this->assertSame( [ 'Hello' => 'Hola' ], Anchor_Translate_Phrase_Store::get_many( [ 'Hello', 'Missing' ], 'es' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'fr' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [], 'es' ) );
	}

	public function test_case_accent_and_space_variants_are_different_phrases() {
		$map = [ 'Café' => 'a', 'cafe' => 'b', 'Cafe' => 'c', 'cafe ' => 'd' ];
		Anchor_Translate_Phrase_Store::put_many( $map, 'es' );

		$this->assertEquals( $map, Anchor_Translate_Phrase_Store::get_many( array_keys( $map ), 'es' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'CAFÉ', ' cafe' ], 'es' ) );
	}

	public function test_numeric_looking_and_percent_texts_can_be_looked_up() {
		Anchor_Translate_Phrase_Store::put_many( [ '123' => 'uno', '0123' => 'dos', '1.5' => 'tres', '100% %s off' => "d'%d" ], 'es' );
		$found = Anchor_Translate_Phrase_Store::get_many( [ '123', '0123', '1.5', '100% %s off' ], 'es' );

		$this->assertCount( 4, $found );
		$this->assertSame( 'uno', $found['123'] );
		$this->assertSame( 'dos', $found['0123'] );
		$this->assertSame( 'tres', $found['1.5'] );
		$this->assertSame( "d'%d", $found['100% %s off'] );
	}

	public function test_a_later_put_replaces_the_translation() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => 'uno' ], 'es' );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => 'dos' ], 'es' );

		$this->assertSame( [ 'Hi' => 'dos' ], Anchor_Translate_Phrase_Store::get_many( [ 'Hi' ], 'es' ) );
	}

	public function test_more_than_one_chunk_round_trips_in_one_query_per_500() {
		global $wpdb;
		$map = [];
		for ( $i = 0; $i < 1201; $i++ ) {
			$map[ "Phrase $i" ] = "Frase $i";
		}
		Anchor_Translate_Phrase_Store::put_many( $map, 'es' );

		$before = $wpdb->num_queries;
		$found  = Anchor_Translate_Phrase_Store::get_many( array_keys( $map ), 'es' );

		$this->assertSame( 3, $wpdb->num_queries - $before );
		$this->assertEquals( $map, $found );
	}

	public function test_one_unstorable_phrase_does_not_lose_its_neighbours() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Good' => 'Bueno', 'Bad' => "\xC3\x28", 'Fine' => 'Bien' ], 'es' );

		$this->assertEquals(
			[ 'Good' => 'Bueno', 'Fine' => 'Bien' ],
			Anchor_Translate_Phrase_Store::get_many( [ 'Good', 'Bad', 'Fine' ], 'es' )
		);
	}

	/** Make every write to the phrase table fail for good; returns a counter of the attempts. */
	private function break_writes(): stdClass {
		$attempts        = new stdClass();
		$attempts->count = 0;
		add_filter( 'query', static function ( $query ) use ( $attempts ) {
			if ( 0 !== strpos( $query, 'REPLACE INTO' ) ) {
				return $query;
			}
			++$attempts->count;
			return str_replace( 'anchor_translate_', 'anchor_missing_', $query );
		} );
		return $attempts;
	}

	private function many( string $prefix ): array {
		$map = [];
		for ( $i = 0; $i < 501; $i++ ) {
			$map[ "$prefix $i" ] = "Frase $i";
		}
		return $map;
	}

	public function test_put_reports_nothing_when_everything_is_stored() {
		$this->assertSame( [], Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola', '123' => 'uno' ], 'es' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::put_many( [], 'es' ) );
	}

	public function test_empty_or_non_string_translations_are_reported_as_not_stored() {
		$this->assertSame(
			[ '123', 'Null', 'Number' ],
			Anchor_Translate_Phrase_Store::put_many( [ '123' => '', 'Null' => null, 'Number' => 5, 'Good' => 'Bueno' ], 'es' )
		);
	}

	public function test_a_lasting_write_failure_reports_every_text_after_one_attempt() {
		$attempts = $this->break_writes();
		$map      = $this->many( 'Plain' );

		$this->assertSame( array_keys( $map ), Anchor_Translate_Phrase_Store::put_many( $map, 'es' ) );
		$this->assertSame( 1, $attempts->count, 'No row-by-row retry and no further chunks.' );
	}

	public function test_a_missing_table_is_not_retried_row_by_row_for_non_ascii_text() {
		global $wpdb;
		$break = static function ( $query ) {
			return str_replace( 'anchor_translate_', 'anchor_missing_', $query );
		};
		add_filter( 'query', $break );
		$map    = $this->many( 'Café' );
		$before = $wpdb->num_queries;

		$this->assertCount( 501, Anchor_Translate_Phrase_Store::put_many( $map, 'es' ) );
		$this->assertLessThan( 10, $wpdb->num_queries - $before );
	}

	public function test_storage_failures_are_logged_as_counts_only() {
		$settings          = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['debug'] = 1;
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );
		$this->break_writes();
		$log      = tempnam( sys_get_temp_dir(), 'atlog' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet

		Anchor_Translate_Phrase_Store::put_many( [ 'Secret words' => 'Palabras secretas' ], 'es' );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet
		$written = file_get_contents( $log );
		unlink( $log );
		$this->assertStringContainsString( 'translate:phrases-not-stored', $written );
		$this->assertStringContainsString( '{"count":1}', $written );
		$this->assertStringNotContainsString( 'ecret', $written );
	}

	/**
	 * Rebuild the phrase table as a site with a latin1 default would, store and read back non-Latin text.
	 *
	 * @param bool $latin1_connection True for DB_CHARSET = latin1; false when only the default for new tables
	 *                                is latin1 and the connection is utf8mb4.
	 */
	private function assert_round_trip_on_a_latin1_site( bool $latin1_connection ): void {
		global $wpdb;
		$charset = $wpdb->charset;
		$collate = $wpdb->collate;
		$drop    = 'DROP TABLE IF EXISTS ' . Anchor_Translate_Schema::phrase_table();

		if ( $latin1_connection ) {
			$wpdb->set_charset( $wpdb->dbh, 'latin1', 'latin1_swedish_ci' );
		}
		$wpdb->charset = 'latin1';
		$wpdb->collate = '';
		$wpdb->query( $drop ); // phpcs:ignore WordPress.DB
		$this->forget_table_charsets();

		try {
			Anchor_Translate_Schema::install();
			if ( ! $latin1_connection ) {
				$wpdb->charset = $charset;
				$wpdb->collate = $collate;
			}
			$map = [ 'مرحبا' => 'أهلاً', '你好' => '您好', 'Smile 😀' => 'Sonríe 😀' ];

			$this->assertSame( [], Anchor_Translate_Phrase_Store::put_many( $map, 'ar' ) );
			$this->assertEquals( $map, Anchor_Translate_Phrase_Store::get_many( array_keys( $map ), 'ar' ) );
		} finally {
			$wpdb->charset = $charset;
			$wpdb->collate = $collate;
			$wpdb->set_charset( $wpdb->dbh );
			$wpdb->query( $drop ); // phpcs:ignore WordPress.DB
			$this->forget_table_charsets();
			Anchor_Translate_Schema::install();
		}
	}

	public function test_non_latin_text_is_stored_when_new_tables_default_to_latin1() {
		$this->assert_round_trip_on_a_latin1_site( false );
	}

	public function test_non_latin_text_is_stored_over_a_latin1_connection() {
		$this->assert_round_trip_on_a_latin1_site( true );
	}

	/** wpdb caches each table's charset; a table rebuilt under another charset must be read again. */
	private function forget_table_charsets(): void {
		global $wpdb;
		foreach ( [ 'table_charset', 'col_meta' ] as $name ) {
			$property = new ReflectionProperty( 'wpdb', $name );
			$property->setAccessible( true );
			$property->setValue( $wpdb, [] );
		}
	}

	public function test_database_errors_read_as_not_found_and_print_nothing() {
		global $wpdb;
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola' ], 'es' );
		$break = static function ( $query ) {
			return str_replace( 'anchor_translate_', 'anchor_missing_', $query );
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( false );
		$this->expectOutputString( '' );

		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'es' ) );
		Anchor_Translate_Phrase_Store::put_many( [ 'Bye' => 'Adiós' ], 'es' );
		$this->assertSame( 0, Anchor_Translate_Phrase_Store::prune() );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ), 'No ledger means nothing may be spent.' );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::warm_remaining() );

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );
	}

	public function test_prune_removes_only_phrases_unused_for_180_days() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Old' => 'a', 'Today' => 'b' ], 'es' );
		$this->age( 'Old', 181 );

		$this->assertSame( 1, Anchor_Translate_Phrase_Store::prune() );
		$this->assertSame( [ 'Today' => 'b' ], Anchor_Translate_Phrase_Store::get_many( [ 'Old', 'Today' ], 'es' ) );
	}

	public function test_reading_refreshes_last_used_only_when_older_than_30_days() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Stale' => 'a', 'Recent' => 'b' ], 'es' );
		$this->age( 'Stale', 31 );
		$this->age( 'Recent', 29 );
		$recent = $this->last_used( 'Recent' );

		Anchor_Translate_Phrase_Store::get_many( [ 'Stale', 'Recent' ], 'es' );

		$this->assertSame( gmdate( 'Y-m-d' ), $this->last_used( 'Stale' ) );
		$this->assertSame( $recent, $this->last_used( 'Recent' ) );
	}

	private function old_option( int $chars, int $warm, string $date = '' ): void {
		update_option( 'anchor_translate_budget', [ 'date' => $date ?: gmdate( 'Y-m-d' ), 'chars' => $chars, 'warm' => $warm ], false );
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
	}

	public function test_first_install_carries_over_the_old_budget_exactly_once() {
		$this->old_option( 700, 5000 );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 700, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertSame( Anchor_Translate_Schema::VERSION, get_option( Anchor_Translate_Schema::VERSION_OPTION ) );

		// A second request that read the old option before the first one finished.
		Anchor_Translate_Spend_Ledger::reserve( 100 );
		$this->old_option( 700, 5000 );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 800, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_yesterdays_spend_is_not_carried_but_the_warm_pool_is() {
		$this->old_option( 700, 5000, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_an_active_site_gets_the_whole_pool_once_when_it_upgrades() {
		global $wpdb;
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		$this->old_option( 700, 12 );
		Anchor_Translate_Schema::maybe_install();
		$this->assertSame( 700, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE, Anchor_Translate_Spend_Ledger::warm_remaining() );

		$wpdb->query( 'UPDATE ' . Anchor_Translate_Schema::ledger_table() . " SET chars = 0 WHERE bucket = 'warm'" );
		Anchor_Translate_Schema::maybe_install();
		update_option( Anchor_Translate_Schema::VERSION_OPTION, 'older', false ); // A later schema change.
		Anchor_Translate_Schema::maybe_install();
		$this->old_option( 700, 12 ); // Another request that had read the old option already.
		Anchor_Translate_Schema::maybe_install();
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_an_active_site_that_never_spent_anything_gets_the_pool_too() {
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		delete_option( 'anchor_translate_budget' );
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
		Anchor_Translate_Schema::maybe_install();
		$this->assertSame( Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_simultaneous_first_requests_after_an_upgrade_agree() {
		global $wpdb;
		$tables = Anchor_Translate_Schema::phrase_table() . ', ' . Anchor_Translate_Schema::ledger_table();
		$wpdb->query( "DROP TABLE IF EXISTS $tables" );
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		$this->old_option( 700, 12 );
		$wpdb->query( 'COMMIT' );
		$results = $this->run_workers( array_fill( 0, 6, [ __DIR__ . '/translate-reserve-worker.php', '20000', '1000', 'install' ] ) );
		$left    = [ Anchor_Translate_Spend_Ledger::spent_today(), Anchor_Translate_Spend_Ledger::warm_remaining() ];
		foreach ( [ 'anchor_translate_options', 'anchor_translate_budget' ] as $option ) {
			delete_option( $option );
		}
		$wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::ledger_table() );
		$wpdb->query( 'COMMIT' );
		$this->assertSame( array_fill( 0, 6, gmdate( 'Y-m-d' ) ), $results );
		$this->assertSame( [ 6700, Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE ], $left );
	}

	public function test_failed_carry_over_keeps_the_old_option_and_retries() {
		$this->old_option( 700, 5000 );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT IGNORE' ) ? 'SELECT broken FROM nowhere' : $query;
		};
		add_filter( 'query', $break );
		$this->assertFalse( Anchor_Translate_Schema::maybe_install(), 'Not ready: the caller must not spend.' );
		remove_filter( 'query', $break );

		$this->assertNotFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertFalse( get_option( Anchor_Translate_Schema::VERSION_OPTION ) );

		$this->assertTrue( Anchor_Translate_Schema::maybe_install( true ) );
		$this->assertSame( 700, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertTrue( Anchor_Translate_Schema::maybe_install() );
	}

	public function test_a_failed_install_is_tried_again_once_an_hour_or_when_staff_look() {
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
		$installs = 0;
		$break    = static function ( $query ) use ( &$installs ) {
			$installs += (int) ( 0 === strpos( $query, 'SELECT 1 FROM' ) );
			return 0 === strpos( $query, 'SELECT 1 FROM' ) ? 'SELECT 1 FROM at_missing_table' : $query;
		};
		add_filter( 'query', $break );
		for ( $view = 0; $view < 3; $view++ ) {
			$this->assertFalse( Anchor_Translate_Schema::maybe_install() );
		}
		$this->assertSame( 1, $installs, 'Not on every view.' );
		$this->assertFalse( Anchor_Translate_Schema::maybe_install( true ) );
		$this->assertSame( 2, $installs );
		remove_filter( 'query', $break );

		$this->assertFalse( Anchor_Translate_Schema::maybe_install(), 'Within the hour.' );
		update_option( Anchor_Translate_Schema::FAILED_OPTION, time() - HOUR_IN_SECONDS - 1, false );
		$this->assertTrue( Anchor_Translate_Schema::maybe_install() );
		$this->assertFalse( get_option( Anchor_Translate_Schema::FAILED_OPTION ) );
	}

	/** What the old version (3.54) leaves when it has run for a while. */
	private function old_version_runs( int $rows ): void {
		global $wpdb;
		$values = [];
		for ( $i = 0; $i < $rows; $i++ ) {
			$name     = "anchor_translate_render_$i";
			$values[] = "('_transient_$name', 'page', 'no'), ('_transient_timeout_$name', '1', 'no')";
		}
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES " . implode( ',', $values ) );
		update_option( 'anchor_translate_rewrite_version', '4', false );
		update_option( 'anchor_translate_budget', [ 'date' => gmdate( 'Y-m-d' ), 'chars' => 5, 'warm' => 300000 ], false );
	}

	private function old_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%transient%anchor\\_translate\\_render%'" );
	}

	/** One request, as far as the clean-up goes. */
	private function request(): bool {
		remove_all_actions( 'wp_loaded' );
		Anchor_Translate_Legacy::hook();
		$needed = (bool) has_action( 'wp_loaded' );
		do_action( 'wp_loaded' );
		return $needed;
	}

	public function test_the_clean_up_runs_again_after_a_downgrade_and_the_pool_is_not_granted_again() {
		global $wpdb;
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
		delete_option( Anchor_Translate_Legacy::DONE_OPTION );
		$this->old_version_runs( 80 );
		Anchor_Translate_Schema::maybe_install();
		$this->assertSame( 300000, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$wpdb->query( 'UPDATE ' . Anchor_Translate_Schema::ledger_table() . " SET chars = 7 WHERE bucket = 'warm'" );
		for ( $i = 0; $i < 10 && $this->request(); $i++ );
		$this->assertSame( 0, $this->old_rows() );
		$this->assertFalse( $this->request(), 'Done.' );

		$this->old_version_runs( 80 ); // Downgraded, and upgraded again.
		add_rewrite_rule( '^(es)(?:/(.*))?/?$', 'index.php?at_old=1', 'top' );
		update_option( 'rewrite_rules', [ '^(es)(?:/(.*))?/?$' => 'index.php?at_old=1' ], false );
		$GLOBALS['wp_rewrite']->extra_rules_top = [];
		for ( $i = 0; $i < 10 && $this->request(); $i++ );
		Anchor_Translate_Schema::maybe_install();
		$this->assertSame( 0, $this->old_rows() );
		$this->assertArrayNotHasKey( '^(es)(?:/(.*))?/?$', (array) get_option( 'rewrite_rules' ) );
		$this->assertFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertSame( 7, Anchor_Translate_Spend_Ledger::warm_remaining(), 'Granted once.' );
		$this->assertFalse( $this->request() );
	}

	public function test_no_request_spends_long_on_the_clean_up_and_only_one_does_it_at_a_time() {
		global $wpdb;
		delete_option( Anchor_Translate_Legacy::DONE_OPTION );
		$this->old_version_runs( 3000 );
		set_transient( Anchor_Translate_Admin_Actions::NOTICE . '1', [ 'type' => 'success' ], 60 );

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = Anchor_Translate_Named_Lock::name( 'legacy' );
		$this->assertSame( '1', $other->get_var( "SELECT GET_LOCK('$lock', 0)" ) );
		$this->request();
		$this->assertSame( 6000, $this->old_rows(), 'Another request is at it.' );
		$other->close();
		usleep( 100000 );

		$slow = static function ( $query ) {
			usleep( 0 === strpos( $query, 'DELETE FROM' ) ? 20000 : 0 ); // A busy server.
			return $query;
		};
		add_filter( 'query', $slow );
		$started = microtime( true );
		$this->request();
		$this->assertLessThan( 0.25, microtime( true ) - $started );
		remove_filter( 'query', $slow );
		$left = $this->old_rows();
		$this->assertLessThan( 6000, $left );
		$this->assertGreaterThan( 0, $left );
		$this->assertNotSame( '1', get_option( Anchor_Translate_Legacy::DONE_OPTION ) );
		for ( $i = 0; $i < 100 && $this->request(); $i++ );
		$this->assertSame( 0, $this->old_rows() );
		$this->assertSame( '1', get_option( Anchor_Translate_Legacy::DONE_OPTION ) );
		$this->assertNotFalse( get_transient( Anchor_Translate_Admin_Actions::NOTICE . '1' ), "The settings screen's own." );
	}

	public function test_the_clean_up_gets_there_on_a_very_slow_database() {
		delete_option( Anchor_Translate_Legacy::DONE_OPTION );
		$this->old_version_runs( 60 );
		$slow = static function ( $query ) {
			usleep( 0 === strpos( $query, 'DELETE FROM' ) ? 200000 : 0 );
			return $query;
		};
		add_filter( 'query', $slow );
		for ( $i = 0; $i < 6 && $this->request(); $i++ );
		$this->assertSame( 0, $this->old_rows() );
		$this->assertSame( '1', get_option( Anchor_Translate_Legacy::DONE_OPTION ) );
	}

	/** Uninstall runs without the plugin's code, so the names are written out there. */
	public function test_uninstall_removes_everything_the_module_stores() {
		$uninstall = file_get_contents( ANCHOR_TOOLS_PLUGIN_DIR . 'uninstall.php' );
		foreach ( [
			Anchor_Translate_Module::OPTION_KEY, Anchor_Translate_Schema::VERSION_OPTION, Anchor_Translate_Schema::FAILED_OPTION,
			Anchor_Translate_Schema::LEGACY_BUDGET_OPTION, Anchor_Translate_Large_Pages::OPTION, Anchor_Translate_Legacy::DONE_OPTION,
			Anchor_Translate_Legacy::MARKER,
		] as $option ) {
			$this->assertStringContainsString( "delete_option( '$option' );", $uninstall );
		}
		$this->assertStringContainsString( "wp_clear_scheduled_hook( '" . Anchor_Translate_Schema::CRON_HOOK . "' );", $uninstall );
		$this->assertStringContainsString( str_replace( '_', '\\_', Anchor_Translate_Breaker::OPTION ) . '%', $uninstall );
	}

	public function test_installed_schema_costs_no_extra_queries() {
		global $wpdb;
		Anchor_Translate_Schema::maybe_install();
		get_option( Anchor_Translate_Schema::VERSION_OPTION );
		$before = $wpdb->num_queries;

		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 0, $wpdb->num_queries - $before );
	}
}
