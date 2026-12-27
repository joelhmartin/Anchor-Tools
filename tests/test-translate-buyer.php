<?php
/**
 * Translate: buying translations. Every request here costs the owner money in production.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Buyer extends Anchor_Translate_TestCase {

	/** @var array Requests seen by stub_status(). */
	private $status_calls = [];

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->status_calls = [];
		delete_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION );
		$this->cap( 100000 );
	}

	private function cap( int $value ): void {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () use ( $value ) {
			return $value;
		} );
	}

	private function upper(): void {
		$this->stub_google( static function ( $text ) {
			return preg_replace_callback( '/(<[^>]*>)|(&\w+;)|([^<&]+)/u', static function ( $m ) {
				return isset( $m[3] ) ? mb_strtoupper( $m[3] ) : $m[0];
			}, $text );
		} );
	}

	/** Answer with a fixed status and body, or a transport error when $status is 0. */
	private function stub_status( int $status, string $body = '{"error":{"message":"Nope test-key"}}' ): void {
		remove_all_filters( 'pre_http_request' );
		$this->set_key( 'test-key' );
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $status, $body ) {
			$this->status_calls[] = [ $url, $args ];
			return $status
				? [ 'headers' => [], 'body' => $body, 'response' => [ 'code' => $status, 'message' => '' ], 'cookies' => [], 'filename' => null ]
				: new WP_Error( 'http_request_failed', 'Timed out: key=test-key' );
		}, 10, 3 );
	}

	private function set_key( string $key ): void {
		$settings                   = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['google_api_key'] = $key;
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );
	}

	private function buy( array $html, bool $cache_only = false ): array {
		$segments = array_map( static function ( $one ) {
			return $one instanceof Anchor_Translate_Segment ? $one : Anchor_Translate_Segment::encode( $one, [] );
		}, $html );
		return ( new Anchor_Translate_Phrase_Buyer( 'en' ) )->translate( $segments, 'es', $cache_only );
	}

	private function spent(): int {
		return Anchor_Translate_Spend_Ledger::spent_today();
	}

	private function expire_breaker(): void {
		$state          = get_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION );
		$state['until'] = time() - 1;
		update_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION, $state, false );
	}

	public function test_duplicates_are_sent_once_and_a_second_view_is_free() {
		$this->upper();
		$page = [ 'a' => 'Hello', 'b' => '<p>Hello</p>', 7 => 'Good <b>bye</b>', 'n' => '555', 'p' => Anchor_Translate_Segment::plain( 'Hello', [] ) ];

		$first = $this->buy( $page );
		$this->assertSame( [ 'a' => 'HELLO', 'b' => '<p>HELLO</p>', 7 => 'GOOD <b>BYE</b>', 'p' => 'HELLO' ], $first['found'] );
		$this->assertSame( [], $first['missing'] );
		$this->assertFalse( $first['blocked'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( [ 'Hello', 'Good <b id="1">bye</b>' ], $this->google_calls()[0]['q'] );
		$this->assertSame( 'html', $this->google_calls()[0]['format'] );
		$this->assertSame( 'es', $this->google_calls()[0]['target'] );
		$this->assertSame( 'en', $this->google_calls()[0]['source'] );
		$this->assertSame( mb_strlen( 'Hello' . 'Good <b id="1">bye</b>' ), $this->spent() );

		$this->assertSame( $first, $this->buy( $page ) );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_batches_respect_the_string_character_and_byte_limits() {
		$this->upper();
		$page = [];
		for ( $i = 0; $i < 150; $i++ ) {
			$page[] = 'word ' . str_repeat( 'a', $i + 1 );
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$page[] = 'long' . $i . ' ' . str_repeat( 'é', 3000 );
		}
		$page[] = 'huge ' . str_repeat( 'b', 9000 );

		$result = $this->buy( $page );
		$this->assertCount( 156, $result['found'] );
		foreach ( $this->google_calls() as $body ) {
			$this->assertLessThanOrEqual( 100, count( $body['q'] ) );
			$this->assertLessThanOrEqual( 90000, strlen( wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
			if ( count( $body['q'] ) > 1 ) {
				$this->assertLessThanOrEqual( 5000, array_sum( array_map( 'mb_strlen', $body['q'] ) ) );
			}
		}
	}

	public function test_a_string_too_big_to_send_is_missing_but_does_not_block() {
		$this->upper();
		$result = $this->buy( [ 'big' => str_repeat( 'a', 90001 ), 'ok' => 'fine' ] );
		$this->assertSame( [ 'ok' => 'FINE' ], $result['found'] );
		$this->assertSame( [ 'big' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertSame( 4, $this->spent() );
	}

	public function test_a_string_over_the_daily_cap_is_missing_but_does_not_block() {
		$this->upper();
		$this->cap( 50 );
		$result = $this->buy( [ 'big' => str_repeat( 'a', 60 ), 'ok' => 'fine' ] );
		$this->assertSame( [ 'ok' => 'FINE' ], $result['found'] );
		$this->assertSame( [ 'big' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
	}

	public function test_cache_only_never_calls_google() {
		$this->upper();
		$this->buy( [ 'Stored' ] );
		$result = $this->buy( [ 's' => 'Stored', 'm' => 'Missing', 'u' => 'Stored</i> gone' ], true );
		$this->assertSame( [ 's' => 'STORED' ], $result['found'] );
		$this->assertSame( [ 'm', 'u' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_a_refusal_midway_keeps_what_was_bought() {
		$this->upper();
		$this->cap( 150 );
		$page   = [ 'first ' . str_repeat( 'a', 94 ), 'second ' . str_repeat( 'b', 93 ) ];
		$result = $this->buy( $page );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 1 ], $result['missing'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( [ 0 ], array_keys( $this->buy( $page, true )['found'] ) );
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker(), 'A cap is not a fault.' );
	}

	public function test_no_api_key_reserves_nothing_and_leaves_the_breaker_closed() {
		$this->stub_status( 200 );
		$this->set_key( '' );
		$result = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 0 ], $result['missing'] );
		$this->assertSame( [], $this->status_calls );
		$this->assertSame( 0, $this->spent() );
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker() );
	}

	public function failures(): array {
		return [
			'403 is not billed'    => [ 403, '{}', 0, 'http_403' ],
			'500'                  => [ 500, '{}', 5, 'http_500' ],
			'transport'            => [ 0, '', 5, 'transport' ],
			'redirect'             => [ 302, '', 5, 'http_302' ],
			'not json'             => [ 200, '<html>', 5, 'bad_response' ],
			'wrong count'          => [ 200, '{"data":{"translations":[]}}', 5, 'bad_response' ],
			'row without a string' => [ 200, '{"data":{"translations":[{"x":1}]}}', 5, 'bad_response' ],
		];
	}

	/** @dataProvider failures */
	public function test_a_failure_opens_the_breaker_and_stops_all_requests( int $status, string $body, int $charged, string $reason ) {
		$this->stub_status( $status, $body );
		$result = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 0 ], $result['missing'] );
		$this->assertSame( $charged, $this->spent() );

		$state = Anchor_Translate_Phrase_Buyer::breaker();
		$this->assertSame( $reason, $state['reason'] );
		$this->assertTrue( $state['open'] );
		$this->assertEqualsWithDelta( time() + 300, $state['until'], 5 );

		$again = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $again['blocked'] );
		$this->assertCount( 1, $this->status_calls );
		$this->assertSame( $charged, $this->spent() );
	}

	public function test_the_key_is_sent_in_a_header_not_the_url() {
		$this->stub_status( 500 );
		$this->buy( [ 'Hello' ] );
		$this->assertStringNotContainsString( 'test-key', $this->status_calls[0][0] );
		$this->assertSame( 'test-key', $this->status_calls[0][1]['headers']['X-Goog-Api-Key'] );
		$this->assertStringNotContainsString( 'test-key', wp_json_encode( get_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION ) ) );
	}

	public function test_the_breaker_doubles_to_an_hour_and_a_success_clears_it() {
		$this->stub_status( 500 );
		foreach ( [ 300, 600, 1200, 2400, 3600, 3600 ] as $i => $step ) {
			$this->buy( [ 'Hello' ] );
			$this->assertCount( $i + 1, $this->status_calls, 'One attempt once it expires.' );
			$this->assertSame( $step, Anchor_Translate_Phrase_Buyer::breaker()['step'] );
			$this->expire_breaker();
		}

		remove_all_filters( 'pre_http_request' );
		$this->upper();
		$this->assertSame( [ 'HELLO' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker() );
	}

	public function test_only_one_request_probes_an_expired_breaker() {
		global $wpdb;
		$this->stub_status( 500 );
		$this->buy( [ 'Hello' ] );
		$this->expire_breaker();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Anchor_Translate_Phrase_Buyer::probe_lock() ) ) );
		$result = $this->buy( [ 'Hello' ] );
		$other->close();

		$this->assertTrue( $result['blocked'] );
		$this->assertCount( 1, $this->status_calls );
	}

	public function test_translations_that_cannot_be_stored_are_used_but_open_the_breaker() {
		global $wpdb;
		$this->upper();
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'REPLACE INTO ' . Anchor_Translate_Schema::phrase_table() ) ? 'REPLACE INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Hello' ] );
		remove_filter( 'query', $break );

		$this->assertSame( [ 'HELLO' ], $result['found'] );
		$this->assertSame( [], $result['missing'] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( 'store', Anchor_Translate_Phrase_Buyer::breaker()['reason'] );
	}

	public function test_a_mangled_translation_falls_back_to_text_runs_once() {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? 'mangled' : mb_strtoupper( $text );
		} );
		$page = [ 'Call <b>today</b> now' ];

		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $this->buy( $page )['found'] );
		$this->assertCount( 2, $this->google_calls() );
		$this->assertSame( [ 'Call', 'today', 'now' ], $this->google_calls()[1]['q'] );
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $this->buy( $page )['found'] );
		$this->assertCount( 2, $this->google_calls(), 'The assembled result was stored.' );
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker() );
	}

	public function test_unbalanced_segments_are_bought_run_by_run() {
		$this->upper();
		$result = $this->buy( [ 'text</span> more <b>x' ] );
		$this->assertSame( [ 'TEXT</span> MORE <b>X' ], $result['found'] );
		$this->assertSame( [ 'text', 'more', 'x' ], $this->google_calls()[0]['q'] );
	}

	public function test_an_empty_translation_keeps_the_english_and_is_paid_once() {
		$this->stub_google( static function () {
			return '';
		} );
		$this->assertSame( [ 'Hello' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertSame( [ 'Hello' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_a_tampered_stored_value_cannot_add_markup() {
		$this->upper();
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => '<script>x()</script>' ], 'es' );
		$this->assertSame( [ '&lt;script&gt;x()&lt;/script&gt;' ], $this->buy( [ 'Hi' ] )['found'] );

		Anchor_Translate_Phrase_Store::put_many( [ 'A <b id="1">b</b>' => '<b id="1"><img src=x></b></b>' ], 'es' );
		$this->assertSame( [ 'A <em>B</em>' ], $this->buy( [ 'A <em>b</em>' ] )['found'], 'An invalid row is bought again.' );
	}

	/** Sentences with a tag come back without it; runs come back upper-cased. */
	private function mangle(): void {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? 'mangled' : mb_strtoupper( $text );
		} );
	}

	private function sentences( int $count, int $padding = 0 ): array {
		$page = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$page[] = "Item $i " . str_repeat( 'a', $padding ) . " <b>bold$i</b> end$i";
		}
		return $page;
	}

	/** @return string[] Every string sent, in order. */
	private function sent(): array {
		return $this->google_calls() ? array_merge( ...array_column( $this->google_calls(), 'q' ) ) : [];
	}

	private function new_day(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::ledger_table() . " WHERE bucket <> 'warm'" );
	}

	private function assert_each_sentence_sent( int $count, int $times ): void {
		$sentences = array_filter( $this->sent(), static function ( $text ) {
			return false !== strpos( $text, '<' );
		} );
		$this->assertCount( $count * $times, $sentences );
		$this->assertCount( $count, array_unique( $sentences ) );
	}

	public function test_a_cap_refusal_never_buys_a_rejected_sentence_again() {
		$this->mangle();
		$this->cap( 600 );
		$page = $this->sentences( 30, 40 );

		for ( $day = 1; $day <= 12; $day++ ) {
			$result = $this->buy( $page );
			$this->assertLessThanOrEqual( 600, $this->spent() );
			if ( ! $result['missing'] ) {
				break;
			}
			$this->assertTrue( $result['blocked'] );
			$this->new_day();
		}

		$this->assertSame( [], $result['missing'] );
		$this->assertStringContainsString( '<b>BOLD29</b>', $result['found'][29] );
		$this->assert_each_sentence_sent( 30, 1 );
		$this->assertSame( count( $this->sent() ), count( array_unique( $this->sent() ) ), 'Nothing is paid for twice.' );
	}

	public function test_a_later_fault_never_buys_a_rejected_sentence_again() {
		$this->mangle();
		$page = $this->sentences( 40, 200 );
		$fail = function ( $pre ) {
			return 3 === count( $this->google_calls() ) ? [ 'headers' => [], 'body' => '{}', 'response' => [ 'code' => 500, 'message' => '' ], 'cookies' => [], 'filename' => null ] : $pre;
		};
		add_filter( 'pre_http_request', $fail, 20 );

		$this->assertTrue( $this->buy( $page )['blocked'] );
		$bought = count( $this->buy( $page, true )['found'] );
		$this->assertGreaterThan( 0, $bought, 'The first batch was completed before the second was bought.' );
		$failed = $this->google_calls()[2]['q'];

		$this->expire_breaker();
		$result = $this->buy( $page );
		$this->assertSame( [], $result['missing'] );
		$again = array_diff_assoc( $this->sent(), array_unique( $this->sent() ) );
		$this->assertSame( [], array_diff( $again, $failed ), 'Only the failed request is repeated.' );
	}

	public function test_an_empty_sentence_translation_is_remembered() {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? '' : mb_strtoupper( $text );
		} );
		$this->cap( 30 );
		$page = [ 'Call <b>today</b> now' ];
		for ( $day = 0; $day < 4; $day++ ) {
			$result = $this->buy( $page );
			$this->new_day();
		}
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $result['found'] );
		$this->assertCount( 1, array_keys( $this->sent(), 'Call <b id="1">today</b> now', true ) );
	}

	public function test_a_rejected_sentence_is_assembled_from_stored_runs_without_google() {
		$this->mangle();
		Anchor_Translate_Phrase_Store::put_many( [ 'A <b id="1">b</b>' => Anchor_Translate_Segment::REJECTED ], 'es' );
		$page = [ 'A <em>b</em>' ];
		$this->assertSame( [ 0 ], $this->buy( $page, true )['missing'] );
		Anchor_Translate_Phrase_Store::put_many( [ 'A' => 'Un', 'b' => 'be' ], 'es' );
		$this->assertSame( [ 'Un <em>be</em>' ], $this->buy( $page, true )['found'] );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( [ 'Un <em>be</em>' ], $this->buy( $page )['found'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_a_breaker_opened_by_another_request_stops_this_one_and_stays() {
		global $wpdb;
		$this->upper();
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker() ); // Cached as absent, as in a live request.
		$other = static function ( $pre ) use ( $wpdb ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				Anchor_Translate_Phrase_Buyer::BREAKER_OPTION,
				serialize( [ 'until' => time() + 900, 'step' => 900, 'reason' => 'http_500' ] )
			) );
			return $pre;
		};
		add_filter( 'pre_http_request', $other, 5 );

		$result = $this->buy( [ str_repeat( 'a', 4000 ), str_repeat( 'b', 4000 ) ] );

		$this->assertCount( 1, $this->google_calls() );
		$this->assertTrue( $result['blocked'] );
		wp_cache_delete( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertSame( 900, Anchor_Translate_Phrase_Buyer::breaker()['step'] );
	}

	public function test_a_storage_failure_after_a_good_purchase_still_doubles_the_breaker() {
		$this->mangle();
		update_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION, [ 'until' => time() - 1, 'step' => 300, 'reason' => 'store' ], false );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'REPLACE INTO ' ) && false !== strpos( $query, '<b id=' ) ? 'REPLACE INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Call <b>today</b> now' ] );
		remove_filter( 'query', $break );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $result['found'] );
		$this->assertSame( 600, Anchor_Translate_Phrase_Buyer::breaker()['step'] );
	}

	public function test_the_part_of_a_batch_that_fits_the_budget_is_bought() {
		$this->upper();
		$this->cap( 200 );
		Anchor_Translate_Spend_Ledger::reserve( 100 );
		$result = $this->buy( [ str_repeat( 'a', 60 ), str_repeat( 'b', 60 ), str_repeat( 'c', 40 ) ] );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 1 ], $result['missing'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( 200, $this->spent() );
	}

	public function test_nothing_is_bought_before_the_tables_are_ready() {
		$this->upper();
		update_option( Anchor_Translate_Schema::VERSION_OPTION, '0', false );
		update_option( Anchor_Translate_Schema::LEGACY_BUDGET_OPTION, [ 'warm' => 5 ], false );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT IGNORE INTO ' . Anchor_Translate_Schema::ledger_table() ) ? 'SELECT nothing FROM nowhere_at_all' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Hello' ] );
		remove_filter( 'query', $break );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_connection_always_asks_google_and_is_metered() {
		$this->upper();
		update_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION, [ 'until' => time() + 900, 'step' => 900, 'reason' => 'http_500' ], false );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello world' => 'stale' ], 'es' );

		$buyer = new Anchor_Translate_Phrase_Buyer();
		$this->assertSame( 'HELLO WORLD', $buyer->test_connection( 'en', 'es' ) );
		$this->assertSame( 'HELLO WORLD', $buyer->test_connection( 'en', 'es' ) );
		$this->assertCount( 2, $this->google_calls() );
		$this->assertSame( 22, $this->spent() );
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker() );
	}

	public function test_connection_errors_never_contain_the_key() {
		foreach ( [ 403, 500, 0, 200 ] as $status ) {
			$this->stub_status( $status );
			$error = ( new Anchor_Translate_Phrase_Buyer() )->test_connection( 'en', 'es' );
			$this->assertWPError( $error );
			$this->assertStringNotContainsString( 'test-key', wp_json_encode( [ $error->get_error_messages(), $error->get_error_data() ] ) );
		}
		$this->assertNull( Anchor_Translate_Phrase_Buyer::breaker(), 'A test never takes the site down.' );
		$this->assertSame( 33, $this->spent(), 'Only the 403 is refunded.' );
	}

	public function test_connection_without_a_key_or_budget() {
		$this->stub_status( 200 );
		$this->cap( 0 );
		$this->assertWPError( ( new Anchor_Translate_Phrase_Buyer() )->test_connection( 'en', 'es' ) );
		$this->set_key( '' );
		$this->assertWPError( ( new Anchor_Translate_Phrase_Buyer() )->test_connection( 'en', 'es' ) );
		$this->assertSame( [], $this->status_calls );
	}

	public function test_a_link_inside_a_link_completes_and_is_then_free() {
		$this->upper();
		$page  = [ '<a href="/1">one <a href="/2">two</a> three</a>' ];
		$first = $this->buy( $page );
		$this->assertSame( [], $first['missing'] );
		$this->assertSame( '<a href="/1">ONE <a href="/2">TWO</a> THREE</a>', $first['found'][0] );
		$calls = count( $this->google_calls() );
		$spent = $this->spent();
		$sent  = array_merge( ...array_column( $this->google_calls(), 'q' ) );
		$this->assertSame( [ 'one', 'two', 'three' ], $sent, 'A sentence that cannot decode is never bought.' );
		$this->assertSame( strlen( 'onetwothree' ), $spent );

		$this->assertSame( $first, $this->buy( $page ) );
		$this->assertCount( $calls, $this->google_calls() );
		$this->assertSame( $spent, $this->spent() );
	}

	public function test_a_string_bought_by_a_fallback_is_not_sent_again_by_a_later_batch() {
		$this->stub_google( static function ( $text ) {
			return preg_replace( '/<[^>]*>/', '', $text ); // Every sentence comes back without its tags.
		} );
		$result = $this->buy( [ 'Call <b>today</b> for more', str_repeat( 'a', 4995 ), 'today' ] );
		$this->assertSame( [], $result['missing'] );

		$sent = array_merge( ...array_column( $this->google_calls(), 'q' ) );
		$this->assertContains( 'today', $sent );
		$this->assertSame( array_values( array_unique( $sent ) ), $sent );
	}
}
